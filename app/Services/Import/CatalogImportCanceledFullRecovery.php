<?php

namespace App\Services\Import;

use App\Enums\AdminPermission;
use App\Enums\ImportRunStatus;
use App\Jobs\CatalogImportChunkJob;
use App\Jobs\CatalogImportFullRecoveryJob;
use App\Models\CatalogImportPreview;
use App\Models\ImportLog;
use App\Models\ImportRun;
use App\Models\PartType;
use App\Models\Product;
use App\Models\User;
use App\Services\Catalog\CatalogConfigurationInstallation;
use App\Services\Catalog\CatalogConfigurations;
use App\Services\Catalog\CatalogImportProtections;
use App\Services\Catalog\CatalogPriceGuard;
use App\Services\Catalog\CatalogVariantDifference;
use App\Services\ImportLogger;
use App\Services\SpreadsheetReader;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Explicit, fail-closed continuation of a canceled, initialized, confirmed FULL. */
final class CatalogImportCanceledFullRecovery
{
    public const MARKER = 'canceled_full_recovery';

    public function candidate(ImportRun $run): bool
    {
        return $run->type === 'catalog' && $run->import_mode === 'full' && $run->initialized_at !== null
            && $run->total_rows > 0 && $run->current_row >= 0 && $run->current_row < $run->total_rows
            && $run->processed_rows === $run->current_row && $run->errors_count === 0
            && ($run->status === ImportRunStatus::Canceled || ($run->status?->isRowsRunning()
                && $run->logs()->where('context->full_recovery->state', 'pending')->exists()));
    }

    /** Short HTTP path: no files, planner, identity scans or catalogue writes. */
    public function requestRecovery(int $id, User $user): bool
    {
        abort_unless($user->canPerformAdminAction(AdminPermission::ManageCatalogImports), 403);

        return DB::transaction(function () use ($id, $user): bool {
            $run = ImportRun::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($run->logs()->whereIn('context->full_recovery_request->state', ['requested', 'working'])->exists()) {
                return false;
            }
            $marker = $run->prepared_rows[self::MARKER] ?? null;
            if ($run->status?->isRowsRunning() && is_array($marker)) {
                $prior = isset($marker['request_id']) ? ImportLog::find($marker['request_id']) : null;
                if ($prior !== null && ($prior->context['full_recovery_request']['state'] ?? null) === 'rejected'
                    && $run->logs()->where('context->full_recovery->token', $marker['token'])
                        ->where('context->full_recovery->state', 'pending')->exists()) {
                    $request = ['state' => 'requested', 'actor' => $user->id, 'fingerprint' => $this->runFingerprint($run)];
                    $request['seal'] = CatalogImportAssortmentPolicy::seal($id, $request);
                    $prior->update(['context' => ['full_recovery_request' => $request], 'level' => 'info', 'message' => 'Повторно запрошена доставка проверенного FULL']);
                    Queue::connection('database')->push((new CatalogImportFullRecoveryJob($prior->id))->beforeCommit(), '', 'imports');

                    return true;
                }

                return false;
            }
            $this->require($this->candidate($run), 'Импорт не подходит для проверки восстановления FULL.');
            $cfg = config('queue.connections.database');
            $this->require(config('queue.default') === 'database' && ($cfg['driver'] ?? null) === 'database'
                && ($cfg['connection'] ?? config('database.default')) === config('database.default'), 'Нужна database queue на соединении каталога.');
            $request = ['state' => 'requested', 'actor' => $user->id, 'fingerprint' => $this->runFingerprint($run)];
            $request['seal'] = CatalogImportAssortmentPolicy::seal($id, $request);
            $log = $run->logs()->create(['level' => 'info', 'message' => 'Запрошена фоновая проверка восстановления FULL',
                'context' => ['full_recovery_request' => $request]]);
            Queue::connection('database')->push((new CatalogImportFullRecoveryJob($log->id))->beforeCommit(), '', 'imports');

            return true;
        });
    }

