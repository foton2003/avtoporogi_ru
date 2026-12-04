<?php

namespace App\Services\Import;

use App\Enums\ImportRunStatus;
use App\Jobs\CatalogImportStartJob;
use App\Models\ImportRun;
use App\Services\Catalog\CatalogPriceGuard;
use App\Services\ImportStatusService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Ownership of uninitialized row starts only. Never resumes an import or replays catalogue rows. */
final class CatalogImportStartState
{
    public const LEASE_SECONDS = 630;

    public function claim(CatalogImportStartJob $job): ?ImportRun
    {
        return DB::transaction(function () use ($job): ?ImportRun {
            app(CatalogPriceGuard::class)->assertWritable();
            $run = ImportRun::whereKey($job->importRunId)->lockForUpdate()->firstOrFail();
            if (! $this->uninitialized($run) || ($run->prepared_rows['startup']['until'] ?? 0) > now()->timestamp) {
                return null;
            }
            $other = ImportRun::where('type', $run->type)->whereKeyNot($run->id)
                ->whereIn('status', ['running', 'running_rows', 'paused', 'processing_images'])
                ->get()->contains(fn ($candidate) => $candidate->initialized_at !== null || ($candidate->prepared_rows['startup']['until'] ?? 0) > now()->timestamp);
            if ($other) {
                throw new RuntimeException('Другой импорт этого источника ещё не завершён.');
            }
            $run = app(ImportStatusService::class)->start($run);
            $run->forceFill(['prepared_rows' => array_replace($run->prepared_rows ?? [], ['startup' => [
                'token' => $job->ownershipToken(), 'attempt' => $job->job?->attempts() ?? 0,
                'until' => now()->timestamp + self::LEASE_SECONDS,
            ]]), 'heartbeat_at' => now()])->save();

            return $run;
        });
    }

    public function assertOwned(ImportRun $run, CatalogImportStartJob $job): void
    {
        $lease = $run->prepared_rows['startup'] ?? [];
        if (! $this->uninitialized($run) || ($lease['token'] ?? null) !== $job->ownershipToken()
            || ($lease['attempt'] ?? null) !== ($job->job?->attempts() ?? 0) || ($lease['until'] ?? 0) <= now()->timestamp) {
            throw new RuntimeException('Задание больше не владеет запуском импорта.');
        }
        if (ImportRun::where('type', $run->type)->whereKeyNot($run->id)->whereNotNull('initialized_at')
            ->whereIn('status', ['running', 'running_rows', 'paused', 'processing_images'])->exists()) {
            throw new RuntimeException('Другой импорт был запущен во время подготовки.');
        }
    }

    public function fail(CatalogImportStartJob $job, string $message): void
    {
        DB::transaction(function () use ($job, $message): void {
            $run = ImportRun::whereKey($job->importRunId)->lockForUpdate()->first();
            if ($run?->status === ImportRunStatus::Paused && $run->initialized_at === null
                && ($run->prepared_rows['startup']['token'] ?? null) === $job->ownershipToken()
                && ($run->prepared_rows['startup']['attempt'] ?? null) === ($job->job?->attempts() ?? 0)) {
                $prepared = $run->prepared_rows;
                $prepared['startup']['until'] = 0;
                $run->forceFill(['prepared_rows' => $prepared])->save();

                return;
            }
            if (! $run || ! $this->uninitialized($run) || ! in_array($run->import_mode, ['full', 'excel'], true)) {
                return;
            }
            $lease = $run->prepared_rows['startup'] ?? [];
            if ($lease !== []) {
                if (($lease['token'] ?? null) !== $job->ownershipToken()
                    || (($lease['attempt'] ?? null) !== ($job->job?->attempts() ?? 0) && ($lease['until'] ?? 0) > now()->timestamp)) {
                    return;
                }
            }
            app(ImportStatusService::class)->fail($run, mb_substr($message, 0, 4000));
        });
    }

    public function reconcile(ImportRun $run, bool $apply = false): string
    {
        $connection = config('queue.default');
        $cfg = config('queue.connections.'.$connection);
        if (($cfg['driver'] ?? '') !== 'database' || ($cfg['connection'] ?? config('database.default')) !== config('database.default')) {
            return 'unknown_queue';
        }

        return DB::transaction(function () use ($run, $apply, $cfg): string {
            $run = ImportRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if (! $this->uninitialized($run) || ! in_array($run->import_mode, ['full', 'excel'], true)) {
                return 'not_uninitialized';
            }
            $grace = max(self::LEASE_SECONDS, (int) ($cfg['retry_after'] ?? 660) + 60);
            $activity = max($run->heartbeat_at?->timestamp ?? 0, $run->started_at?->timestamp ?? 0) ?: ($run->created_at?->timestamp ?? now()->timestamp);
            if (($run->prepared_rows['startup']['until'] ?? 0) > now()->timestamp || $activity + $grace > now()->timestamp) {
                return 'live_or_recent';
            }
            $pending = false;
            DB::table($cfg['table'] ?? 'jobs')->where('queue', 'imports')->lockForUpdate()->chunkById(200, function ($jobs) use ($run, &$pending): void {
                foreach ($jobs as $job) {
                    $payload = json_decode($job->payload, true);
                    $command = $payload['data']['command'] ?? null;
                    // Never unserialize queue content. Unknown/encrypted payloads cannot prove absence.
                    if (! is_string($command) || ! preg_match('/s:11:"importRunId";i:(\d+);/', $command, $match)
                        || (int) $match[1] === $run->id) {
                        $pending = true;
                    }
                }
            });
            if ($pending) {
                return 'queued_or_unknown';
            }
            if ($apply) {
                app(ImportStatusService::class)->fail($run, 'Старт импорта прерван: срок владения истёк, строки не инициализированы, заданий в очереди нет. Требуется новый предпросмотр; автоматическое возобновление не выполняется.');
            }

            return $apply ? 'failed_stale_start' : 'stale_start';
        });
    }

    private function uninitialized(ImportRun $run): bool
    {
        return in_array($run->status, [ImportRunStatus::Ready, ImportRunStatus::Running, ImportRunStatus::RunningRows], true)
            && $run->initialized_at === null && $run->processed_rows === 0 && $run->current_row === 0 && $run->total_rows === 0;
    }
}
