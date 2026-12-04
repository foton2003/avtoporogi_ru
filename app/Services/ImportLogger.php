<?php

namespace App\Services;

use App\Enums\ImportLogLevel;
use App\Models\ImportLog;
use App\Models\ImportRun;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ImportLogger
{
    private ?array $pending = null;

    private int $pendingBytes = 0;

    public function __construct(private readonly ImportRunStats $stats) {}

    public function info(ImportRun $run, string $message, array $context = []): ImportLog
    {
        return $this->write($run, ImportLogLevel::Info, $message, $context);
    }

    /** Protocol/outbox records must be visible to subsequent reads in the same transaction. */
    public function durableInfo(ImportRun $run, string $message, array $context = []): ImportLog
    {
        if ($this->pending !== null) {
            $this->flush();
        }

        return ImportLog::create(['import_run_id' => $run->getKey(), 'level' => ImportLogLevel::Info,
            'message' => $message, 'context' => $context === [] ? null : $context]);
    }

    public function warning(ImportRun $run, string $message, array $context = []): ImportLog
    {
        return $this->write($run, ImportLogLevel::Warning, $message, $context);
    }

    public function error(ImportRun $run, string $message, array $context = []): ImportLog
    {
        return $this->write($run, ImportLogLevel::Error, $message, $context);
    }

    public function write(ImportRun $run, ImportLogLevel $level, string $message, array $context = []): ImportLog
    {
        $attributes = ['import_run_id' => $run->getKey(), 'level' => $level,
            'message' => $message, 'context' => $context === [] ? null : $context];
        if ($this->pending !== null) {
            $log = new ImportLog($attributes); // Provisional until batch() returns successfully.
            $bytes = strlen($message) + strlen($log->getAttributes()['context'] ?? '') + 128;
            if ($this->pending !== [] && $this->pendingBytes + $bytes > 262144) {
                $this->flush();
            }
            $this->pending[] = $log;
            $this->pendingBytes += $bytes;
            $this->count($run, $level);
            if (count($this->pending) >= 50 || $this->pendingBytes >= 262144) {
                $this->flush();
            }

            return $log;
        }

        return DB::transaction(function () use ($run, $level, $attributes): ImportLog {
            $log = ImportLog::create($attributes);
            $this->count($run, $level);

            return $log;
        });
    }

    /** Bounded, transaction-local buffering. An exception never acknowledges a saved log/counter. */
    public function batch(ImportRun $run, callable $work): mixed
    {
        if ($this->pending !== null) {
            return $work();
        }

        return $this->stats->batch($run, function () use ($work): mixed {
            $this->pending = [];
            $this->pendingBytes = 0;
            try {
                $result = $work();
                $this->flush();

                return $result;
            } finally {
                $this->pending = null;
                $this->pendingBytes = 0;
            }
        });
    }

    private function count(ImportRun $run, ImportLogLevel $level): void
    {
        if ($level === ImportLogLevel::Warning || $level === ImportLogLevel::Error) {
            $this->stats->increment($run, $level === ImportLogLevel::Warning ? 'warnings_count' : 'errors_count');
        }
    }

    private function flush(): void
    {
        if ($this->pending === []) {
            return;
        }
        $now = now();
        ImportLog::insert(array_map(fn ($log) => $log->getAttributes() + ['created_at' => $now, 'updated_at' => $now], $this->pending));
        $this->pending = [];
        $this->pendingBytes = 0;
    }

    /** @return Collection<int, ImportLog> */
    public function latest(ImportRun $run, int $limit = 50): Collection
    {
        return ImportLog::query()
            ->where('import_run_id', $run->getKey())
            ->latest('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();
    }

    /** @return Collection<int, ImportLog> */
    public function latestProblems(ImportRun $run, int $limit = 3): Collection
    {
        return ImportLog::query()
            ->where('import_run_id', $run->getKey())
            ->whereIn('level', [ImportLogLevel::Warning->value, ImportLogLevel::Error->value])
            ->latest('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();
    }
}
