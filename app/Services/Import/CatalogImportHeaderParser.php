<?php

namespace App\Services\Import;

use App\Support\CatalogText;
use ZipArchive;

class CatalogImportHeaderParser
{
    public const CATALOG_SHEET_NAME = CatalogImportFormat::SHEET_NAME;

    /**
     * @param  array<int, array<int, mixed>>  $headerRows
     * @return array<int, array{index:int, group:string|null, parent_title:string|null, title:string, detail_title:string, full_detail_title:string, category_title:string}>
     */
    public function parse(string $path, int $detailStartColumn, array $headerRows, string $extension): array
    {
        if ($extension === 'csv') {
            CatalogImportFormat::validateHeaders($headerRows);
        }

        return $this->parseXlsx($path, $detailStartColumn, $headerRows, $extension === 'xlsx');
    }

    /**
     * @param  array<int, array<int, mixed>>  $headerRows
     * @return array<int, array{index:int, group:string|null, parent_title:string|null, title:string, detail_title:string, full_detail_title:string, category_title:string}>
     */
    private function parseXlsx(string $path, int $detailStartColumn, array $headerRows, bool $xlsx = true): array
    {
        $groups = $headerRows[1] ?? [];
        $titles = $headerRows[2] ?? [];
        $mergedGroups = $xlsx ? $this->mergedGroupsForFirstRow($path, $groups) : [];
        $maxMergedColumn = $mergedGroups === [] ? 0 : max(array_keys($mergedGroups));
        $maxColumn = max(array_key_last($groups) ?? 0, array_key_last($titles) ?? 0, $maxMergedColumn);
        $headers = [];
        $activeGroup = null;
        $schema = app(CatalogImportTypeSchema::class);

        for ($index = 0; $index <= $maxColumn; $index++) {
            $directGroup = $this->cellString($groups[$index] ?? null);
            $title = $this->cellString($titles[$index] ?? null);
            $mergedGroup = $mergedGroups[$index] ?? null;

            if (CatalogImportFormat::isMetadata($title) || CatalogImportFormat::isMetadata($directGroup)) {
                $activeGroup = null;

                continue;
            }

            if ($mergedGroup !== null && $mergedGroup !== '') {
                $activeGroup = null;
                if ($title === '') {
                    continue;
                }
                $categoryTitle = $title !== '' ? $title : $mergedGroup;
                $headers[$index] = $this->detailHeader(
                    index: $index,
                    parentTitle: $mergedGroup,
                    detailTitle: $title !== '' ? $title : $categoryTitle,
                    categoryTitle: $categoryTitle,
                );

                continue;
            }

            if ($directGroup === '' && $title === '') {
                $activeGroup = null;

                continue;
            }

            if ($directGroup !== '' && $title !== '') {
                $activeGroup = $directGroup !== $title ? $directGroup : null;
                $headers[$index] = $this->detailHeader(
                    index: $index,
                    parentTitle: $directGroup,
                    detailTitle: $title,
                    categoryTitle: $title,
                );

                continue;
            }

            $categoryTitle = $title !== '' ? $title : $directGroup;
            $parent = null;
            if ($activeGroup !== null && $directGroup === '') {
                $children = $schema->candidates($categoryTitle, $activeGroup);
                $standalone = array_filter($schema->candidates($categoryTitle), fn ($key) => ! str_contains($key, '/'));
                if (count($children) > 1 || ($children !== [] && $standalone !== [])) {
                    throw new \InvalidArgumentException('Неоднозначная граница группы для «'.$categoryTitle.'». Укажите полный путь или объедините заголовок.');
                }
                if ($children !== []) {
                    $parent = $activeGroup;
                } elseif ($schema->candidates($categoryTitle) !== []) {
                    $activeGroup = null;
                } else {
                    throw new \InvalidArgumentException('Нельзя доказать родителя колонки «'.$categoryTitle.'». Укажите полный путь в Excel/CSV или явную границу группы.');
                }
            }

            $headers[$index] = $this->detailHeader(
                index: $index,
                parentTitle: $parent,
                detailTitle: $categoryTitle,
                categoryTitle: $categoryTitle,
            );
        }

        return $this->validateDetailHeaders($headers);
    }

