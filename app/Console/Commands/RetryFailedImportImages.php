<?php

namespace App\Console\Commands;

use App\Models\ImportRun;
use App\Services\Import\ImportImageRetry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RetryFailedImportImages extends Command
{
    protected $signature = 'catalog-import:retry-failed-images {run} {--apply : Explicitly enqueue a bounded batch} {--confirm= : Exact fresh dry-run confirmation} {--kind=all : all, product or vehicle} {--limit=50 : Maximum jobs in this batch, capped at 500} {--output= : Absolute path for the full JSON report}';

    protected $description = 'Read-only failed image selection by default; never restarts FULL or retries failed_jobs.';

    public function handle(ImportImageRetry $retry): int
    {
        if (! app()->environment('local', 'testing') || (app()->environment('local')
            && (! in_array(DB::connection()->getConfig('host'), ['mysql', 'localhost', '127.0.0.1'], true)
                || DB::connection()->getDatabaseName() !== 'dvashop'))) {
            throw new RuntimeException('Разрешена только проверенная локальная БД DVASHOP.');
        }
        if ($path = $this->option('output')) {
            if (! str_starts_with($path, '/') || is_file($path) || ! is_writable(dirname($path))) {
                throw new RuntimeException('Нужен новый абсолютный путь отчёта в доступной папке.');
            }
        }
        if ($this->option('apply')) {
            if (! $this->option('confirm')) {
                $this->error('Требуется точный --confirm из dry-run. Ничего не отправлено.');

                return self::FAILURE;
            }
            $plan = $retry->apply(ImportRun::findOrFail((int) $this->argument('run')), $this->option('confirm'), (int) $this->option('limit'), $this->option('kind'));
        } else {
            if (DB::getDriverName() === 'mysql') {
                DB::statement('SET TRANSACTION READ ONLY');
            }
            DB::beginTransaction();
            try {
                $plan = $retry->inspect(ImportRun::findOrFail((int) $this->argument('run')), $this->option('kind'));
            } finally {
                DB::rollBack();
            }
        }
        if ($path = $this->option('output')) {
            if (! str_starts_with($path, '/')) {
                throw new RuntimeException('--output должен быть абсолютным путём.');
            }
            if (is_file($path)) {
                throw new RuntimeException('Файл отчёта уже существует; укажите новый путь.');
            }
            file_put_contents($path, json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            chmod($path, 0600);
        }
        unset($plan['items']);
        $this->line(json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return empty($plan['conflicts']) ? self::SUCCESS : self::FAILURE;
    }
}