    public function workRequest(int $requestId): void
    {
        $log = ImportLog::findOrFail($requestId);
        $request = $log->context['full_recovery_request'] ?? [];
        if (in_array($request['state'] ?? null, ['completed', 'rejected'], true)) {
            return;
        }
        try {
            $unsigned = $request;
            $unsigned['state'] = 'requested';
            unset($unsigned['error']);
            $this->require(hash_equals(CatalogImportAssortmentPolicy::seal($log->import_run_id, $unsigned), $request['seal'] ?? ''), 'Запрос восстановления повреждён.');
            $run = ImportRun::findOrFail($log->import_run_id);
            $alreadyStarted = ($run->prepared_rows[self::MARKER]['request_id'] ?? null) === $requestId;
            $this->require($alreadyStarted || hash_equals($request['fingerprint'], $this->runFingerprint($run)), 'Импорт изменился после административного подтверждения.');
            if ($alreadyStarted && $run->logs()->where('context->full_recovery->token', $run->prepared_rows[self::MARKER]['token'])
                ->where('context->full_recovery->state', 'queued')->exists()) {
                $context = $log->context;
                $context['full_recovery_request']['state'] = 'completed';
                $log->update(['context' => $context]);

                return;
            }
            $context = $log->context;
            $context['full_recovery_request']['state'] = 'working';
            $log->update(['context' => $context]);
            $this->recover($run->id, User::findOrFail($request['actor']), $requestId);
            $context['full_recovery_request']['state'] = 'completed';
            $log->update(['context' => $context, 'message' => 'FULL восстановлен после фоновой проверки; чанк поставлен в imports']);
        } catch (Throwable $e) {
            $context = $log->context;
            $current = ImportRun::find($log->import_run_id);
            $context['full_recovery_request']['state'] = ($current?->prepared_rows[self::MARKER]['request_id'] ?? null) === $requestId ? 'working' : 'rejected';
            $context['full_recovery_request']['error'] = $e instanceof ValidationException ? implode(' ', $e->validator->errors()->all()) : $e->getMessage();
            $log->update(['context' => $context, 'level' => 'error', 'message' => 'Проверка восстановления FULL отклонена: '.$context['full_recovery_request']['error']]);
            throw $e;
        }
    }

    /** No writes, queue dispatch or state transition. Intended for the local CLI inspection. */
    public function inspect(int $id): array
    {
        return $this->exclusive($id, function () use ($id): array {
            DB::beginTransaction();
            try {
                $run = ImportRun::findOrFail($id);
                $this->require($run->status === ImportRunStatus::Canceled, 'Проверка предназначена для отменённого FULL.');
                $hash = $this->validate($run);

                return ['run_id' => $id, 'eligible' => true, 'current_row' => $run->current_row,
                    'total_rows' => $run->total_rows, 'prepared_sha256' => $hash, 'applied' => false];
            } finally {
                DB::rollBack();
            }
        });
    }

    private function runFingerprint(ImportRun $run): string
    {
        return hash('sha256', json_encode(self::canonical($run->getRawOriginal()), JSON_THROW_ON_ERROR));
    }

