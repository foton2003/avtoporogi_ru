<?php

use App\Models\ImportRun;
use App\Models\Product;
use App\Services\Import\ImportImageTasks;
use App\Services\Import\ImportRowCommit;
use App\Services\ImportLogger;
use App\Services\ImportRunStats;
use App\Services\ImportStatusService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
[$script, $schema, $id, $phase, $marker] = $argv;
if ($app->environment() !== 'testing' || ! preg_match('/^dvashop_full_start_test_[a-f0-9]{12}$/D', $schema)) {
    throw new RuntimeException('Owned local test schema required');
}
$host = getenv('TEST_IMPORT_MYSQL_HOST') ?: 'dvashop_strict_import_mysql_20261027';
$passwords = ['dvashop_strict_import_mysql_20261027' => 'isolated-test-only', 'dvashop_binlog_mysql_20261104' => 'isolated-binlog-only'];
if (! isset($passwords[$host])) {
    throw new RuntimeException('Dedicated local test host required');
}
config(['database.default' => 'mysql', 'database.connections.mysql.host' => $host,
    'database.connections.mysql.database' => $schema, 'database.connections.mysql.username' => 'root',
    'database.connections.mysql.password' => $passwords[$host], 'cache.default' => 'array', 'scout.driver' => null]);
DB::purge('mysql');
if (getenv('IMPORT_WORKER_TRACE')) {
    fwrite(STDERR, json_encode(['phase' => $phase, 'marker' => $marker, 'schema' => $schema]).PHP_EOL);
    DB::listen(fn ($event) => fwrite(STDERR, $event->sql.PHP_EOL));
}
$run = ImportRun::findOrFail((int) $id);
if (in_array($phase, ['terminal-cancel', 'terminal-fail', 'terminal-markDone', 'terminal-failFromRowErrors'], true)) {
    file_put_contents($marker.'.ready', json_encode(['connection_id' => DB::selectOne('SELECT CONNECTION_ID() AS id')->id]));
    rename($marker.'.ready', $marker);
    $method = substr($phase, strlen('terminal-'));
    $result = app(ImportStatusService::class)->{$method}($run, 'stale competing failure');
    echo $result->status->value;
    exit;
}
if ($phase === 'images') {
    for ($i = 0; $i < 50; $i++) {
        app(ImportRunStats::class)->incrementMany($run, ['processed_images' => 1, 'warnings_count' => 1]);
    }
    exit;
}
config(['queue.default' => 'database', 'queue.connections.database.connection' => 'mysql', 'queue.connections.database.retry_after' => 900]);
app(ImportRowCommit::class)->run($run, 0, 'saved', function () use ($run, $phase, $marker): void {
    $product = Product::factory()->create(['title' => 'durable worker product']);
    app(ImportImageTasks::class)->enqueue($run, 'product', $product->id, 'https://example.test/durable.jpg');
    app(ImportRunStats::class)->increment($run, 'created_products');
    app(ImportLogger::class)->warning($run, 'durable worker detail', ['row' => 3]);
    if ($phase === 'inside') {
        file_put_contents($marker, 'inside');
        sleep(30);
    }
});
file_put_contents($marker, 'committed');
if ($phase === 'after') {
    sleep(30);
}
