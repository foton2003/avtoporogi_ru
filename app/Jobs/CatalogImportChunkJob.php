<?php

namespace App\Jobs;

use App\Enums\ImportRunStatus;
use App\Jobs\Middleware\VerifyRecoveredCatalogWorker;
use App\Models\ImportRun;
use App\Services\Catalog\CatalogConfigurations;
use App\Services\Import\CatalogImportAssortmentPolicy;
use App\Services\Import\CatalogImportCanceledFullRecovery;
use App\Services\Import\CatalogImportIdentity;
use App\Services\Import\CatalogImportProductDefaults;
use App\Services\Import\CatalogImportSnapshot;
use App\Services\Import\ImportImageRecovery;
use App\Services\Import\ImportProductFactory;
use App\Services\Import\ImportRowCommit;
use App\Services\Import\ImportRowProcessor;
use App\Services\ImportLogger;
use App\Services\ImportStatusService;
use App\Services\Media\ImportMediaDirectory;
use App\Services\PublicCatalogCache;
use App\Services\Search\CatalogSearchSync;
use App\Services\SpreadsheetReader;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class CatalogImportChunkJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 600;

    private const PROGRESS_CHECKPOINT_SIZE = 20;

    private const OVERLAP_LOCK_EXPIRES_AFTER = 630;

    // Defaults are required for historical serialized jobs which omit these properties.
    public ?int $expectedCursor = null;

    public ?string $recoveryToken = null;

    public function __construct(public int $importRunId, ?int $expectedCursor = null, ?string $recoveryToken = null)
    {
        $this->expectedCursor = $expectedCursor;
        $this->recoveryToken = $recoveryToken;
        if ($recoveryToken !== null) {
            $this->through(new VerifyRecoveredCatalogWorker);
        }
    }

    public function recoveryProtocol(): int
    {
        return 1;
    }

    public static function continuationCursor(ImportRun $run): int
    {
        $marker = $run->prepared_rows[CatalogImportCanceledFullRecovery::MARKER] ?? null;

        return $marker === null ? $run->current_row : $marker['cursor']
            + intdiv(max(0, $run->current_row - $marker['cursor']), $marker['chunk_size']) * $marker['chunk_size'];
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('catalog-import-chunk-'.$this->importRunId))
                ->releaseAfter(10)
                ->expireAfter(self::OVERLAP_LOCK_EXPIRES_AFTER),
            (new WithoutOverlapping('catalog-import-source-'.ImportRun::whereKey($this->importRunId)->value('type')))
                ->shared()->releaseAfter(10)->expireAfter(self::OVERLAP_LOCK_EXPIRES_AFTER),
        ];
    }

    public function handle(
        SpreadsheetReader $reader,
        ImportStatusService $statusService,
        ImportLogger $logger,
        ImportRowProcessor $rowProcessor,
        ImportProductFactory $products,
    ): void {
        CatalogSearchSync::withoutSyncing(fn () => $this->processChunk($reader, $statusService, $logger, $rowProcessor, $products));
    }

    private function processChunk(
        SpreadsheetReader $reader,
        ImportStatusService $statusService,
        ImportLogger $logger,
        ImportRowProcessor $rowProcessor,
        ImportProductFactory $products,
    ): void {
        $run = ImportRun::query()->findOrFail($this->importRunId);
        if ($run->import_mode === 'safe_partial') {
            app(CatalogSafePartialJob::class, ['importRunId' => $run->id,
                'cursor' => $run->prepared_rows['last_item_id'] ?? 0])->handle();

            return;
        }

        if (! $run->status?->isRowsRunning()) {
            return;
        }

        $recovery = $run->prepared_rows[CatalogImportCanceledFullRecovery::MARKER] ?? null;
        if ($recovery !== null && (! is_array($recovery) || ! is_int($recovery['cursor'] ?? null)
            || ! is_int($recovery['chunk_size'] ?? null) || $recovery['chunk_size'] <= 0
            || ! hash_equals(CatalogImportAssortmentPolicy::seal($run->id, $recovery), $recovery['seal'] ?? ''))) {
            $statusService->fail($run, 'Маркер восстановления изменён или повреждён.');

            return;
        }
        if ($recovery !== null && ($this->recoveryToken !== ($recovery['token'] ?? null)
            || $this->expectedCursor === null || $this->expectedCursor < $recovery['cursor']
            || ($this->expectedCursor - $recovery['cursor']) % $recovery['chunk_size'] !== 0
            || $run->current_row < $this->expectedCursor
            || $run->current_row >= min($run->total_rows, $this->expectedCursor + $recovery['chunk_size']))) {
            return; // Old deliveries and completed windows cannot create a second continuation chain.
        }

        if (($run->prepared_rows['format_version'] ?? null) !== 2
            || ($run->prepared_rows['identity_version'] ?? null) !== 1
            || ! is_string($run->prepared_rows['sheet'] ?? null) || $run->prepared_rows['sheet'] === ''
            || isset($run->prepared_rows['catalog_mode']) || ! $run->isSnapshotCatalogImport()) {
            $statusService->fail($run, 'Подготовка выполнена старой версией импорта. Загрузите файл заново для полной проверки.');

            return;
        }
        app(CatalogImportIdentity::class)->loadExisting();
        $catalogMutated = false;

        try {
            // Fail once before processing rows if deployment left persistent media unwritable.
            app(ImportMediaDirectory::class)->prepare();
            if ($run->usesPairedPlan()) {
                app(CatalogImportSnapshot::class)->validateFullScope($run);
            }
            if ($recovery !== null) {
                if (! hash_equals($recovery['metadata_sha256'], CatalogImportCanceledFullRecovery::metadataHash($run))
                    || ! is_file($run->prepared_rows['path'])
                    || ! hash_equals($recovery['prepared_sha256'], (string) hash_file('sha256', $run->prepared_rows['path']))) {
                    throw new RuntimeException('Подготовленный план восстановления изменился.');
                }
            }
            $offset = (int) $run->current_row;
            $limit = (int) $run->chunk_size;
            if ($recovery !== null) {
                if ($run->chunk_size !== $recovery['chunk_size']) {
                    throw new RuntimeException('Размер восстановленного чанка изменился.');
                }
                $limit = min($limit, $this->expectedCursor + $limit - $offset);
            }
            $rows = $reader->readPreparedChunk($run->prepared_rows, $offset, $limit);
            if ($recovery !== null && ! hash_equals($recovery['prepared_sha256'], (string) hash_file('sha256', $run->prepared_rows['path']))) {
                throw new RuntimeException('Подготовленный файл изменился во время чтения чанка.');
            }
            $processed = count($rows);

            if ($processed === 0 && $run->isSnapshotCatalogImport() && $offset < $run->total_rows) {
                throw new RuntimeException('Подготовленные строки закончились до завершения импорта.');
            }

            $processedInChunk = 0;

            app(CatalogImportProductDefaults::class)->assertHeadersReady($run->detail_columns ?? []);
            app(CatalogConfigurations::class)->prime(array_column($run->detail_columns ?? [], 'part_type_id'));
            foreach ($rows as $index => $row) {
                $rowNumber = $row['_row_number'] ?? ($offset + $index + 3);

                try {
                    $continue = app(ImportRowCommit::class)->run($run, $offset + $index, 'saved', function () use ($rowProcessor, $run, $row, $rowNumber): void {
                        $rowProcessor->process(
                            run: $run,
                            row: $row,
                            detailColumns: $run->detail_columns ?? [],
                            rowNumber: $rowNumber,
                        );
                    });
                    $catalogMutated = true;
                } catch (Throwable $e) {
                    $continue = app(ImportRowCommit::class)->run($run, $offset + $index, 'error', function () use ($logger, $run, $rowNumber, $e): void {
                        $logger->error($run, 'Ошибка обработки строки импорта', [
                            'row' => $rowNumber,
                            'error' => $e->getMessage(),
                        ]);
                    });
                }

                if (! $continue) {
                    return;
                }
                $processedInChunk++;

                if ($processedInChunk % self::PROGRESS_CHECKPOINT_SIZE === 0) {
                    $run = $statusService->updateRowsProgress($run, $offset + $processedInChunk);

                    if (! $run->status?->isRowsRunning()) {
                        return;
                    }
                }
            }

            $run = $statusService->updateRowsProgress($run, $offset + $processedInChunk);

            if (! $run->status?->isRowsRunning()) {
                return;
            }

            $logger->info($run, 'Чанк прочитан', [
                'offset' => $offset,
                'count' => $processedInChunk,
                'processed_rows' => $run->processed_rows,
                'total_rows' => $run->total_rows,
            ]);

            if ($run->processed_rows >= $run->total_rows) {
                $archived = 0;
                $run->refresh();

                if ($run->errors_count > 0) {
                    DB::transaction(function () use ($run, $logger, $statusService): void {
                        $run->forceFill([
                            'archive_skipped' => true,
                            'archive_skip_reason' => 'row_errors',
                        ])->save();

                        $logger->warning($run, 'Автоархивация пропущена, потому что во время импорта были ошибки строк.', [
                            'errors_count' => $run->errors_count,
                        ]);
                        $statusService->failFromRowErrors($run);
                    });

                    return;
                }

                if ($run->status?->isRowsRunning()) {
                    $archived = app(CatalogImportSnapshot::class)->finalize($run, fn (): int => $products->archiveMissingProducts($run));
                    $catalogMutated = true;
                }

                $statusService->markRowsDone($run);
                if ($recovery !== null && $run->fresh()->status === ImportRunStatus::ProcessingImages) {
                    app(ImportImageRecovery::class)->recover($run);
                }
                $logger->info($run, 'Строки импорта завершены', [
                    'archived_products' => $archived,
                    'archive_skipped' => (bool) $run->fresh()->archive_skipped,
                    'queued_images' => $run->fresh()->queued_images,
                ]);

                return;
            }

            $run->refresh();
            if ($run->status?->isRowsRunning()) {
                CatalogImportChunkJob::dispatch($run->getKey(), self::continuationCursor($run), $recovery['token'] ?? null)->onQueue('imports');
            }
        } catch (Throwable $e) {
            // A logging/notification failure after the atomic publication must not
            // reclassify an already applied snapshot as a failed row import.
            if ($run->isSnapshotCatalogImport() && in_array($run->fresh()->status, [ImportRunStatus::Done, ImportRunStatus::ProcessingImages], true)) {
                report($e);

                return;
            }
            $statusService->fail($run, $e->getMessage());
        } finally {
            if ($catalogMutated) {
                app(PublicCatalogCache::class)->invalidateVehicleNavigation();
            }
        }
    }
}