    /** true means a new durable request/delivery, false means an already delivered request. */
    public function recover(int $id, User $user, ?int $requestId = null): bool
    {
        abort_unless($user->canPerformAdminAction(AdminPermission::ManageCatalogImports), 403);
        [$changed, $token] = $this->exclusive($id, function () use ($id, $user, $requestId): array {
            return DB::transaction(function () use ($id, $user, $requestId): array {
                app(CatalogPriceGuard::class)->assertWritable();
                $run = ImportRun::whereKey($id)->lockForUpdate()->firstOrFail();
                if ($requestId !== null && $run->status === ImportRunStatus::Canceled) {
                    $request = $run->logs()->whereKey($requestId)->firstOrFail()->context['full_recovery_request'];
                    $this->require(hash_equals($request['fingerprint'], $this->runFingerprint($run)), 'Импорт изменился до получения блокировки восстановления.');
                }
                $marker = $run->prepared_rows[self::MARKER] ?? null;
                if ($run->status?->isRowsRunning() && is_array($marker)) {
                    $this->require(is_string($marker['token'] ?? null) && hash_equals(CatalogImportAssortmentPolicy::seal($run->id, $marker), $marker['seal'] ?? ''), 'Маркер восстановления повреждён.');
                    $journal = $this->journal($run, $marker['token']);
                    $this->require($journal !== null, 'Не найден журнал запроса восстановления.');
                    $this->require(in_array($journal->context['full_recovery']['state'] ?? null, ['pending', 'queued'], true), 'Журнал восстановления не допускает повторной отправки.');

                    return [$journal->context['full_recovery']['state'] === 'pending', $marker['token']];
                }
                $this->require($run->status === ImportRunStatus::Canceled, 'Восстановление разрешено только для отменённого FULL.');
                $preparedHash = $this->validate($run, requestId: $requestId);
                foreach ($run->logs()->where('context->full_recovery->state', 'pending')->lockForUpdate()->get() as $old) {
                    $context = $old->context;
                    $context['full_recovery']['state'] = 'superseded';
                    $old->update(['context' => $context]);
                }
                $token = (string) Str::uuid();
                $prepared = $run->prepared_rows;
                $prepared[self::MARKER] = ['request_id' => $requestId, 'token' => $token, 'cursor' => $run->current_row,
                    'chunk_size' => $run->chunk_size, 'prepared_sha256' => $preparedHash, 'metadata_sha256' => self::metadataHash($run), 'canceled_at' => $run->finished_at->toISOString()];
                $prepared[self::MARKER]['seal'] = CatalogImportAssortmentPolicy::seal($run->id, $prepared[self::MARKER]);
                $run->forceFill(['prepared_rows' => $prepared, 'status' => ImportRunStatus::RunningRows,
                    'finished_at' => null, 'last_error' => null, 'heartbeat_at' => now()])->save();
                app(ImportLogger::class)->info($run, 'Проверено восстановление отменённого FULL; ожидается отправка задания', [
                    'full_recovery' => ['token' => $token, 'state' => 'pending', 'cursor' => $run->current_row, 'requested_by' => $user->id],
                ]);

                return [true, $token];
            });
        });
        if ($changed) {
            // Durable intent survives a process/queue failure between these commits.
            // The delivery transaction inserts into the same DB and marks the journal atomically.
            DB::afterCommit(fn () => $this->deliver($id, $token));
        }

        return $changed;
    }

    private function deliver(int $id, string $token): void
    {
        $this->exclusive($id, function () use ($id, $token): void {
            DB::transaction(function () use ($id, $token): void {
                app(CatalogPriceGuard::class)->assertWritable();
                $run = ImportRun::whereKey($id)->lockForUpdate()->firstOrFail();
                $journal = $this->journal($run, $token);
                $this->require($journal !== null && ($run->prepared_rows[self::MARKER]['token'] ?? null) === $token,
                    'Запрос восстановления устарел.');
                if ($journal->context['full_recovery']['state'] === 'queued') {
                    return;
                }
                $this->require($journal->context['full_recovery']['state'] === 'pending', 'Запрос отправки уже отменён.');
                $this->require($run->status === ImportRunStatus::RunningRows, 'Отправка отменена: состояние импорта изменилось.');
                $preparedHash = $this->validate($run, true);
                $this->require(hash_equals($run->prepared_rows[self::MARKER]['prepared_sha256'], $preparedHash)
                    && hash_equals($run->prepared_rows[self::MARKER]['metadata_sha256'], self::metadataHash($run)), 'Подготовленный план изменился после проверки.');
                $marker = $run->prepared_rows[self::MARKER];
                $this->require($marker['cursor'] === $run->current_row && $marker['chunk_size'] === $run->chunk_size,
                    'Смещение или размер чанка изменились после проверки.');
                $jobId = Queue::connection('database')->push((new CatalogImportChunkJob($run->id, $run->current_row, $token))->beforeCommit(), '', 'imports');
                $context = $journal->context;
                $context['full_recovery']['state'] = 'queued';
                $context['full_recovery']['job_id'] = $jobId;
                $journal->update(['context' => $context]);
            });
        });
    }

