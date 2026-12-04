<?php

use App\Models\ImportRun;
use App\Services\ImportLogger;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (getenv('APP_ENV') !== 'testing') {
    throw new RuntimeException('testing only');
}
config(['database.default' => 'mysql', 'database.connections.mysql.host' => 'dvashop_binlog_mysql_20261104', 'database.connections.mysql.database' => 'dvashop_binlog_test', 'database.connections.mysql.username' => 'root', 'database.connections.mysql.password' => 'isolated-binlog-only', 'scout.driver' => null, 'cache.default' => 'array', 'queue.default' => 'sync']);
DB::purge('mysql');
$db = DB::connection();
$schema = 'dvashop_binlog_bench_'.bin2hex(random_bytes(5));
$db->statement('CREATE DATABASE `'.$schema.'`');
config(['database.connections.mysql.database' => $schema]);
DB::purge('mysql');
$db = DB::connection();
$app->make(Kernel::class)->call('migrate', ['--force' => true]);
$run = ImportRun::factory()->create(['import_mode' => 'full', 'total_rows' => 2119]);
$run->forceFill(['prepared_rows' => ['padding' => str_repeat('p', 5400000)], 'configuration_review' => ['padding' => str_repeat('r', 1800000)]])->save();
$size = fn () => array_sum(array_map(fn ($r) => (int) $r->File_size, $db->select('SHOW BINARY LOGS')));
$before = $size();
$queries = 0;
$updates = 0;
$inserts = 0;
$sample = null;
$db->listen(function ($q) use (&$queries, &$updates, &$inserts, &$sample) {
    $queries++;
    if (str_starts_with($q->sql, 'update `import_runs`')) {
        $updates++;
        $sample ??= $q->sql;
    }if (str_starts_with($q->sql, 'insert into `import_logs`')) {
        $inserts++;
    }
});
$logger = $app->make(ImportLogger::class);
$start = hrtime(true);
if (function_exists('memory_reset_peak_usage')) {
    memory_reset_peak_usage();
}
$work = function () use ($logger, $run) {
    for ($i = 0; $i < 2527; $i++) {
        $ctx = ['row' => ($i % 2119) + 3, 'detail' => 'Detailed synthetic failure '.$i];
        $i < 839 ? $logger->error($run, 'Row error', $ctx) : $logger->warning($run, 'Row warning', $ctx);
    }
};
if (getenv('BENCH_BATCH')) {
    for ($offset = 0; $offset < 2527; $offset += 20) {
        $logger->batch($run, function () use ($logger, $run, $offset) {
            for ($i = $offset; $i < min(2527, $offset + 20); $i++) {
                $ctx = ['row' => ($i % 2119) + 3, 'detail' => 'Detailed synthetic failure '.$i];
                $i < 839 ? $logger->error($run, 'Row error', $ctx) : $logger->warning($run, 'Row warning', $ctx);
            }
        });
    }
} else {
    $work();
}
$seconds = (hrtime(true) - $start) / 1e9;
$after = $size();
$run->refresh();
$result = ['version' => $db->selectOne('SELECT VERSION() v,@@log_bin log_bin,@@binlog_format format,@@binlog_row_image image,@@binlog_transaction_compression compression'), 'schema' => $schema, 'events' => 2527, 'errors' => $run->errors_count, 'warnings' => $run->warnings_count, 'logs' => $run->logs()->count(), 'seconds' => $seconds, 'peak_bytes' => memory_get_peak_usage(true), 'sql_count' => $queries, 'run_updates' => $updates, 'log_inserts' => $inserts, 'counter_sql' => $sample, 'binlog_before_bytes' => $before, 'binlog_after_bytes' => $after, 'binlog_delta_bytes' => $after - $before];
file_put_contents(getenv('BENCH_OUTPUT'), json_encode($result, JSON_PRETTY_PRINT));
echo json_encode($result, JSON_PRETTY_PRINT),PHP_EOL;
