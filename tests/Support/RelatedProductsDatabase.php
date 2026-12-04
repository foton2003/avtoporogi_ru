<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class RelatedProductsDatabase
{
    private static bool $migrated = false;

    public static function prepare(): void
    {
        if (! app()->environment('testing')) {
            throw new RuntimeException('Related product fixtures require APP_ENV=testing.');
        }
        if (DB::getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:') {
            if (app('Illuminate\Contracts\Console\Kernel')->call('migrate', ['--force' => true]) !== 0) {
                throw new RuntimeException('Disposable fixture migrations failed.');
            }

            return;
        }
        $configuration = config('database.connections.mysql');
        if (DB::getDriverName() !== 'mysql' || $configuration['host'] !== 'dvashop_related_mysql'
            || $configuration['database'] !== 'dvashop_related_test') {
            throw new RuntimeException('Only SQLite :memory: or the disposable related-product MySQL container is allowed.');
        }
        if (! self::$migrated) {
            if (app('Illuminate\Contracts\Console\Kernel')->call('migrate', ['--force' => true]) !== 0) {
                throw new RuntimeException('Disposable fixture migrations failed.');
            }
            self::$migrated = true;
        }
        DB::beginTransaction();
    }

    public static function finish(): void
    {
        if (DB::getDriverName() === 'mysql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }
}