    private function journal(ImportRun $run, string $token): ?ImportLog
    {
        return $run->logs()->where('context->full_recovery->token', $token)->lockForUpdate()->first();
    }

    private function validate(ImportRun $run, bool $pending = false, ?int $requestId = null): string
    {
        $this->require(app(CatalogPriceGuard::class)->lock() !== null, 'Нет блокировки каталога для безопасного восстановления.');
        $this->require($run->type === 'catalog' && $run->import_mode === 'full' && $run->usesPairedPlan()
            && $run->initialized_at !== null && $run->started_at !== null, 'Нет инициализированного парного FULL-плана.');
        $this->require($run->errors_count === 0 && $run->archived_products === 0 && ! $run->archive_skipped
            && ! isset($run->prepared_rows['full_archive_nonce']), 'Есть ошибки строк или признаки начавшейся финализации.');
        $this->require(is_int($run->total_rows) && is_int($run->current_row) && is_int($run->processed_rows) && is_int($run->chunk_size)
            && $run->total_rows > 0 && $run->current_row >= 0 && $run->current_row < $run->total_rows
            && $run->processed_rows === $run->current_row && $run->chunk_size > 0, 'Некорректные счётчики строк или размер чанка.');
        $requestId ??= $run->prepared_rows[self::MARKER]['request_id'] ?? null;
        $cfg = config('queue.connections.database');
        $this->require(config('queue.default') === 'database' && ($cfg['driver'] ?? null) === 'database'
            && ($cfg['connection'] ?? config('database.default')) === config('database.default')
            && ($cfg['retry_after'] ?? 0) > 600, 'Нужна проверяемая database queue на соединении каталога с retry_after > 600.');
        $this->require(! ImportRun::whereKeyNot($run->id)->whereIn('status', [ImportRunStatus::Running, ImportRunStatus::RunningRows,
            ImportRunStatus::Paused, ImportRunStatus::ProcessingImages])->exists(), 'Другой незавершённый импорт конфликтует с восстановлением.');
        foreach (DB::table($cfg['table'] ?? 'jobs')->whereIn('queue', ['imports', 'imports-images', 'default'])->lockForUpdate()->get() as $job) {
            $payload = json_decode($job->payload, true);
            $this->require(is_array($payload), 'Не удалось проверить содержимое очереди.');
            $name = $payload['displayName'] ?? '';
            if ($requestId !== null && $name === CatalogImportFullRecoveryJob::class) {
                $command = unserialize($payload['data']['command'] ?? '', ['allowed_classes' => [CatalogImportFullRecoveryJob::class]]);
                if ($command instanceof CatalogImportFullRecoveryJob && $command->requestId === $requestId) {
                    continue; // Only the delivery doing this verification; never a chunk/image job.
                }
            }
            $this->require($job->queue === 'default' && ! str_starts_with($name, 'App\\Jobs\\Catalog')
                && ! str_starts_with($name, 'App\\Jobs\\Download'), 'Есть ожидающие или зарезервированные задания импорта/изображений.');
        }
        if ($pending) {
            $marker = $run->prepared_rows[self::MARKER] ?? [];
            $this->require(hash_equals(CatalogImportAssortmentPolicy::seal($run->id, $marker), $marker['seal'] ?? ''), 'Маркер восстановления изменён.');
        }
        $timeoutAt = $this->timeoutEvidence($run);
        $canceledAt = $pending ? $run->prepared_rows[self::MARKER]['canceled_at'] ?? null : $run->finished_at;
        $this->require($canceledAt !== null, 'Нет времени отмены импорта.');
        $canceledAt = Carbon::parse($canceledAt);
        $this->require($run->started_at->lte($run->initialized_at) && $run->initialized_at->lte($canceledAt), 'Нарушена последовательность запуска и отмены.');
        $this->require($timeoutAt <= $canceledAt && $canceledAt->lte(now()->subSeconds(max(660, $cfg['retry_after']))),
            'Нет подтверждения истечения аренды после тайм-аута и отмены. Повторите позже.');
        app(CatalogImportPreviewService::class)->verifyFiles($run);
        app(CatalogImportSnapshot::class)->validateFullScope($run);
        $this->confirmation($run);
        [$rows, $preparedHash] = $this->sourceRows($run);
        $this->products($run, $rows);
        $this->replay($run, $rows);
        $images = app(ImportImageRecovery::class)->inspect($run, true);
        $this->require($images['conflicts'] === [], 'Неоднозначный журнал изображений: '.implode(', ', $images['conflicts']));
        $this->require(array_diff(array_keys($images['counts']), ['finished', 'lost']) === [],
            'Есть активные задания изображений или ещё не истекла их аренда.');
        app(CatalogImportPreviewService::class)->verifyFiles($run);

        return $preparedHash;
    }