    private function validateDetailHeaders(array $headers): array
    {
        $seen = [];
        foreach ($headers as $index => &$header) {
            $schema = app(CatalogImportTypeSchema::class);
            $label = ($header['parent_title'] ?? '') !== '' ? $header['parent_title'].' / '.$header['detail_title'] : $header['detail_title'];
            $candidates = $schema->candidates($label);
            if (count($candidates) > 1) {
                throw new \InvalidArgumentException('Неоднозначный тип «'.$label.'»: '.implode(', ', $candidates));
            }
            if ($candidates !== []) {
                $header['canonical_type_path'] = $candidates[0];
            } else {
                $schema->resolve($label); // Reject spelling collisions before resolving a persisted type by its slug.
            }
            $key = app(ImportPartTypeResolver::class)->structuralPath($header);
            if (isset($seen[$key])) {
                throw new \InvalidArgumentException('Коллизия товарных заголовков: '.CatalogImportCell::column($seen[$key]).' и '.CatalogImportCell::column($index).'.');
            }
            $seen[$key] = $index;
            $header['structural_path'] = $key;
        }
        unset($header);

        return $headers;
    }

    /**
     * @param  array<int, mixed>  $firstRow
     * @return array<int, string>
     */
    private function mergedGroupsForFirstRow(string $path, array $firstRow): array
    {
        $worksheetPath = $this->worksheetPath($path);

        if ($worksheetPath === null) {
            return [];
        }

        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return [];
        }

        try {
            $xml = $zip->getFromName($worksheetPath);
        } finally {
            $zip->close();
        }

        if (! is_string($xml) || $xml === '') {
            return [];
        }

        $document = new \DOMDocument;
        if (! $document->loadXML($xml, LIBXML_NONET)) {
            throw new \InvalidArgumentException('Повреждён XML заголовков Excel.');
        }
        $ranges = (new \DOMXPath($document))->query('//*[local-name()="mergeCell"]/@ref');

        $groups = [];

        foreach ($ranges as $reference) {
            $range = $this->rangeCoordinates($reference->nodeValue);

            if ($range === null) {
                continue;
            }

            [$startColumn, $startRow, $endColumn, $endRow] = $range;

            if ($startRow > 1 || $endRow < 1) {
                continue;
            }

            $groupTitle = $this->cellString($firstRow[$startColumn] ?? null);

            if ($groupTitle === '') {
                continue;
            }

            for ($column = $startColumn; $column <= $endColumn; $column++) {
                $groups[$column] = $groupTitle;
            }
        }

