<?php

namespace App\Services\Import;

use App\Enums\AdminPermission;
use App\Enums\ImportRunStatus;
use App\Jobs\CatalogImportCsvStartJob;
use App\Jobs\CatalogImportPreviewJob;
use App\Jobs\CatalogImportStartJob;
use App\Jobs\CatalogSafePartialJob;
use App\Models\CatalogImportPreview;
use App\Models\ImportRun;
use App\Models\User;
use App\Services\Catalog\CatalogConfigurationInstallation;
use App\Services\ImportStatusService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Durable preparation envelope around the existing, authoritative importer review. */
class CatalogImportPreviewService
{
    public const KINDS = ['errors', 'preserved_details', 'new_vehicle_identities', 'bindings', 'added', 'retired', 'reactivated', 'price_conflicts'];

    public function upload(UploadedFile $primary, ?UploadedFile $csv, string $mode, string $source, int $chunk, User $user): ImportRun
    {
        $key = hash('sha256', json_encode([$user->id, $mode, $source, $chunk,
            hash_file('sha256', $primary->getRealPath()), $csv ? hash_file('sha256', $csv->getRealPath()) : null], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($key, $primary, $csv, $mode, $source, $chunk): ImportRun {
            DB::table('catalog_import_previews')->insertOrIgnore(['upload_key' => $key, 'created_at' => now(), 'updated_at' => now()]);
            $preview = CatalogImportPreview::where('upload_key', $key)->lockForUpdate()->firstOrFail();
            $run = $preview->import_run_id ? ImportRun::findOrFail($preview->import_run_id) : null;
            if ($run && ! $run->isTerminal()) {
                $this->request($run);

                return $run;
            }
            if ($run) {
                $preview->update(['upload_key' => null]);
                $preview = CatalogImportPreview::create(['upload_key' => $key]);
            }
            $run = app(ImportStatusService::class)->createFromUpload($primary, $source, $chunk);
            $run->forceFill(['import_mode' => $mode])->save();
            if ($mode === 'csv') {
                $path = $run->stored_path;
            } else {
                $path = $csv?->storeAs('imports/catalog/configurations', Str::uuid().'.csv', 'local');
            }
            if (! is_string($path)) {
                throw new \RuntimeException('Не удалось сохранить CSV.');
            }
            $run->forceFill(['configuration_path' => $path,
                'configuration_hash' => hash_file('sha256', Storage::disk('local')->path($path))])->save();
            $preview->update(['import_run_id' => $run->id]);
            $this->request($run);

            return $run;
        });
    }

    public function request(ImportRun $run, bool $refresh = false): CatalogImportPreview
    {
        return DB::transaction(function () use ($run, $refresh): CatalogImportPreview {
            if (! CatalogImportPreview::where('import_run_id', $run->id)->exists()) {
                DB::table('catalog_import_previews')->insertOrIgnore(['import_run_id' => $run->id, 'created_at' => now(), 'updated_at' => now()]);
            }
            $p = CatalogImportPreview::where('import_run_id', $run->id)->lockForUpdate()->firstOrFail();
            $run->refresh();
            $this->unstarted($run);
            // A lost worker can be recovered after its bounded lease. Ordinary refreshes reuse the result.
            $busy = in_array($p->state, ['queued', 'confirm_queued'], true)
                || (in_array($p->state, ['running', 'confirming'], true) && $p->lease_until?->isFuture());
            if ($busy || ($p->state === 'ready' && ! $refresh)) {
                return $p;
            }
            $p->update(['state' => 'queued', 'revision' => $p->revision + 1, 'progress' => 0,
                'stage' => 'Ожидание очереди', 'error' => null, 'lease' => null, 'lease_until' => null,
                'confirmed_by' => null]);
            CatalogImportPreviewJob::dispatch($p->id, $p->revision)->onConnection('database')->onQueue('imports')->beforeCommit();

            return $p;
        });
    }

    public function summary(ImportRun $run): ?array
    {
        $p = CatalogImportPreview::where('import_run_id', $run->id)->first();
        if (! $p) {
            return null;
        }

        return ($p->summary ?? []) + ['run_id' => $run->id, 'preview_id' => $p->id,
            'preview_state' => $p->state, 'preview_progress' => $p->progress, 'preview_stage' => $p->stage,
            'preview_error' => $p->error, 'revision' => $p->revision,
            'decisions_dirty' => $p->prepared_decisions_hash !== $this->decisionsHash($p->decisions ?? [])];
    }

    public function rows(int $runId, string $kind, int $page = 1): array
    {
        abort_unless(in_array($kind, self::KINDS, true), 422);

        return DB::table('catalog_import_preview_rows')->where('preview_id', function ($q) use ($runId): void {
            $q->select('id')->from('catalog_import_previews')->where('import_run_id', $runId);
        })->where('kind', $kind)->orderBy('position')->offset((max(1, $page) - 1) * 25)->limit(25)
            ->pluck('payload')->map(fn ($v) => json_decode($v, true, flags: JSON_THROW_ON_ERROR))->all();
    }

    public function saveDecisions(ImportRun $run, array $choices): void
    {
        DB::transaction(function () use ($run, $choices): void {
            $p = CatalogImportPreview::where('import_run_id', $run->id)->lockForUpdate()->firstOrFail();
            $this->unstarted($run->fresh());
            $this->require($p->state === 'ready', 'Дождитесь завершения подготовки.');
            $decisions = $p->decisions ?? [];
            $known = DB::table('catalog_import_preview_rows')->where('preview_id', $p->id)->where('kind', 'new_vehicle_identities')
                ->pluck('payload')->map(fn ($v) => json_decode($v, true, flags: JSON_THROW_ON_ERROR)['key'])->all();
            foreach ($choices as $key => $choice) {
                $this->require(in_array($key, $known, true) && in_array($choice, ['approve', 'skip'], true), 'Неизвестное решение по автомобилю.');
                $decisions[$key] = $choice;
            }
            ksort($decisions);
            $p->update(['decisions' => $decisions]);
        });
    }

    /** Consent is restricted to the server-published, planner-approved identity set. */
    public function approvePendingVehicles(ImportRun $run, User $user, int $previewId, int $revision, string $token, array $choices = []): CatalogImportPreview
    {
        abort_unless($user->canPerformAdminAction(AdminPermission::ManageCatalogImports), 403);

        return DB::transaction(function () use ($run, $previewId, $revision, $token, $choices): CatalogImportPreview {
            $p = CatalogImportPreview::where('import_run_id', $run->id)->lockForUpdate()->firstOrFail();
            $currentRun = $run->fresh();
            $this->unstarted($currentRun);
            $this->require($currentRun->started_at === null, 'Импорт уже был запущен. Массовое подтверждение недоступно.');
            $this->require($p->id === $previewId && hash_equals((string) ($p->summary['confirmation'] ?? ''), $token), 'Предпросмотр устарел. Обновите страницу.');
            $this->verifyFiles($run->fresh());
            $this->require(hash_equals((string) ($p->summary['type_bindings_fingerprint'] ?? ''), app(CatalogImportTypeSchema::class)->bindingsFingerprint()), 'Соответствия типов изменились. Пересчитайте план.');
            // A duplicate delivery of this consent reuses the already queued revision.
            if (in_array($p->state, ['queued', 'running'], true) && $p->revision === $revision + 1) {
                return $p;
            }
            $this->require($p->state === 'ready' && $p->revision === $revision, 'Предпросмотр не готов или устарел. Дождитесь пересчёта.');
            $known = [];
            foreach (DB::table('catalog_import_preview_rows')->where('preview_id', $p->id)
                ->where('kind', 'new_vehicle_identities')->orderBy('position')->cursor() as $row) {
                $identity = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
                $this->require(in_array($identity['decision'] ?? 'pending', ['pending', 'approve', 'skip'], true), 'Некорректный набор автомобилей. Пересчитайте план.');
                $known[$identity['key']] = true;
            }
            $decisions = $p->decisions ?? [];
            $this->require(array_diff_key($decisions, $known) === [] && array_diff_key($choices, $known) === [], 'Устаревшие или посторонние решения по автомобилям. Пересчитайте план.');
            foreach ($choices as $key => $choice) {
                $this->require(in_array($choice, ['approve', 'skip'], true), 'Неизвестное решение по автомобилю.');
                // Concurrently saved manual skips always win over bulk consent.
                if (($decisions[$key] ?? null) !== 'skip') {
                    $decisions[$key] = $choice;
                }
            }
            foreach ($known as $key => $_) {
                $decisions[$key] ??= 'approve';
            }
            $this->require(count(array_diff($decisions, ['approve', 'skip'])) === 0, 'Неизвестное решение по автомобилю.');
            ksort($decisions);
            if ($p->prepared_decisions_hash === $this->decisionsHash($decisions)) {
                return $p;
            }
            $p->update(['decisions' => $decisions]);

            return $this->request($run, true);
        });
    }

    /** Cheap checks for metadata actions; execution performs the full catalogue revalidation in the worker. */
    public function reviewed(ImportRun $run, string $token): CatalogImportPreview
    {
        $p = CatalogImportPreview::where('import_run_id', $run->id)->firstOrFail();
        $this->unstarted($run);
        $this->require($p->state === 'ready' && hash_equals((string) ($p->summary['confirmation'] ?? ''), $token), 'Предпросмотр не готов или устарел.');
        $this->require($p->prepared_decisions_hash === $this->decisionsHash($p->decisions ?? []), 'Пересчитайте план с выбранными решениями.');
        $this->verifyFiles($run);
        $this->require(hash_equals((string) ($p->summary['type_bindings_fingerprint'] ?? ''), app(CatalogImportTypeSchema::class)->bindingsFingerprint()), 'Соответствия типов изменились. Пересчитайте план.');

        return $p;
    }

    public function confirm(ImportRun $run, User $user, string $token): void
    {
        abort_unless($user->canPerformAdminAction(AdminPermission::ManageCatalogImports), 403);
        DB::transaction(function () use ($run, $user, $token): void {
            $p = CatalogImportPreview::where('import_run_id', $run->id)->lockForUpdate()->firstOrFail();
            if (in_array($p->state, ['confirm_queued', 'confirming', 'confirmed'], true)) {
                return;
            }
            $p = $this->reviewed($run->fresh(), $token);
            $this->require(($p->summary['pending_vehicles'] ?? 0) === 0, 'Для каждого нового автомобиля требуется отдельное решение.');
            $p->update(['state' => 'confirm_queued', 'stage' => 'Проверка актуальности перед запуском', 'confirmed_by' => $user->id]);
            CatalogImportPreviewJob::dispatch($p->id, $p->revision, true)->onConnection('database')->onQueue('imports')->beforeCommit();
        });
    }

    public function verifyFiles(ImportRun $run): void
    {
        foreach ([[$run->stored_path, $run->file_hash], [$run->configuration_path, $run->configuration_hash]] as [$path, $hash]) {
            $absolute = is_string($path) ? Storage::disk('local')->path($path) : '';
            $this->require(is_file($absolute) && is_string($hash) && hash_equals($hash, (string) hash_file('sha256', $absolute)), 'Загруженный файл изменился или недоступен.');
        }
    }

    public function report(CatalogImportPreview $p): array
    {
        $absolute = Storage::disk('local')->path($p->report_path ?? '');
        $this->require(is_file($absolute) && hash_equals((string) $p->report_hash, (string) hash_file('sha256', $absolute)), 'Подробный отчёт недоступен или изменился.');

        return json_decode(file_get_contents($absolute), true, flags: JSON_THROW_ON_ERROR);
    }

    public function work(int $id, int $revision, bool $confirmation): void
    {
        $lease = (string) Str::uuid();
        $claimed = DB::transaction(function () use ($id, $revision, $confirmation, $lease): bool {
            $p = CatalogImportPreview::whereKey($id)->lockForUpdate()->firstOrFail();
            $queued = $confirmation ? 'confirm_queued' : 'queued';
            $running = $confirmation ? 'confirming' : 'running';
            if ($p->revision !== $revision || ! ($p->state === $queued || ($p->state === $running && ! $p->lease_until?->isFuture()))) {
                return false;
            }
            $p->update(['state' => $running, 'lease' => $lease, 'lease_until' => now()->addSeconds(630),
                'progress' => 5, 'stage' => 'Проверка файлов', 'attempts' => $p->attempts + 1, 'error' => null]);

            return true;
        });
        if (! $claimed) {
            return;
        }
        $started = hrtime(true);
        try {
            $p = CatalogImportPreview::findOrFail($id);
            $run = ImportRun::findOrFail($p->import_run_id);
            $this->unstarted($run);
            $this->verifyFiles($run);
            app(CatalogImportTypeSchema::class)->refresh();
            if ($confirmation) {
                $review = $this->report($p);
                $user = User::findOrFail($p->confirmed_by);
                $publish = function (ImportRun $confirmed) use ($id, $revision, $lease): void {
                    $this->unstarted($confirmed);
                    $locked = $this->owned($id, $revision, $lease);
                    $confirmed = app(ImportStatusService::class)->start($confirmed);
                    $this->require($confirmed->status?->isRowsRunning() === true, 'Импорт не удалось запустить.');
                    $job = match ($confirmed->import_mode) {
                        'safe_partial' => new CatalogSafePartialJob($confirmed->id),
                        'csv' => new CatalogImportCsvStartJob($confirmed->id),
                        default => new CatalogImportStartJob($confirmed->id),
                    };
                    Bus::dispatch($job->onConnection('database')->onQueue('imports')->beforeCommit());
                    $locked->update(['state' => 'confirmed', 'progress' => 100, 'stage' => 'Подтверждено, запуск поставлен в очередь', 'lease' => null, 'lease_until' => null]);
                };
                if ($run->import_mode === 'safe_partial') {
                    // Preserve the existing specialized safe_partial reservation protocol.
                    DB::transaction(function () use ($run, $user, $review, $p, $publish): void {
                        $run = ImportRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
                        $this->unstarted($run);
                        $confirmed = app(CatalogConfigurationInstallation::class)->confirmImport($run, $user, $review['confirmation'], $p->decisions ?? []);
                        $publish($confirmed);
                    });
                } else {
                    app(CatalogConfigurationInstallation::class)->confirmImport($run, $user, $review['confirmation'], $p->decisions ?? [], $publish);
                }
            } else {
                $progress = fn ($percent, $stage) => CatalogImportPreview::whereKey($id)->where('lease', $lease)->update(['progress' => $percent, 'stage' => $stage]);
                $review = app(CatalogConfigurationInstallation::class)->previewImport($run, $p->decisions ?? [], $progress);
                $currentKeys = array_fill_keys(array_column($review['new_vehicle_identities'] ?? [], 'key'), true);
                $decisions = array_intersect_key($p->decisions ?? [], $currentKeys);
                if ($decisions !== ($p->decisions ?? [])) {
                    // A formerly new identity may now exist. Its consent must never transfer to another identity.
                    $p->decisions = $decisions;
                    CatalogImportPreview::whereKey($id)->where('lease', $lease)->update(['decisions' => json_encode($decisions, JSON_THROW_ON_ERROR)]);
                    $review = app(CatalogConfigurationInstallation::class)->previewImport($run, $decisions, $progress);
                }
                $this->verifyFiles($run->fresh());
                $progress(90, 'Сохранение подробного отчёта');
                $this->publish($p, $review, $revision, $lease);
            }
            Log::info('catalog_import_preview.completed', ['preview_id' => $id, 'revision' => $revision,
                'confirmation' => $confirmation, 'seconds' => round((hrtime(true) - $started) / 1e9, 3), 'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1)]);
        } catch (Throwable $e) {
            CatalogImportPreview::whereKey($id)->where('revision', $revision)->where('lease', $lease)->update([
                'state' => $e instanceof ValidationException ? 'failed' : ($confirmation ? 'confirm_queued' : 'queued'),
                'error' => mb_substr($e->getMessage(), 0, 4000), 'stage' => 'Ошибка подготовки', 'lease' => null, 'lease_until' => null]);
            throw $e;
        }
    }

    private function publish(CatalogImportPreview $p, array $review, int $revision, string $lease): void
    {
        $labels = [];
        foreach ($review['errors'] ?? [] as $error) {
            foreach ([...($error['source_labels'] ?? []), ...array_filter([($error['field'] ?? '') === 'Название' ? ($error['source_value'] ?? null) : null])] as $label) {
                $labels[CatalogImportTypeSchema::bindingKey($label)] = ['key' => CatalogImportTypeSchema::bindingKey($label), 'label' => $label];
            }
        }
        $review['bindings'] = array_values($labels);
        $summary = array_intersect_key($review, array_flip(['confirmation', 'matrix_confirmation', 'csv_sha256', 'run_id', 'mode',
            'configuration_valid', 'variant_valid', 'variant_counts', 'assortment_hash', 'assortment_counts', 'structural_counts',
            'execution_allowed', 'schema_ready', 'excel_complete', 'counts', 'skip_reasons', 'valid']));
        $summary['pending_vehicles'] = count(array_filter($review['new_vehicle_identities'] ?? [], fn ($v) => ($v['decision'] ?? 'pending') === 'pending'));
        $summary['approved_vehicles'] = count(array_filter($review['new_vehicle_identities'] ?? [], fn ($v) => ($v['decision'] ?? 'pending') === 'approve'));
        $summary['skipped_vehicles'] = count(array_filter($review['new_vehicle_identities'] ?? [], fn ($v) => ($v['decision'] ?? 'pending') === 'skip'));
        $summary['problem_records'] = count($review['errors'] ?? []);
        $summary['type_bindings_fingerprint'] = app(CatalogImportTypeSchema::class)->bindingsFingerprint();
        $summary['detail_counts'] = [];
        foreach (self::KINDS as $kind) {
            $summary['detail_counts'][$kind] = count($review[$kind] ?? []);
        }
        $path = 'imports/catalog/previews/'.$p->id.'/'.$revision.'-'.$lease.'.json';
        $bytes = json_encode($review, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (! Storage::disk('local')->put($path, $bytes)) {
            throw new \RuntimeException('Не удалось сохранить отчёт.');
        }
        $errorsPath = $path.'.errors.csv';
        $this->writeErrors($errorsPath, $review);
        DB::transaction(function () use ($p, $review, $summary, $path, $bytes, $errorsPath, $revision, $lease): void {
            $locked = $this->owned($p->id, $revision, $lease);
            $this->unstarted(ImportRun::findOrFail($p->import_run_id));
            DB::table('catalog_import_preview_rows')->where('preview_id', $p->id)->delete();
            foreach (self::KINDS as $kind) {
                foreach (array_chunk(array_values($review[$kind] ?? []), 200, true) as $chunk) {
                    $rows = [];
                    foreach ($chunk as $position => $payload) {
                        $rows[] = ['preview_id' => $p->id, 'kind' => $kind, 'position' => $position, 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
                    }
                    DB::table('catalog_import_preview_rows')->insert($rows);
                }
            }
            $locked->update(['state' => 'ready', 'progress' => 100, 'stage' => 'Предпросмотр готов', 'summary' => $summary,
                'prepared_decisions_hash' => $this->decisionsHash($p->decisions ?? []),
                'report_path' => $path, 'report_hash' => hash('sha256', $bytes),
                'errors_path' => $errorsPath, 'errors_hash' => hash_file('sha256', Storage::disk('local')->path($errorsPath)), 'lease' => null, 'lease_until' => null, 'error' => null]);
        });
    }

    private function writeErrors(string $path, array $review): void
    {
        $file = fopen(Storage::disk('local')->path($path), 'wb');
        if (! is_resource($file)) {
            throw new \RuntimeException('Не удалось сохранить CSV-отчёт.');
        }
        try {
            if (fwrite($file, "\xEF\xBB\xBF") !== 3
                || fputcsv($file, ['Строка', 'Колонки', 'Поле', 'Тип', 'Автомобиль', 'Код', 'Причина', 'Действие', 'Контекст'], escape: '') === false) {
                throw new \RuntimeException('Не удалось записать заголовок CSV-отчёта.');
            }
            foreach (['errors', 'preserved_details'] as $kind) {
                foreach ($review[$kind] ?? [] as $error) {
                    $values = [$error['row'] ?? implode(', ', $error['rows'] ?? []), implode(', ', $error['columns'] ?? []),
                        $error['field'] ?? 'product', $error['part_type_full_slug'] ?? '',
                        json_encode($error['vehicle'] ?? $error['vehicles'] ?? [], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                        $error['code'] ?? 'preserved_product', $error['reason'] ?? $error['message'] ?? '',
                        $error['action'] ?? 'Пропустить операцию, сохранить исторические данные.',
                        json_encode($error, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
                    if (fputcsv($file, array_map(fn ($v) => preg_match('/^[=+@\-]/u', (string) $v) ? "'".$v : $v, $values), escape: '') === false) {
                        throw new \RuntimeException('Не удалось записать строку CSV-отчёта.');
                    }
                }
            }
        } finally {
            fclose($file);
        }
    }

    private function owned(int $id, int $revision, string $lease): CatalogImportPreview
    {
        $p = CatalogImportPreview::whereKey($id)->lockForUpdate()->firstOrFail();
        $this->require($p->revision === $revision && $p->lease === $lease, 'Задание больше не владеет подготовкой.');

        return $p;
    }

    private function decisionsHash(array $decisions): string
    {
        ksort($decisions);

        return hash('sha256', json_encode($decisions, JSON_THROW_ON_ERROR));
    }

    private function unstarted(ImportRun $run): void
    {
        $this->require($run->status === ImportRunStatus::Ready && $run->initialized_at === null, 'Подготовка разрешена только для ещё не запущенного импорта.');
    }

    private function require(bool $valid, string $message): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['configurationReview' => $message]);
        }
    }
}