    private function timeoutEvidence(ImportRun $run): Carbon
    {
        $cfg = config('queue.failed');
        $this->require(in_array($cfg['driver'] ?? null, ['database', 'database-uuids'], true)
            && ($cfg['database'] ?? config('database.default')) === config('database.default'), 'История failed_jobs недоступна на соединении каталога.');
        $found = null;
        foreach (DB::table($cfg['table'] ?? 'failed_jobs')->where('queue', 'imports')->where('connection', 'database')->orderBy('id')->cursor() as $row) {
            $payload = json_decode($row->payload, true);
            if (($payload['displayName'] ?? null) !== CatalogImportChunkJob::class
                || ! str_contains($row->exception, 'TimeoutExceededException')) {
                continue;
            }
            try {
                $job = unserialize($payload['data']['command'] ?? '', ['allowed_classes' => [CatalogImportChunkJob::class]]);
                if ($job instanceof CatalogImportChunkJob && $job->importRunId === $run->id) {
                    $at = Carbon::parse($row->failed_at);
                    if ($found === null || $at->gt($found)) {
                        $found = $at;
                    }
                }
            } catch (Throwable) {
                // An unreadable historical entry is never evidence for this run.
            }
        }
        $this->require($found !== null, 'В failed_jobs нет доказанного тайм-аута CatalogImportChunkJob этого импорта.');

        return $found;
    }

    private function confirmation(ImportRun $run): void
    {
        $review = $run->configuration_review;
        $scope = $run->prepared_rows['full_scope'];
        $this->require($run->configuration_confirmed_at !== null && $run->configuration_confirmed_by !== null
            && is_array($review) && ($review['execution_allowed'] ?? false) && ($review['schema_ready'] ?? false)
            && hash_equals((string) $run->configuration_hash, (string) $run->configuration_confirmed_hash)
            && hash_equals((string) $scope['excel_sha256'], (string) $run->file_hash)
            && hash_equals((string) $scope['csv_sha256'], (string) $run->configuration_hash)
            && hash_equals((string) $scope['hash'], (string) ($review['assortment_hash'] ?? '')),
            'Подтверждение администратора не соответствует сохранённому плану и файлам.');
        app(CatalogConfigurationInstallation::class)->assertVehicleDecisions($review, $review['vehicle_decisions'] ?? []);
        $this->require($this->same($scope['vehicle_decisions'], $review['vehicle_decisions']), 'Решения по автомобилям изменились.');
        $preview = CatalogImportPreview::where('import_run_id', $run->id)->first();
        $this->require($preview !== null && $preview->state === 'confirmed'
            && (string) $preview->confirmed_by === (string) $run->configuration_confirmed_by,
            'Нет сохранённого подтверждённого предпросмотра. Автоматическое согласие запрещено.');
        $decisions = $review['vehicle_decisions'] ?? [];
        ksort($decisions);
        $this->require($this->same($preview->decisions ?? [], $decisions)
            && hash_equals((string) $preview->prepared_decisions_hash, hash('sha256', json_encode($decisions, JSON_THROW_ON_ERROR)))
            && ($preview->summary['pending_vehicles'] ?? null) === 0
            && ($preview->summary['confirmation'] ?? null) === ($review['confirmation'] ?? null), 'Решения или токен подтверждённого предпросмотра изменились.');
        $report = app(CatalogImportPreviewService::class)->report($preview);
        foreach (['confirmation', 'matrix_confirmation', 'run_id', 'csv_sha256', 'vehicle_decisions', 'assortment_hash',
            'excluded_types', 'new_vehicle_identities', 'variant_counts', 'variant_valid', 'configuration_valid', 'execution_allowed', 'schema_ready'] as $field) {
            $this->require(isset($report[$field], $review[$field]) && $this->same($report[$field], $review[$field]),
                'Подтверждённый отчёт изменён: '.$field.'.');
        }
    }