        return $groups;
    }

    private function worksheetPath(string $path): ?string
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return null;
        }

        try {
            $workbookXml = $zip->getFromName('xl/workbook.xml');
            $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
        } finally {
            $zip->close();
        }

        if (! is_string($workbookXml) || ! is_string($relsXml)) {
            throw new \InvalidArgumentException('Повреждена структура книги Excel; рабочий лист не может быть прочитан.');
        }

        $rels = $this->workbookRelationships($relsXml);
        $sheets = $this->workbookSheets($workbookXml);

        if ($sheets === []) {
            throw new \InvalidArgumentException('Повреждена структура книги Excel; рабочий лист не может быть прочитан.');
        }

        $selected = null;

        $sheetName = CatalogImportFormat::sheetName(array_column($sheets, 'name'));
        foreach ($sheets as $sheet) {
            if (($sheet['name'] ?? null) === $sheetName) {
                $selected = $sheet;
                break;
            }
        }

        $target = $rels[$selected['relationship_id'] ?? ''] ?? null;

        if (! is_string($target) || $target === '') {
            throw new \InvalidArgumentException('Повреждена структура книги Excel; рабочий лист не может быть прочитан.');
        }

        $target = str_replace('\\', '/', ltrim($target, '/'));

        return str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
    }

    /** @return array<string, string> */
    private function workbookRelationships(string $relsXml): array
    {
        $document = new \DOMDocument;
        if (! $document->loadXML($relsXml, LIBXML_NONET)) {
            throw new \InvalidArgumentException('Повреждены связи книги Excel.');
        }
        $relationships = [];
        foreach ((new \DOMXPath($document))->query('//*[local-name()="Relationship"]') as $element) {
            $relationships[$element->getAttribute('Id')] = $element->getAttribute('Target');
        }

        return $relationships;
    }

    /** @return array<int, array{name:string, relationship_id:string}> */
    private function workbookSheets(string $workbookXml): array
    {
        $document = new \DOMDocument;
        if (! $document->loadXML($workbookXml, LIBXML_NONET)) {
            throw new \InvalidArgumentException('Повреждена структура книги Excel.');
        }
        $sheets = [];
        foreach ((new \DOMXPath($document))->query('//*[local-name()="sheet"]') as $element) {
            $sheets[] = ['name' => $element->getAttribute('name'),
                'relationship_id' => $element->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id')];
        }

        return $sheets;
    }

    /** @return array{int, int, int, int}|null */
    private function rangeCoordinates(string $rangeRef): ?array
    {
        [$start, $end] = array_pad(explode(':', $rangeRef, 2), 2, null);
        $end ??= $start;

        $startCoordinate = $this->coordinate($start);
        $endCoordinate = $this->coordinate($end);

        if ($startCoordinate === null || $endCoordinate === null) {
            return null;
        }

        return [
            min($startCoordinate[0], $endCoordinate[0]),
            min($startCoordinate[1], $endCoordinate[1]),
            max($startCoordinate[0], $endCoordinate[0]),
            max($startCoordinate[1], $endCoordinate[1]),
        ];
    }

    /** @return array{int, int}|null zero-based column, one-based row */
    private function coordinate(string $cellRef): ?array
    {
        if (preg_match('/^([A-Z]+)(\d+)$/i', strtoupper(str_replace('$', '', $cellRef)), $match) !== 1) {
            return null;
        }

        $column = 0;
        foreach (str_split($match[1]) as $letter) {
            $column = ($column * 26) + (ord($letter) - 64);
        }

        return [$column - 1, (int) $match[2]];
    }

    /**
     * @return array{index:int, group:string|null, parent_title:string|null, title:string, detail_title:string, full_detail_title:string, category_title:string}
     */
    private function detailHeader(int $index, ?string $parentTitle, string $detailTitle, string $categoryTitle): array
    {
        $parentTitle = $this->cellString($parentTitle);
        $detailTitle = $this->cellString($detailTitle);
        $categoryTitle = $this->cellString($categoryTitle !== '' ? $categoryTitle : $detailTitle);
        $parentTitle = $parentTitle !== '' && $parentTitle !== $categoryTitle ? $parentTitle : null;

        return [
            'index' => $index,
            'group' => $parentTitle,
            'parent_title' => $parentTitle,
            'title' => $detailTitle,
            'detail_title' => $detailTitle,
            'full_detail_title' => $this->fullDetailTitle($parentTitle, $detailTitle !== '' ? $detailTitle : $categoryTitle),
            'category_title' => $categoryTitle,
        ];
    }

    private function fullDetailTitle(?string $parentTitle, string $detailTitle): string
    {
        $parentTitle = $this->cellString($parentTitle);
        $detailTitle = $this->cellString($detailTitle);

        if ($parentTitle === '' || $parentTitle === $detailTitle) {
            return $detailTitle;
        }

        return CatalogText::plain($parentTitle.' '.$this->lowerFirst($detailTitle), 250);
    }

    private function lowerFirst(string $value): string
    {
        $value = $this->cellString($value);

        if ($value === '') {
            return '';
        }

        return mb_strtolower(mb_substr($value, 0, 1)).mb_substr($value, 1);
    }

    private function cellString(mixed $value): string
    {
        return CatalogText::plain($value, 250);
    }
}
