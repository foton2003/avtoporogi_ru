<?php

namespace App\Jobs;

use App\Enums\ImportRunStatus;
use App\Models\ImportRun;
use App\Services\Catalog\CatalogConfigurationInstallation;
use App\Services\Catalog\CatalogConfigurations;
use App\Services\Catalog\CatalogImportProtections;
use App\Services\Catalog\CatalogPriceGuard;
use App\Services\Import\CatalogImportAssortmentPolicy;
use App\Services\Import\CatalogImportPreviewService;
use App\Services\Import\CatalogImportProductDefaults;
use App\Services\Import\CatalogImportSnapshot;
use App\Services\Import\CatalogImportStartPreparation;
use App\Services\Import\CatalogImportStartState;
use App\Services\Import\CatalogImportTiming;
use App\Services\Import\CatalogImportTypeSchema;
use App\Services\Import\CatalogSourceContract;
use App\Services\Import\ImportPartTypeResolver;
use App\Services\Import\ImportRowProcessor;
use App\Services\ImportLogger;
use App\Services\ImportStatusService;
use App\Services\SpreadsheetReader;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class CatalogImportStartJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 600;

    public bool $failOnTimeout = true;

    public ?string $startToken = null;

    public function __construct(public int $importRunId)
    {
        // Serialized ownership survives Laravel's fresh command instance in failed().
        $this->startToken = (string) Str::uuid();
    }

    public function ownershipToken(): string
    {
        return $this->startToken ?? $this->job?->uuid() ?? ($this->startToken = (string) Str::uuid());
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('catalog-import-start-'.$this->importRunId))->releaseAfter(10)->expireAfter(630),
            (new WithoutOverlapping('catalog-import-source-'.ImportRun::whereKey($this->importRunId)->value('type')))
                ->shared()->releaseAfter(10)->expireAfter(630),
        ];
    }

    public function handle(SpreadsheetReader $reader, ImportStatusService $statusService, ImportLogger $logger,
        ImportRowProcessor $rowProcessor, ?CatalogImportProductDefaults $productDefaults = null): void
    {
        $run = ImportRun::findOrFail($this->importRunId);
        if ($run->import_mode === 'safe_partial') {
            app(CatalogSafePartialJob::class, ['importRunId' => $run->id, 'cursor' => null])->handle();

            return;
        }
        if ($run->isTerminal() || $run->status === ImportRunStatus::Paused || $run->initialized_at !== null) {
            return;
        }
        $state = app(CatalogImportStartState::class);
        $preparation = app(CatalogImportStartPreparation::class);
        $previousRun = CatalogImportTiming::$runId;
        CatalogImportTiming::$runId = $this->importRunId;
        try {
            $run = $state->claim($this);
            if (! $run) {
                return;
            }
            $productDefaults ??= app(CatalogImportProductDefaults::class);
            $preparation->run(function () use ($run, $reader, $statusService, $logger, $rowProcessor, $productDefaults, $state, $preparation): void {
                $runBinding = $this->runBinding($run);
                $fingerprint = CatalogImportTiming::measure('start.baseline', function () use ($preparation): string {
                    return DB::transaction(function () use ($preparation): string {
                        app(CatalogPriceGuard::class)->assertWritable();

                        return $preparation->fingerprint();
                    });
                }, ['run_id' => $run->id]);
                if ($run->usesPairedPlan()) {
                    app(CatalogImportPreviewService::class)->verifyFiles($run);
                }
                app(CatalogImportTypeSchema::class)->refresh();
                $absolutePath = Storage::disk('local')->path($run->stored_path);
                if (! is_file($absolutePath) || ! hash_equals((string) $run->file_hash, (string) hash_file('sha256', $absolutePath))) {
                    throw new RuntimeException('Загруженный XLSX изменился или недоступен.');
                }
                $prepare = fn () => [CatalogImportTiming::measure('start.prepare_rows', fn () => $reader->prepareRows($absolutePath), ['run_id' => $run->id]), $reader->readMergedDetailHeaders($absolutePath)];
                [$preparedRows, $headers] = $run->usesPairedPlan() && $run->configuration_path
                    ? app(CatalogImportTypeSchema::class)->withCsv(Storage::disk('local')->path($run->configuration_path), $prepare) : $prepare();
                if ($headers === []) {
                    throw new RuntimeException('Не найдены колонки деталей. Проверьте заголовки файла.');
                }
                $reader->withPreparedRows($absolutePath, $preparedRows, $headers, function () use ($run, $reader, $statusService, $logger, $rowProcessor, $productDefaults, $state, $preparation, $fingerprint, $runBinding, $absolutePath, $preparedRows, $headers): void {
                    $fullPlan = null;
                    if ($run->usesPairedPlan()) {
                        if (! $run->configuration_path) {
                            throw new RuntimeException('Для полного импорта обязательно загрузить CSV конфигураций.');
                        }
                        $csvPath = Storage::disk('local')->path($run->configuration_path);
                        $fullPlan = CatalogImportTiming::measure('start.preflight', fn () => app(CatalogSourceContract::class)->validate($absolutePath, $csvPath, $run->configuration_review['vehicle_decisions'] ?? [], $run->import_mode === 'full')['assortment'], ['run_id' => $run->id]);
                        if (! $fullPlan['execution_allowed']) {
                            throw new RuntimeException('Нет безопасных операций в подтверждённом плане импорта.');
                        }
                        $headers = array_filter($headers, fn ($h) => ! in_array(app(ImportPartTypeResolver::class)->structuralPath($h), $fullPlan['blocked_types'], true));
                    }
                    if ($run->usesPairedPlan()) {
                        CatalogImportTiming::measure('start.confirmation', function () use ($run): void {
                            $installation = app(CatalogConfigurationInstallation::class);
                            $review = $installation->previewImport($run);
                            $installation->assertImportConfirmation($run, $review);
                        }, ['run_id' => $run->id]);
                    }
                    $rowsHash = $preparedRows['sha256'];
                    CatalogImportTiming::measure('start.apply', function () use ($run, $reader, $statusService, $logger, $rowProcessor, $productDefaults, $state, $preparation, $fingerprint, $runBinding, $absolutePath, $fullPlan, $rowsHash, $preparedRows, $headers): void {
                        DB::transaction(function () use ($run, $reader, $statusService, $logger, $rowProcessor, $productDefaults, $state, $preparation, $fingerprint, $runBinding, $absolutePath, $fullPlan, $rowsHash, $preparedRows, $headers): void {
                            app(CatalogPriceGuard::class)->assertWritable();
                            $locked = ImportRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
                            $state->assertOwned($locked, $this);
                            if (! hash_equals($runBinding, $this->runBinding($locked))) {
                                throw new RuntimeException('Подтверждённые параметры импорта изменились во время подготовки.');
                            }
                            CatalogImportTiming::measure('start.freshness', fn () => $preparation->assertFresh($fingerprint), ['run_id' => $run->id]);
                            if ($locked->usesPairedPlan()) {
                                app(CatalogImportPreviewService::class)->verifyFiles($locked);
                            }
                            if (! hash_equals((string) $locked->file_hash, (string) hash_file('sha256', $absolutePath))
                                || ! hash_equals((string) $rowsHash, (string) hash_file('sha256', $preparedRows['path']))) {
                                throw new RuntimeException('Исходный или подготовленный файл изменился во время старта.');
                            }
                            if ($fullPlan !== null) {
                                CatalogImportTiming::measure('start.install', fn () => app(CatalogConfigurations::class)->install(Storage::disk('local')->path($locked->configuration_path), authorizedImportId: $locked->id), ['run_id' => $run->id]);
                                foreach ($fullPlan['exceptions'] as $exception) {
                                    $logger->warning($locked, 'Исключение полного импорта: '.$exception['code'], $exception);
                                }
                            }
                            $productDefaults->assertHeadersReady($headers);
                            foreach ($preparedRows['skipped_rows'] as $skipped) {
                                $logger->warning($locked, 'Строка пропущена: '.$skipped['reason'], ['row' => $skipped['row']]);
                            }
                            $headers = $rowProcessor->prepareDetailColumns($locked, $headers);
                            if ($fullPlan !== null) {
                                $preparedRows['full_scope'] = $fullPlan['full_scope'] + ['csv_sha256' => $locked->configuration_hash,
                                    'matrix_version' => app(CatalogImportProtections::class)->matrixFingerprint()];
                                $preparedRows['full_scope']['seal'] = CatalogImportAssortmentPolicy::seal($locked->id, $preparedRows['full_scope']);
                            }
                            $preparedRows['sha256'] = $rowsHash;
                            $totalRows = count($preparedRows['offsets']);
                            $preparedRows['expected_products'] = CatalogImportTiming::measure('start.snapshot', fn () => app(CatalogImportSnapshot::class)->prepare($locked, $preparedRows, $headers, $reader, $fullPlan), ['run_id' => $run->id]);
                            $locked->forceFill(['total_rows' => $totalRows, 'detail_columns' => $headers, 'prepared_rows' => $preparedRows,
                                'initialized_at' => now(), 'heartbeat_at' => now()])->save();
                            $logger->info($locked, 'Импорт запущен', ['total_rows' => $totalRows, 'chunk_size' => $locked->chunk_size]);
                            if ($totalRows === 0) {
                                $statusService->markDone($locked);
                                $logger->warning($locked, 'Файл не содержит строк данных');
                            } else {
                                $chunk = (new CatalogImportChunkJob($locked->id))->onQueue('imports');
                                $connection = config('queue.default');
                                $cfg = config('queue.connections.'.$connection);
                                ($cfg['driver'] ?? '') === 'database' && ($cfg['connection'] ?? config('database.default')) === config('database.default')
                                    ? $chunk->beforeCommit() : $chunk->afterCommit();
                                Bus::dispatch($chunk); // Database queue + initialization commit or roll back together.
                            }
                        });
                    }, ['run_id' => $run->id]);
                });
            });
        } catch (Throwable $e) {
            $state->fail($this, $e->getMessage());
        } finally {
            CatalogImportTiming::$runId = $previousRun;
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(CatalogImportStartState::class)->fail($this, $exception?->getMessage() ?? 'Старт импорта превысил время или число попыток.');
    }

    private function runBinding(ImportRun $run): string
    {
        return hash('sha256', json_encode($run->only(['type', 'import_mode', 'stored_path', 'file_hash', 'configuration_path', 'configuration_hash',
            'configuration_review', 'configuration_confirmed_hash', 'configuration_confirmed_by', 'configuration_confirmed_at', 'chunk_size']), JSON_THROW_ON_ERROR));
    }
}