    private function sourceRows(ImportRun $run): array
    {
        $prepared = $run->prepared_rows;
        $reader = app(SpreadsheetReader::class);
        $xlsx = Storage::disk('local')->path($run->stored_path);
        $this->require(($prepared['snapshot_version'] ?? null) === 1 && ($prepared['format_version'] ?? null) === 2
            && ($prepared['identity_version'] ?? null) === 1 && ! isset($prepared['catalog_mode'])
            && ($prepared['sheet'] ?? null) === $reader->sheetName($xlsx)
            && is_array($prepared['offsets'] ?? null) && array_is_list($prepared['offsets'])
            && count($prepared['offsets']) === $run->total_rows && is_file($prepared['path'] ?? '')
            && realpath($prepared['path']) === realpath($xlsx.'.rows.jsonl'), 'Подготовленные строки или их метаданные не соответствуют исходнику.');
        $stream = fopen($prepared['path'], 'rb');
        $this->require(is_resource($stream), 'Подготовленный файл недоступен.');
        $rows = $skipped = [];
        $hash = hash_init('sha256');
        try {
            foreach ($reader->catalogRows($xlsx) as $entry) {
                if ($entry['row'] === null) {
                    $skipped[] = ['row' => $entry['number'], 'reason' => $entry['reason']];

                    continue;
                }
                $offset = count($rows);
                $row = $entry['row'];
                $row['_row_number'] = $entry['number'];
                $start = ftell($stream);
                $line = fgets($stream);
                hash_update($hash, $line ?: '');
                $this->require(($prepared['offsets'][$offset] ?? null) === $start
                    && $this->same(json_decode($line ?: 'null', true, flags: JSON_THROW_ON_ERROR), $row),
                    'Подготовленная строка или смещение изменены: '.$entry['number'].'.');
                $rows[] = $row;
            }
            $this->require(count($rows) === $run->total_rows && fgets($stream) === false
                && $this->same($skipped, $prepared['skipped_rows'] ?? []), 'Количество строк или диагностика исходника изменились.');
        } finally {
            fclose($stream);
        }
        $preparedHash = hash_final($hash);
        $this->require(hash_equals($preparedHash, (string) hash_file('sha256', $prepared['path'])), 'Подготовленный файл изменился во время проверки.');
        $headers = $reader->readMergedDetailHeaders($xlsx);
        $expectedHeaders = array_filter($headers, fn ($header) => ! in_array(app(ImportPartTypeResolver::class)->structuralPath($header), $run->configuration_review['excluded_types'] ?? [], true));
        $this->require(array_diff_key($expectedHeaders, $run->detail_columns ?? []) === []
            && array_diff_key($run->detail_columns ?? [], $expectedHeaders) === [], 'Изменён набор колонок деталей.');
        foreach ($run->detail_columns ?? [] as $index => $header) {
            $path = $header['part_type_full_slug'] ?? '';
            $this->require(isset($headers[$index]) && app(ImportPartTypeResolver::class)->structuralPath($headers[$index]) === $path
                && PartType::whereKey($header['part_type_id'] ?? 0)->where('full_slug', $path)->where('product_category_id', $header['product_category_id'] ?? 0)->exists(),
                'Изменены подготовленные колонки или типы деталей.');
        }
        $this->require(($run->detail_columns ?? []) !== [], 'Нет подготовленных колонок деталей.');
        app(CatalogImportProductDefaults::class)->assertHeadersReady($run->detail_columns);

        return [$rows, $preparedHash];
    }

