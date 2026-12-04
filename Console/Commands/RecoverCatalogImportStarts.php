<?php

namespace App\Console\Commands;

use App\Models\ImportRun;
use App\Services\Import\CatalogImportStartState;
use Illuminate\Console\Command;

class RecoverCatalogImportStarts extends Command
{
    protected $signature = 'catalog-import:recover-starts {run? : Optional run ID for inspection; required for apply} {--apply : Explicitly mark proven abandoned uninitialized starts as failed}';

    protected $description = 'Read-only inspection by default; never retries jobs, resumes imports or changes catalogue data.';

    public function handle(CatalogImportStartState $starts): int
    {
        if ($this->option('apply') && ! $this->argument('run')) {
            $this->error('Для изменения статуса укажите конкретный run. По умолчанию выполняется только проверка.');

            return self::FAILURE;
        }
        ImportRun::when($this->argument('run'), fn ($q) => $q->whereKey((int) $this->argument('run')))->whereIn('status', ['running', 'running_rows'])->whereNull('initialized_at')
            ->where('processed_rows', 0)->where('total_rows', 0)
            ->where(fn ($q) => $q->where('heartbeat_at', '<', now()->subSeconds(630))->orWhereNull('heartbeat_at'))->orderBy('id')->limit(20)->get()
            ->each(fn ($run) => $this->line(json_encode(['run_id' => $run->id, 'result' => $starts->reconcile($run, (bool) $this->option('apply'))])));

        return self::SUCCESS;
    }
}
