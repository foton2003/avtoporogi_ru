<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/** Only disposable fixture rows in an explicitly owned schema on the dedicated test host. */
final class FullStartDatabase
{
    private static ?string $database = null;

    private static ?string $storageToken = null;

    private static array $baseline = [];

    public static function prepare(): void
    {
        $_SERVER['TEST_TOKEN'] = self::$storageToken ??= 'full-start-'.bin2hex(random_bytes(8));
        expect(app()->environment())->toBe('testing');
        if (DB::getDriverName() === 'mysql') {
            $configuration = config('database.connections.mysql');
            IsolatedCatalogMySql::assert(app()->environment(), $configuration);
            if (self::$database === null) {
                self::$database = 'dvashop_full_start_test_'.bin2hex(random_bytes(6));
                config(['database.connections.startup_admin' => array_replace($configuration, ['database' => 'mysql'])]);
                DB::connection('startup_admin')->statement('CREATE DATABASE `'.self::$database.'`');
            }
            config(['database.connections.mysql.database' => self::$database]);
            DB::purge('mysql');
        } else {
            expect(DB::getDriverName())->toBe('sqlite')->and(DB::connection()->getDatabaseName())->toBe(':memory:');
        }
        app('Illuminate\Contracts\Console\Kernel')->call('migrate', ['--force' => true]);
        if (DB::getDriverName() === 'mysql' && self::$baseline === []) {
            foreach (DB::getSchemaBuilder()->getTableListing(self::$database, false) as $table) {
                self::$baseline[$table] = DB::table($table)->get()->map(fn ($r) => (array) $r)->all();
            }
        }
    }

    public static function finish(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        expect(DB::connection()->getDatabaseName())->toBe(self::$database);
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach (self::$baseline as $table => $rows) {
                if (in_array($table, ['migrations', 'catalog_import_protections'], true)) {
                    continue;
                }
                DB::table($table)->delete();
            }
            foreach (self::$baseline as $table => $rows) {
                if ($table !== 'migrations' && $rows !== []) {
                    DB::table($table)->insert($rows);
                }
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }
}
