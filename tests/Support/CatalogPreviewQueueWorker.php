<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$input = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
foreach ($input['environment'] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
\Tests\Support\IsolatedCatalogMySql::assert(app()->environment(), DB::connection()->getConfig());
config(['filesystems.disks.local.root' => $input['storage'], 'queue.default' => 'database']);
exit(Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'imports', '--once' => true,
    '--timeout' => 600, '--tries' => 3, '--sleep' => 0]));
