<?php

namespace App\Services\Import;

use App\Enums\ImportRunStatus;
use App\Jobs\DownloadProductImageJob;
use App\Jobs\DownloadVehicleGenerationImageJob;
use App\Jobs\Middleware\VerifyImageRetryWorker;
use App\Models\ImportRun;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\VehicleGeneration;
use App\Services\Catalog\CatalogImportProtections;
use App\Services\Catalog\CatalogPriceGuard;
use App\Services\Media\ProductGalleryService;
use App\Services\Media\VehicleImageQuality;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Explicit retries of proven failed receipts. Original run counters/history remain immutable. */
final class ImportImageRetry
{
    public const MAX_ROUNDS = 3;

    public function inspect(ImportRun $run, string $kindFilter = 'all'): array
    {
        $this->require(in_array($kindFilter, ['all', 'product', 'vehicle'], true), 'Неизвестный фильтр изображений.');
        $run->refresh();
        $this->require($run->type === 'catalog' && $run->import_mode === 'full' && $run->status === ImportRunStatus::Done
            && $run->total_rows > 0 && $run->processed_rows === $run->total_rows && $run->current_row === $run->total_rows,
            'Нужен завершённый FULL с полностью обработанными строками.');
        $this->queueConfig();
        $logs = $run->logs()->orderBy('id')->get(['id', 'context']);
        $tasks = $receipts = $children = $conflicts = $journal = [];
        foreach ($logs as $log) {
            $c = $log->context ?? [];
            if (isset($c['image_task'])) {
                $task = $c['image_task'];
                $key = $task['key'] ?? '';
                if (isset($tasks[$key]) || ! in_array($task['kind'] ?? '', ['product', 'vehicle'], true)) {
                    $conflicts[] = 'ambiguous_task:'.$log->id;
                }
                $expectedKey = ($task['kind'] ?? '').':'.($task['entity_id'] ?? '').':'.hash('sha256', $task['url'] ?? '').':'.($task['retry_of_log_id'] ?? 'initial');
                if ($key !== $expectedKey) {
                    $conflicts[] = 'invalid_task_key:'.$log->id;
                }
                $tasks[$key] = $task;
                $journal[] = [$log->id, $c];
            } elseif (isset($c['image_task_result_key'])) {
                $key = $c['image_task_result_key'];
                if (isset($receipts[$key])) {
                    $conflicts[] = 'duplicate_receipt:'.$log->id;
                }
                $receipts[$key] = ['id' => $log->id, 'context' => $c];
                $journal[] = [$log->id, $c];
            }
        }
        $receiptsById = array_column($receipts, null, 'id');
        foreach ($tasks as $key => $task) {
            if (($parent = $task['retry_of_log_id'] ?? null) !== null) {
                $children[$parent][] = $key;
                $parentReceipt = $receiptsById[$parent] ?? null;
                if ($parentReceipt === null || ($parentReceipt['context']['result'] ?? null) !== 'failed') {
                    $conflicts[] = 'invalid_retry_parent:'.$key;
                }
            }
            if (($task['state'] ?? null) === 'finished' && ! isset($receipts[$key])) {
                $conflicts[] = 'finished_task_without_receipt:'.$key;
            }
            if (isset($receipts[$key]) && ! in_array($receipts[$key]['context']['result'] ?? null, ['saved', 'failed'], true)) {
                $conflicts[] = 'invalid_receipt_result:'.$key;
            }
            if (isset($receipts[$key]) && (($task['state'] ?? null) !== 'finished'
                || ($task['result'] ?? null) !== ($receipts[$key]['context']['result'] ?? null))) {
                $conflicts[] = 'task_receipt_mismatch:'.$key;
            }
        }
        foreach ($receipts as $key => $receipt) {
            if (! isset($tasks[$key])) {
                $conflicts[] = 'receipt_without_task:'.$receipt['id'];
            }
        }
        $items = $counts = $reasons = $selected = $targets = $details = $attempts = $vehicleTargets = [];
        foreach ($tasks as $key => $root) {
            if (($root['retry_of_log_id'] ?? null) !== null || ($receipts[$key]['context']['result'] ?? null) !== 'failed') {
                continue;
            }
            $kind = $root['kind'];
            $attemptBucket = 'attempts_'.($root['attempts'] ?? 0);
            $attempts[$kind][$attemptBucket] = ($attempts[$kind][$attemptBucket] ?? 0) + 1;
            $counts[$kind] = ($counts[$kind] ?? 0) + 1;
            $task = $root;
            $receipt = $receipts[$key];
            $rounds = 0;
            $state = 'eligible';
            $seen = [];
            while ($next = $children[$receipt['id']] ?? []) {
                if (count($next) !== 1 || isset($seen[$next[0]])) {
                    $state = 'ambiguous_retry_chain';
                    $conflicts[] = $state.':'.$key;
                    break;
                }
                $seen[$next[0]] = true;
                $task = $tasks[$next[0]];
                if ($task['kind'] !== $root['kind'] || $task['entity_id'] !== $root['entity_id']) {
                    $conflicts[] = 'foreign_retry_chain:'.$key;
                    $state = 'ambiguous_retry_chain';
                    break;
                }
                $rounds++;
                if (! isset($receipts[$next[0]])) {
                    $state = 'retry_in_progress';
                    break;
                }
                $receipt = $receipts[$next[0]];
                if ($receipt['context']['result'] === 'saved') {
                    $state = 'already_retried_successfully';
                    break;
                }
            }
            if ($rounds >= self::MAX_ROUNDS && $state === 'eligible') {
                $state = 'retry_limit_reached';
            }
            $identity = $kind.':'.$root['entity_id'];
            $target = $targets[$identity] ??= $this->target($kind, $root['entity_id']);
            if ($state === 'eligible' && ($target === null || $target['source'] !== $run->type || (string) $target['owner'] !== (string) $run->id)) {
                $state = 'target_missing_or_changed_owner';
            }
            if ($state === 'eligible' && ($kind === 'product' ? app(CatalogImportProtections::class)->protects($root['entity_id'])
                : app(CatalogImportProtections::class)->protectsVehicle('generation', $root['entity_id']))) {
                $state = 'protected_target';
            }
            if ($state === 'eligible' && $kind === 'vehicle' && $target['has_image']) {
                $state = 'existing_vehicle_image_preserved';
            }
            $urls = [];
            $sourceEvidence = 'original_url_only';
            if ($state === 'eligible') {
                $c = $receipt['context'];
                $candidates = [$task['url']];
                if ($kind === 'product' && ! empty($c['failed_sources'])) {
                    $candidates = array_column($c['failed_sources'], 'url');
                    $sourceEvidence = 'terminal_failed_sources';
                } elseif ($kind === 'product' && ! empty($task['retry_source_urls'])) {
                    $candidates = $task['retry_source_urls'];
                    $sourceEvidence = 'recorded_retry_manifest';
                } elseif ($kind === 'product' && ! empty($task['last_error']['failed_sources'])) {
                    // Queue expiry replaces the final receipt with MaxAttemptsExceeded;
                    // the previous execution still proves which series members failed.
                    $candidates = array_column($task['last_error']['failed_sources'], 'url');
                    $sourceEvidence = 'recorded_attempt_failed_sources';
                }
                foreach (array_values(array_unique($candidates)) as $url) {
                    if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL) || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
                        $state = 'unproven_source_url';
                        $urls = [];
                        break;
                    }
                    if (isset($selected[$identity.':'.$url]) || ($kind === 'product' && in_array($url, $target['saved_urls'], true))) {
                        continue;
                    }
                    $urls[] = $url;
                }
                if ($urls === [] && $state === 'eligible') {
                    $state = 'already_saved_or_duplicate';
                }
            }
            if ($state === 'eligible' && $kindFilter !== 'all' && $kind !== $kindFilter) {
                $state = 'excluded_by_kind';
            }
            if ($state === 'eligible' && $kind === 'vehicle' && isset($vehicleTargets[$identity])) {
                $state = 'duplicate_vehicle_target';
            }
            if ($state === 'eligible' && $kind === 'vehicle') {
                $vehicleTargets[$identity] = true;
            }
            foreach (array_filter([$receipt['context']['error'] ?? null, ...array_column($receipt['context']['failed_sources'] ?? [], 'error')]) as $message) {
                $details[$kind][$message] = ($details[$kind][$message] ?? 0) + 1;
            }
            $reason = $this->reason($receipt['context']);
            $reasons[$kind][$reason] = ($reasons[$kind][$reason] ?? 0) + 1;
            $item = ['root_key' => $key, 'kind' => $kind, 'entity_id' => $root['entity_id'], 'receipt_id' => $receipt['id'],
                'receipt_hash' => $this->hash($receipt['context']), 'source_evidence' => $sourceEvidence, 'rounds' => $rounds, 'state' => $state, 'reason' => $reason, 'urls' => $urls,
                'alternative_urls' => $task['alternative_urls'] ?? [], 'target' => $state === 'eligible' ? $target : null];
            if ($state === 'eligible') {
                foreach ($urls as $url) {
                    $selected[$identity.':'.$url] = true;
                }
            }
            $items[] = $item;
        }
        $queue = DB::table(config('queue.connections.database.table', 'jobs'))->whereIn('queue', ['imports', 'imports-images'])->orderBy('id')->get()->all();
        if ($queue !== []) {
            $conflicts[] = 'import_or_image_queue_not_empty';
        }
        if (ImportRun::whereKeyNot($run->id)->whereIn('status', [ImportRunStatus::Running, ImportRunStatus::RunningRows, ImportRunStatus::Paused, ImportRunStatus::ProcessingImages])->exists()) {
            $conflicts[] = 'conflicting_import';
        }
        $plan = ['version' => 1, 'database' => [DB::getDriverName(), DB::connection()->getConfig('host'), DB::connection()->getDatabaseName()],
            'kind_filter' => $kindFilter, 'failure_details' => $details, 'failure_attempts' => $attempts,
            'run_id' => $run->id, 'run_hash' => $this->hash($run->getRawOriginal()), 'journal_hash' => $this->hash($journal),
            'counts' => $counts, 'reasons' => $reasons, 'states' => array_count_values(array_column($items, 'state')), 'items' => $items,
            'conflicts' => array_values(array_unique($conflicts)), 'protection_hash' => CatalogSafePartialState::protections(),
            'policy' => app(VehicleImageQuality::class)->policy(), 'applied' => false];
        $plan['confirmation'] = CatalogImportAssortmentPolicy::seal($run->id, $plan);

        return $plan;
    }

    public function apply(ImportRun $run, string $confirmation, int $limit = 50, string $kindFilter = 'all'): array
    {
        $this->queueConfig();
        $this->require($limit >= 1 && $limit <= 500, 'Размер партии должен быть от 1 до 500.');

        return DB::transaction(function () use ($run, $confirmation, $limit, $kindFilter): array {
            app(CatalogPriceGuard::class)->assertWritable();
            $run = ImportRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($prior = $run->logs()->where('context->image_retry_batch->confirmation', $confirmation)->first()) {
                return $prior->context['image_retry_batch'] + ['already_applied' => true];
            }
            $plan = $this->inspect($run, $kindFilter);
            $this->require(hash_equals($plan['confirmation'], $confirmation) && $plan['conflicts'] === [], 'Dry-run устарел или содержит конфликты.');
            $jobs = [];
            $appendUrls = [];
            foreach ($plan['items'] as $i) {
                if ($i['state'] === 'eligible' && $i['kind'] === 'product') {
                    $appendUrls[$i['entity_id']] = [...($appendUrls[$i['entity_id']] ?? []), ...$i['urls']];
                }
            }
            foreach (array_slice(array_values(array_filter($plan['items'], fn ($i) => $i['state'] === 'eligible')), 0, max(1, min(500, $limit))) as $item) {
                $kind = $item['kind'];
                $job = $kind === 'product' ? new DownloadProductImageJob($item['entity_id'], $item['urls'][0], $run->id, true)
                    : new DownloadVehicleGenerationImageJob($item['entity_id'], $item['urls'][0], $run->id, $item['alternative_urls'], $item['receipt_id']);
                $job->through(new VerifyImageRetryWorker);
                $job->retryOfLogId = $item['receipt_id'];
                if ($kind === 'product') {
                    $job->retrySourceUrls = $item['urls'];
                }
                $job->retryGuard = $item['target'] + ['run_id' => $run->id, 'kind' => $kind, 'entity_id' => $item['entity_id'],
                    'receipt_id' => $item['receipt_id'], 'receipt_hash' => $item['receipt_hash'], 'urls' => $item['urls'], 'alternative_urls' => $item['alternative_urls'],
                    'policy' => $plan['policy'], 'append_urls' => $appendUrls[$item['entity_id']] ?? []];
                $job->retryGuard['seal'] = CatalogImportAssortmentPolicy::seal($run->id, $job->retryGuard);
                $spec = app(ImportImageTasks::class)->spec($job, $kind);
                $this->require(app(ImportImageTasks::class)->task($run, $spec['key']) === null, 'Повтор уже зарегистрирован.');
                app(ImportImageTasks::class)->journal($run, $spec);
                // Same database transaction as the durable journal, regardless of after_commit settings.
                Queue::connection('database')->push($job->onQueue('imports-images')->beforeCommit(), '', 'imports-images');
                $jobs[] = $spec['key'];
            }
            $result = ['confirmation' => $confirmation, 'queued' => count($jobs), 'keys' => $jobs, 'applied' => true];
            $run->logs()->create(['level' => 'info', 'message' => 'Подтверждён повтор неудачных изображений', 'context' => ['image_retry_batch' => $result]]);

            return $result;
        });
    }

    public function assertTarget(object $job, string $kind): void
    {
        $g = $job->retryGuard;
        $this->require(hash_equals(CatalogImportAssortmentPolicy::seal($job->importRunId, $g), $g['seal'] ?? '')
            && $g['kind'] === $kind && $g['run_id'] === $job->importRunId && $g['receipt_id'] === $job->retryOfLogId
            && $g['entity_id'] === ($kind === 'product' ? $job->productId : $job->vehicleGenerationId)
            && $job->url === $g['urls'][0] && ($kind !== 'product' || $job->retrySourceUrls === $g['urls'])
            && ($kind !== 'vehicle' || $job->alternativeUrls === $g['alternative_urls'])
            && $g['policy'] === app(VehicleImageQuality::class)->policy(), 'Подтверждение повтора изображения изменено.');
        $run = ImportRun::find($job->importRunId);
        $receipt = $run?->logs()->whereKey($job->retryOfLogId)->first();
        $this->require($run?->status === ImportRunStatus::Done && $run->import_mode === 'full'
            && $receipt !== null && ($receipt->context['result'] ?? null) === 'failed'
            && $this->hash($receipt->context) === $g['receipt_hash'], 'Исходный отказ или состояние импорта изменились после подтверждения.');
        $target = $this->target($kind, $g['entity_id']);
        $this->require($target !== null && $target['core'] === $g['core'] && $target['source'] === $g['source'] && $target['owner'] === $g['owner'], 'Объект изменился после dry-run.');
        if ($kind === 'vehicle') {
            $this->require($target['vehicle_fingerprint'] === $g['vehicle_fingerprint'], 'Фотография автомобиля уже изменена; повтор отклонён.');
        } else {
            $appended = array_diff_key($target['gallery'], $g['gallery']);
            $confirmed = $g['gallery'] + $appended;
            $images = collect($confirmed)->map(function (array $entry, int $id) use ($appended): ProductImage {
                $attributes = $entry[0];
                if (isset($appended[$id])) {
                    // A new retry image starts as a non-main append; only the shared
                    // deterministic calculation may promote it afterwards.
                    $attributes['is_main'] = false;
                }

                return (new ProductImage)->newFromBuilder($attributes);
            });
            $flags = app(ProductGalleryService::class)->defaultVisibilityFlags($images);
            $unchanged = $normalized = true;
            foreach ($appended as $id => $image) {
                $attrs = $image[0];
                $this->require(($attrs['source_type'] ?? null) === 'import'
                    && in_array($attrs['source_url'], $g['append_urls'], true), 'В галерее появились посторонние изменения после dry-run.');
                $unchanged = $unchanged && ! $attrs['is_main'];
                $normalized = $normalized && (bool) $attrs['is_main'] === ($flags[$id]['is_main'] ?? false);
            }
            foreach ($g['gallery'] as $id => $image) {
                $current = $target['gallery'][$id] ?? null;
                $this->require($current !== null, 'Существующая галерея изменилась после dry-run.');
                $same = $this->hash($current) === $this->hash($image);
                $unchanged = $unchanged && $same;
                // Permit only the exact visibility/main delta calculated from the
                // sealed original state. Every other attribute and file hash stays bound.
                $expected = $flags[$id] ?? [];
                $changed = false;
                foreach ($expected as $field => $value) {
                    $changed = $changed || (bool) $image[0][$field] !== $value;
                    $normalized = $normalized && (bool) $current[0][$field] === $value;
                    unset($current[0][$field], $image[0][$field]);
                }
                if ($changed) {
                    unset($current[0]['updated_at'], $image[0]['updated_at']);
                    $normalized = $normalized && $this->hash($current) === $this->hash($image);
                } else {
                    $normalized = $normalized && $same;
                }
            }
            $this->require($unchanged || $normalized, 'Существующая галерея изменилась после dry-run.');
        }
    }

    private function target(string $kind, int $id): ?array
    {
        if ($kind === 'vehicle') {
            $entity = VehicleGeneration::with('model.make')->find($id);
            if (! $entity || ! $entity->model?->make) {
                return null;
            }

            return ['core' => $this->hash([$entity->getRawOriginal(), $entity->model->getRawOriginal(), $entity->model->make->getRawOriginal()]),
                'vehicle_fingerprint' => app(VehicleImageQuality::class)->fingerprint($entity), 'has_image' => filled($entity->image),
                'source' => $entity->import_source, 'owner' => $entity->last_import_run_id];
        }
        $entity = Product::with('variants.optionValues', 'fitments.generation.model.make', 'images')->find($id);
        if (! $entity) {
            return null;
        }
        $gallery = $saved = [];
        foreach ($entity->images->sortBy('id') as $image) {
            $path = null;
            if ($image->disk === 'public_default') {
                // Virtual default disk: resolve existing files only; never generate placeholders in a dry-run.
                if (str_starts_with($image->path ?? '', 'catalog/defaults/')) {
                    $path = Storage::disk('public')->path($image->path);
                } elseif (str_starts_with($image->path ?? '', 'img/products_default/') && ! str_contains($image->path, '..')) {
                    $path = public_path($image->path);
                }
            } elseif ($image->path) {
                $path = Storage::disk($image->disk ?: 'public')->path($image->path);
            }
            $exists = $path !== null && is_file($path);
            $gallery[$image->id] = [$image->getRawOriginal(), $exists ? hash_file('sha256', $path) : null];
            if ($exists && $image->source_url) {
                $saved[] = $image->source_url;
            }
        }
        $entity->setRelation('images', collect());

        return ['core' => $this->hash([CatalogSafePartialState::product($entity), CatalogImportAssortmentPolicy::binding($entity)]), 'gallery' => $gallery, 'saved_urls' => $saved,
            'source' => $entity->import_source, 'owner' => $entity->last_import_run_id];
    }

    private function reason(array $receipt): string
    {
        $messages = [];
        $collect = function (array $data) use (&$collect, &$messages): void {
            foreach ($data as $key => $value) {
                if (in_array($key, ['error', 'error_class', 'message', 'class'], true) && is_string($value)) {
                    $messages[] = $value;
                } elseif ($key === 'attempts_exhausted' && $value === true) {
                    $messages[] = 'attempts_exhausted';
                } elseif (is_array($value)) {
                    $collect($value);
                }
            }
        };
        $collect($receipt);
        $text = implode("\n", $messages);

        return match (true) {
            str_contains($text, 'inconclusive_light_checks') => 'inconclusive_light_checks',
            str_contains($text, 'MaxAttemptsExceededException'), str_contains($text, 'attempts_exhausted') => 'attempts_or_queue_deadline_exhausted',
            preg_match('/(?:^|\s)(?:HTTP\s*)?429\b/i', $text) === 1 => 'rate_limited',
            str_contains($text, 'cURL'), str_contains($text, 'timed out'), str_contains($text, 'Connection') => 'network_error',
            str_contains($text, 'подтверждённой фотографии'), str_contains($text, 'подходящая фотография') => 'no_verified_vehicle_image',
            default => 'other_failure',
        };
    }

    private function queueConfig(): void
    {
        $this->require(config('queue.default') === 'database' && config('queue.connections.database.driver') === 'database'
            && (config('queue.connections.database.connection') ?? config('database.default')) === config('database.default')
            && config('queue.connections.database.retry_after') > 420, 'Нужна database queue на соединении каталога с retry_after > 420.');
    }

    private function hash(mixed $value): string
    {
        return hash('sha256', json_encode($this->canonical($value), JSON_THROW_ON_ERROR));
    }

    private function canonical(mixed $v): mixed
    {
        if (! is_array($v)) {
            return $v;
        } if (! array_is_list($v)) {
            ksort($v);
        }

        return array_map(fn ($x) => $this->canonical($x), $v);
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    }
}
