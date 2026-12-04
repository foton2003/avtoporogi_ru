<?php

namespace App\Services;

use App\Services\Import\CatalogImportCell;
use App\Services\Import\CatalogImportFormat;
use App\Services\Import\CatalogImportHeaderParser;
use App\Support\CatalogText;
use InvalidArgumentException;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use RuntimeException;
use SplFileObject;

class SpreadsheetReader
{
    private ?array $startupRows = null;

    /** Only a freshly prepared, integrity-checked artifact is replayed; scope never survives the call. */
    public function withPreparedRows(string $path, array $prepared, array $headers, callable $work): mixed
    {
        $previous = $this->startupRows;
        $this->startupRows = ['source' => $path, 'prepared' => $prepared, 'headers' => $headers];
        try {
            return $work();
        } finally {
            $this->startupRows = $previous;
        }
    }

    public const CATALOG_SHEET_NAME = CatalogImportFormat::SHEET_NAME;

    public int $headerRows = 1;

    public function supports(string $path): bool
    {
        return in_array($this->extension($path), ['csv', 'xlsx'], true);
    }

    public function countRows(string $path, ?int $headerRows = null): int
    {
        $this->ensureSupported($path);

        $headerRows ??= $this->headerRows;
        $rows = 0;

        foreach ($this->iterateRows($path) as $rowIndex => $row) {
            if ($rowIndex <= $headerRows) {
                continue;
            }

            if ($this->isEmptyRow($row)) {
                continue;
            }

            $rows++;
        }

        return $rows;
    }