    private function products(ImportRun $run, array $rows): void
    {
        $scope = $run->prepared_rows['full_scope'];
        $keys = [];
        foreach ($rows as $position => $row) {
            foreach ($scope['rows'][$row['_row_number']] ?? [] as $path => $item) {
                $keys[$item['key']] ??= ['position' => $position, 'row' => $row, 'path' => $path, 'item' => $item];
            }
        }
        $items = DB::table('catalog_import_snapshot_items')->where('import_run_id', $run->id)->orderBy('id')->get();
        $this->require($items->count() === ($run->prepared_rows['expected_products'] ?? null), 'Снимок ожидаемых товаров неполон.');
        $this->require(array_diff_key($keys, $items->keyBy('import_key')->all()) === [], 'В снимке отсутствуют ключи подписанного плана.');
        $byPosition = [];
        $owned = $created = $updated = 0;
        $identity = app(CatalogImportIdentity::class);
        $identity->loadExisting();
        $protected = array_fill_keys(app(CatalogImportProtections::class)->ids(), true);
        $matrix = app(CatalogConfigurations::class);
        $matrix->prime(array_column($run->detail_columns, 'part_type_id'));
        foreach ($items->chunk(100) as $batch) {
            $products = Product::withTrashed()->with('fitments.generation.model.make', 'partType', 'variants.optionValues.group')
                ->whereIn('id', $batch->pluck('product_id')->filter())->get()->keyBy('id');
            foreach ($batch as $record) {
                if (! isset($keys[$record->import_key])) {
                    $this->require($record->product_id !== null && in_array($record->product_id, $scope['readonly_present'], true)
                        && isset($products[$record->product_id]) && $products[$record->product_id]->import_key === $record->import_key
                        && ! $products[$record->product_id]->trashed(), 'Посторонний товар в снимке.');

                    continue;
                }
                $expected = $keys[$record->import_key];
                $byPosition[$expected['position']][] = $record->product_id !== null;
                if ($record->product_id === null) {
                    $this->require($expected['position'] >= $run->current_row, 'Потерян обработанный товар перед сохранённым смещением.');

                    continue;
                }
                $p = $products->get($record->product_id);
                $this->require($p !== null && ! $p->trashed() && $p->import_key === $record->import_key && $p->import_source === $run->type
                    && (string) $p->last_import_run_id === (string) $run->id && $p->partType?->full_slug === $expected['path']
                    && ! isset($protected[$p->id]), 'Товар #'.$record->product_id.' отсутствует, защищён или сменил владельца/идентичность.');
                $fitment = $p->fitments->count() === 1 ? $p->fitments->first() : null;
                $this->require($fitment !== null && $fitment->is_primary && $fitment->note === null
                    && $fitment->generation?->model?->make !== null, 'Применимость товара #'.$p->id.' изменена или удалена.');
                $identity->assertMaterializedProduct($run, $expected['row'], $expected['path'], $p);
                $diff = app(CatalogVariantDifference::class)->compare($p, $matrix->rows($p->part_type_id), $matrix->canRetireManagedProduct($p));
                $this->require(! $diff['changed'], 'Варианты/цены товара #'.$p->id.' не согласованы с матрицей.');
                $owned++;
                $expected['item']['product_id'] === null ? $created++ : $updated++;
                $this->require($expected['position'] < $run->current_row + $run->chunk_size, 'Есть товары за границей повторяемого чанка.');
            }
        }
        $gap = false;
        ksort($byPosition);
        foreach ($byPosition as $position => $present) {
            $all = ! in_array(false, $present, true);
            $none = ! in_array(true, $present, true);
            $this->require($all || $none, 'Частично сохранена транзакционная строка '.$position.'.');
            $this->require(! ($gap && $all), 'Обработанные товары не образуют последовательный префикс строк.');
            if ($none) {
                $gap = true;
            }
        }
        $this->require($created === $run->created_products && $updated <= $run->updated_products
            && Product::withTrashed()->where('last_import_run_id', $run->id)->count() === $owned,
            'Счётчики и уже сохранённые товары не согласованы со снимком.');
    }

