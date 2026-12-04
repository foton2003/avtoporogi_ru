<?php

namespace App\Console\Commands;

use App\Services\Import\CatalogImportCanceledFullRecovery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class InspectCanceledFullRecovery extends Command
{
    protected $signature = 'catalog-import:inspect-full-recovery {run}';

    protected $description = 'Read-only validation of canceled FULL recovery; never dispatches jobs or changes the import.';

    public function handle(CatalogImportCanceledFullRecovery $recovery): int
    {
        if (! app()->environment('local', 'testing') || (app()->environment('local')
            && (! in_array(DB::connection()->getConfig('host'), ['mysql', 'localhost', '127.0.0.1'], true)
                || DB::connection()->getDatabaseName() !== 'dvashop'))) {
            $this->error('Команда разрешена только для проверенной локальной БД DVASHOP.');

            return self::FAILURE;
        }
        try {
            $started = microtime(true);
            $result = $recovery->inspect((int) $this->argument('run'));
            $this->line(json_encode($result + ['seconds' => round(microtime(true) - $started, 3)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
