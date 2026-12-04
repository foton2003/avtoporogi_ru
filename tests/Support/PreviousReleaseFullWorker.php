<?php

use App\Enums\ImportRunStatus;
use App\Jobs\CatalogImportChunkJob;
use App\Jobs\CatalogImportStartJob;
use App\Models\ImportRun;
use App\Models\Product;
use App\Services\Catalog\CatalogImportDatabaseGuards;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

// Execute actual b921ed8 application classes, not copies or subclasses of the new code.
$root = getenv('PREVIOUS_RELEASE_ROOT') ?: '/legacy';
$loader = require $root.'/vendor/autoload.php';
$loader->addPsr4('App\\', $root.'/app', true);
$loader->addPsr4('Database\\Factories\\', $root.'/database/factories', true);
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
[$script, $schema, $id, $local, $public] = $argv;
if (! $app->environment('testing') || ! preg_match('/^dvashop_full_start_test_[a-f0-9]{12}$/D', $schema)) {
    throw new RuntimeException('Owned local test schema required');
}
config(['database.default' => 'mysql', 'database.connections.mysql.host' => 'dvashop_strict_import_mysql_20261027',
    'database.connections.mysql.database' => $schema, 'database.connections.mysql.username' => 'root',
    'database.connections.mysql.password' => 'isolated-test-only', 'cache.default' => 'array', 'scout.driver' => null,
    'filesystems.disks.local.root' => $local, 'filesystems.disks.public.root' => $public]);
DB::purge('mysql');
Queue::fake();
Http::preventStrayRequests();
foreach ([ImportRun::class, CatalogImportStartJob::class, CatalogImportChunkJob::class, CatalogImportDatabaseGuards::class] as $class) {
    if (! str_starts_with((new ReflectionClass($class))->getFileName(), $root.'/')) {
        throw new RuntimeException('Previous release source required: '.$class);
    }
}
if (! app(CatalogImportDatabaseGuards::class)->fullArchiveReady()) {
    throw new RuntimeException('Previous release does not recognize the restored archive guard');
}
app()->call([new CatalogImportStartJob((int) $id), 'handle']);
for ($i = 0; $i < 20; $i++) {
    $run = ImportRun::findOrFail($id);
    if (! $run->status->isRowsRunning()) {
        break;
    }
    app()->call([new CatalogImportChunkJob((int) $id), 'handle']);
}
$run = ImportRun::findOrFail($id);
echo json_encode(['status' => $run->status->value, 'last_error' => $run->last_error, 'errors' => $run->errors_count,
    'guard_source_sha256' => hash_file('sha256', $root.'/app/Services/Catalog/CatalogImportDatabaseGuards.php'),
    'archived' => Product::where('status', 'archived')->count()]);
exit($run->status === ImportRunStatus::Done ? 0 : 1);