    public function readHeader(string $path): array
    {
        $this->ensureSupported($path);

        foreach ($this->iterateRows($path) as $rowIndex => $row) {
            if ($rowIndex === 1) {
                return $this->normalizeRow($row);
            }
        }

        return [];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function readHeaderRows(string $path, int $rows = 2): array
    {
        $this->ensureSupported($path);

        $headers = [];

        foreach ($this->iterateRows($path) as $rowIndex => $row) {
            if ($rowIndex > $rows) {
                break;
            }

            $headers[$rowIndex] = $this->normalizeRow($row);
        }

        return $headers;
    }

    /**
     * @return array<int, array{index:int, group:string|null, parent_title?:string|null, title:string, detail_title?:string, full_detail_title?:string, category_title:string}>
     */
    public function readMergedDetailHeaders(string $path, int $detailStartColumn = 6): array
    {
        if (($this->startupRows['source'] ?? null) === $path) {
            return $this->startupRows['headers'];
        }

        $this->ensureSupported($path);

        $headerRows = $this->readHeaderRows($path, 2);

        return app(CatalogImportHeaderParser::class)->parse(
            path: $path,
            detailStartColumn: $detailStartColumn,
            headerRows: $headerRows,
            extension: $this->extension($path),
        );
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function readChunk(string $path, int $offset, int $limit, ?int $headerRows = null): array
    {
        $this->ensureSupported($path);

        if ($limit <= 0) {
            return [];
        }

        $headerRows ??= $this->headerRows;
        $rows = [];
        $dataIndex = 0;

        foreach ($this->iterateRows($path) as $rowIndex => $row) {
            if ($rowIndex <= $headerRows || $this->isEmptyRow($row)) {
                continue;
            }

            if ($dataIndex < $offset) {
                $dataIndex++;

                continue;
            }

            // readChunk is also a generic spreadsheet inspection API. Queued catalog
            // imports always use the fully validated prepareRows path below.
            $rows[] = $this->normalizeRow($row);
            $dataIndex++;

            if (count($rows) >= $limit) {
                break;
            }
        }

        return $rows;
    }

    /**
     * @return iterable<int, array<int, mixed>> 1-based row index => row cells
     */
    private function iterateRows(string $path): iterable
    {
        return match ($this->extension($path)) {
            'csv' => $this->iterateCsvRows($path),
            'xlsx' => $this->iterateXlsxRows($path),
            default => throw new InvalidArgumentException('Unsupported spreadsheet type.'),
        };
    }

    /** @return iterable<int, array<int, mixed>> */
    private function iterateCsvRows(string $path): iterable
    {
        $file = new SplFileObject($path);
        $file->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY);
        $file->setCsvControl($this->detectDelimiter($path));

        $rowIndex = 0;
        foreach ($file as $row) {
            if ($row === false || $row === [null]) {
                continue;
            }

            $rowIndex++;
            yield $rowIndex => $row;
        }
    }

    /** @return iterable<int, array<int, mixed>> */
    private function iterateXlsxRows(string $path): iterable
    {
        $options = new XlsxOptions;
        $options->SHOULD_FORMAT_DATES = true;
        $options->SHOULD_PRESERVE_EMPTY_ROWS = true;

        $reader = new XlsxReader($options);
        $reader->open($path);

        try {
            $sheets = iterator_to_array($reader->getSheetIterator());
            $selected = CatalogImportFormat::sheetName(array_map(fn ($sheet) => $sheet->getName(), $sheets));
            foreach ($sheets as $sheet) {
                if ($sheet->getName() !== $selected) {
                    continue;
                }
                foreach ($sheet->getRowIterator() as $index => $row) {
                    yield $index => $row->toArray();
                }
                break;
            }
        } finally {
            $reader->close();
        }
    }

    /** @return array{path:string, offsets:array<int,int>, snapshot_version:int, sheet:string} */
    public function prepareRows(string $path): array
    {
        $sourceHash = hash_file('sha256', $path);
        $sheetName = $this->sheetName($path);
        $destination = $path.'.rows.jsonl';
        $stream = fopen($destination, 'wb');
        if ($stream === false) {
            throw new RuntimeException('Не удалось подготовить строки импорта.');
        }
        $offsets = [];
        $skipped = [];
        try {
            foreach ($this->catalogRows($path) as $entry) {
                $number = $entry['number'];
                if ($entry['row'] === null) {
                    $skipped[] = ['row' => $number, 'reason' => $entry['reason']];

                    continue;
                }
                $row = $entry['row'];
                $row['_row_number'] = $number;
                $offsets[] = ftell($stream);
                $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
                if (fwrite($stream, $line) !== strlen($line)) {
                    throw new RuntimeException('Не удалось сохранить подготовленные строки импорта.');
                }
            }
        } finally {
            fclose($stream);
        }

        if (! hash_equals((string) $sourceHash, (string) hash_file('sha256', $path))) {
            throw new RuntimeException('XLSX изменился во время подготовки строк.');
        }

        return ['path' => $destination, 'sha256' => hash_file('sha256', $destination), 'source_sha256' => $sourceHash, 'offsets' => $offsets, 'snapshot_version' => 1, 'format_version' => 2, 'identity_version' => 1, 'sheet' => $sheetName, 'skipped_rows' => $skipped];
    }

    /** One validation path for preview and import, preserving physical Excel row numbers. */
    public function catalogRows(string $path): iterable
    {
        if (($this->startupRows['source'] ?? null) === $path) {
            $prepared = $this->startupRows['prepared'];
            if (! hash_equals((string) ($prepared['source_sha256'] ?? ''), (string) hash_file('sha256', $path))
                || ! hash_equals((string) ($prepared['sha256'] ?? ''), (string) hash_file('sha256', $prepared['path']))) {
                throw new RuntimeException('Подготовленные строки или исходный XLSX изменились.');
            }
            $skipped = $prepared['skipped_rows'];
            $skip = 0;
            for ($offset = 0; $offset < count($prepared['offsets']); $offset += 200) {
                foreach ($this->readPreparedChunk($prepared, $offset, 200) as $row) {
                    $number = $row['_row_number'];
                    while (isset($skipped[$skip]) && $skipped[$skip]['row'] < $number) {
                        yield ['number' => $skipped[$skip]['row'], 'row' => null, 'reason' => $skipped[$skip++]['reason']];
                    }
                    unset($row['_row_number']);
                    yield ['number' => $number, 'row' => $row, 'reason' => null];
                }
            }
            while (isset($skipped[$skip])) {
                yield ['number' => $skipped[$skip]['row'], 'row' => null, 'reason' => $skipped[$skip++]['reason']];
            }

            return;
        }

        $this->sheetName($path);
        $details = $this->readMergedDetailHeaders($path);
        $headers = [];
        foreach ($this->iterateRows($path) as $number => $row) {
            if ($number <= 2) {
                $headers[$number] = $this->normalizeRow($row);
                if ($number === 2) {
                    CatalogImportFormat::validateHeaders($headers);
                }

                continue;
            }
            if ($this->isEmptyRow($row)) {
                continue;
            }
            $raw = $this->normalizeRow($row);
            foreach ($raw as $index => $value) {
                if (CatalogText::plain($value) !== '' && ! isset($details[$index])
                    && ! CatalogImportFormat::isMetadata(CatalogText::plain($headers[1][$index] ?? ''))
                    && ! CatalogImportFormat::isMetadata(CatalogText::plain($headers[2][$index] ?? ''))
                    && ! CatalogImportFormat::isUnlabelledLeadingPhoto($headers, $index, $value)
                    && ! CatalogImportFormat::isUnlabelledMissingPhoto($headers, $index, $value)) {
                    throw new InvalidArgumentException('Заполненная колонка без заголовка: '.CatalogImportCell::column($index).$number);
                }
            }
            $missing = CatalogImportFormat::missingFields($raw, $headers);
            yield ['number' => $number, 'row' => $missing === [] ? CatalogImportFormat::normalize($raw, $headers) : null,
                'reason' => $missing === [] ? null : 'Не заполнены обязательные поля: '.implode(', ', $missing).'.'];
        }
    }

    /**
     * Read vehicle identities and photos from a partial workbook. Unlike catalogRows,
     * this intentionally does not require or interpret any product columns.
     * Their absence can never archive or deactivate the existing assortment.
     */
    public function catalogImageRows(string $path): iterable
    {
        $this->sheetName($path);
        $headers = [];
        foreach ($this->iterateRows($path) as $number => $row) {
            if ($number <= 2) {
                $headers[$number] = $this->normalizeRow($row);
                if ($number === 2) {
                    CatalogImportFormat::validateHeaders($headers);
                    if (! in_array('photo', array_keys(CatalogImportFormat::columns($headers)), true)) {
                        throw new InvalidArgumentException('В файле обновления фотографий отсутствует колонка фото.');
                    }
                }

                continue;
            }
            if ($this->isEmptyRow($row)) {
                continue;
            }
            $raw = $this->normalizeRow($row);
            $missing = CatalogImportFormat::missingFields($raw, $headers);
            yield [
                'number' => $number,
                'row' => $missing === [] ? CatalogImportFormat::normalize($raw, $headers) : null,
                'reason' => $missing === [] ? null : 'Не заполнены обязательные поля: '.implode(', ', $missing).'.',
            ];
        }
    }

    public function readPreparedChunk(array $prepared, int $offset, int $limit): array
    {
        if (! isset($prepared['offsets'][$offset])) {
            return [];
        }
        $stream = fopen($prepared['path'], 'rb');
        if ($stream === false) {
            throw new RuntimeException('Подготовленный файл импорта отсутствует.');
        }
        try {
            if (fseek($stream, $prepared['offsets'][$offset]) !== 0) {
                throw new RuntimeException('Не удалось прочитать подготовленные строки импорта.');
            }
            $rows = [];
            while (count($rows) < $limit && ($line = fgets($stream)) !== false) {
                $rows[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
            if (count($rows) !== min($limit, count($prepared['offsets']) - $offset)) {
                throw new RuntimeException('Подготовленный файл импорта повреждён или обрезан.');
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    public function sheetName(string $path): string
    {
        if ($this->extension($path) === 'csv') {
            return 'CSV';
        }
        $reader = new XlsxReader;
        $reader->open($path);
        try {
            $names = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                $names[] = $sheet->getName();
            }

            return CatalogImportFormat::sheetName($names);
        } finally {
            $reader->close();
        }
    }

    private function detectDelimiter(string $path): string
    {
        $handle = fopen($path, 'rb');
        $line = $handle ? (string) fgets($handle) : '';

        if (is_resource($handle)) {
            fclose($handle);
        }

        return substr_count($line, ';') > substr_count($line, ',') ? ';' : ',';
    }

    private function normalizeRow(array $row): array
    {
        if (isset($row[0]) && is_string($row[0])) {
            $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', $row[0]);
        }

        return array_map(static function (mixed $value): mixed {
            if (is_string($value)) {
                // Preserve photo-cell line separators and signed URLs for CatalogImportCell.
                if (preg_match('~^\s*https?://~iu', $value)) {
                    return trim($value);
                }

                return CatalogText::plain($value, 1000);
            }

            return $value;
        }, $row);
    }

    private function isEmptyRow(array $row): bool
    {
        foreach ($row as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    private function extension(string $path): string
    {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }

    private function ensureSupported(string $path): void
    {
        if (! $this->supports($path)) {
            throw new InvalidArgumentException('Supported import file types: csv, xlsx.');
        }
    }
}