    /** The same identity/binding/fingerprint preconditions as the row processor, read-only. */
    private function replay(ImportRun $run, array $rows): void
    {
        $scope = $run->prepared_rows['full_scope'];
        $identity = app(CatalogImportIdentity::class);
        $bindings = [];
        foreach (array_slice($rows, $run->current_row, $run->chunk_size) as $row) {
            foreach ($scope['rows'][$row['_row_number']] ?? [] as $path => $expected) {
                $actual = $identity->resolve($row, $path, $run->type, $run);
                $created = $expected['product_id'] === null && $actual['product_id'] !== null
                    && Product::whereKey($actual['product_id'])->where('last_import_run_id', $run->id)->exists();
                $this->require($actual['error'] === null && $actual['import_key'] === $expected['key']
                    && ($actual['product_id'] === $expected['product_id'] || $created),
                    'Нельзя безопасно повторить строку '.$row['_row_number'].': изменилась идентичность.');
                if (($expected['binding'] ?? null) !== null) {
                    $bindings[$expected['product_id']] = $expected;
                }
            }
        }
        foreach (array_chunk(array_keys($bindings), 100) as $ids) {
            $products = Product::withTrashed()->with('fitments.generation.model.make', 'variants.optionValues.group', 'images')->whereKey($ids)->get()->keyBy('id');
            foreach ($ids as $id) {
                $p = $products->get($id);
                $expected = $bindings[$id];
                $this->require($p !== null && hash_equals($expected['binding'], CatalogImportAssortmentPolicy::binding($p)), 'Изменены связи товара #'.$id.'.');
                if ((string) $p->last_import_run_id !== (string) $run->id && isset($expected['review_fingerprint'])) {
                    $this->require(hash_equals($expected['review_fingerprint'], CatalogSafePartialState::product($p)), 'Данные товара #'.$id.' изменились после подтверждения.');
                }
            }
        }
    }

    private function exclusive(int $id, callable $callback): mixed
    {
        $job = new CatalogImportChunkJob($id);
        $locks = [];
        try {
            foreach ($job->middleware() as $middleware) {
                $lock = app(CacheRepository::class)->lock($middleware->getLockKey($job), 630);
                $this->require($lock->get(), 'Обработчик импорта ещё держит блокировку чанка/источника.');
                $locks[] = $lock;
            }

            return $callback();
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }
    }

    public static function metadataHash(ImportRun $run): string
    {
        $prepared = array_intersect_key($run->prepared_rows ?? [], array_flip(['path', 'offsets', 'sheet', 'snapshot_version',
            'format_version', 'identity_version', 'skipped_rows', 'expected_products']));

        return hash('sha256', json_encode(self::canonical([$prepared, $run->detail_columns, $run->total_rows, $run->chunk_size,
            $run->type, $run->import_mode, $run->stored_path, $run->file_hash, $run->configuration_path, $run->configuration_hash,
            $run->configuration_confirmed_hash, $run->configuration_confirmed_by, $run->configuration_confirmed_at?->toISOString(),
            $run->initialized_at?->toISOString(), $run->configuration_review['confirmation'] ?? null,
            $run->prepared_rows['full_scope']['seal'] ?? null]), JSON_THROW_ON_ERROR));
    }

    private function same(mixed $a, mixed $b): bool
    {
        return self::canonical($a) === self::canonical($b);
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($v) => self::canonical($v), $value);
    }

    private function require(bool $valid, string $message): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['fullRecovery' => $message]);
        }
    }
}
