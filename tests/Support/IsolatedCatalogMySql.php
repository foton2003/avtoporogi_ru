<?php

namespace Tests\Support;

use RuntimeException;

final class IsolatedCatalogMySql
{
    /** Fixture setup must never accept the application's database, even in APP_ENV=testing. */
    public static function assert(string $environment, array $configuration): void
    {
        $host = (string) ($configuration['host'] ?? '');
        $database = (string) ($configuration['database'] ?? '');
        $dedicated = $host === 'dvashop_strict_import_mysql_20261027' && $database === 'dvashop_strict_import_test';
        $binlogDedicated = $host === 'dvashop_binlog_mysql_20261104' && $database === 'dvashop_binlog_test';
        $ownedFixture = in_array($host, ['dvashop_strict_import_mysql_20261027', 'dvashop_binlog_mysql_20261104'], true)
            && preg_match('/^dvashop_full_start_test_[a-f0-9]{12}$/D', $database);
        $legacyDedicated = str_starts_with($host, 'dvashop_safe_partial_mysql_') && $database === 'dvashop_guard_test';
        if ($environment !== 'testing' || ($configuration['driver'] ?? '') !== 'mysql' || (! $dedicated && ! $legacyDedicated && ! $binlogDedicated && ! $ownedFixture)) {
            throw new RuntimeException('A separately isolated catalog MySQL test host and database are required.');
        }
    }
}
