<?php

use App\Enums\ImportRunStatus;
use App\Models\ImportRun;
use App\Services\Import\ImportImageTasks;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (getenv('APP_ENV') !== 'testing' || ! in_array((int) getenv('REGISTRATIONS'), [2000, 10000], true)) {
    throw new RuntimeException('Explicit local benchmark configuration required');
}
config(['database.default' => 'mysql', 'database.connections.mysql.host' => 'dvashop_binlog_mysql_20261104', 'database.connections.mysql.database' => 'dvashop_binlog_test', 'database.connections.mysql.username' => 'root', 'database.connections.mysql.password' => 'isolated-binlog-only', 'scout.driver' => null, 'cache.default' => 'array', 'queue.default' => 'sync']);
DB::purge('mysql');
$schema = 'dvashop_image_bench_'.bin2hex(random_bytes(6));
DB::statement('CREATE DATABASE `'.$schema.'`');
config(['database.connections.mysql.database' => $schema]);
DB::purge('mysql');
$app->make(Kernel::class)->call('migrate', ['--force' => true]);
Queue::fake();
$run = ImportRun::factory()->create(['status' => ImportRunStatus::RunningRows]);
$db = DB::connection();
$settings = (array) $db->selectOne('SELECT VERSION() AS version, @@binlog_format AS format, @@binlog_row_image AS row_image, @@binlog_transaction_compression AS compression');
if ($settings['format'] !== 'ROW' || $settings['row_image'] !== 'FULL' || $settings['compression'] != 0) {
    throw new RuntimeException('ROW/FULL, compression OFF required');
}
$bytes = fn () => array_sum(array_map(fn ($r) => (int) $r->File_size, $db->select('SHOW BINARY LOGS')));
$before = $bytes();
$queries = 0;
$db->listen(function () use (&$queries): void {
    $queries++;
});
$start = hrtime(true);
memory_reset_peak_usage();
$n = (int) getenv('REGISTRATIONS');
$tasks = app(ImportImageTasks::class);
for ($i = 0; $i < $n; $i++) {
    if (! $tasks->enqueue($run, 'vehicle', $i + 1, 'https://example.test/image-'.$i.'.jpg')) {
        throw new RuntimeException('Unexpected duplicate');
    }
    if (($i + 1) % 1000 === 0) {
        fwrite(STDERR, 'registered '.($i + 1).PHP_EOL);
    }
}
$seconds = (hrtime(true) - $start) / 1e9;
$binlog = $bytes() - $before;
$sql = $queries;
$run->refresh();
$keys = $run->queued_vehicle_image_keys ?? [];
$result = ['settings' => $settings, 'schema' => $schema, 'registrations' => $n, 'queued_images' => $run->queued_images, 'task_logs' => $run->logs()->whereNotNull('context->image_task')->count(), 'legacy_keys' => count($keys), 'binlog_bytes' => $binlog, 'queries' => $sql, 'seconds' => $seconds, 'peak_bytes' => memory_get_peak_usage(true)];
echo json_encode($result, JSON_PRETTY_PRINT).PHP_EOL;
