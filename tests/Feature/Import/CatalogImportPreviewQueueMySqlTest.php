<?php

use App\Filament\Pages\CatalogImportPage;
use App\Jobs\CatalogImportPreviewJob;
use App\Models\CatalogImportPreview;
use App\Models\ImportRun;
use App\Models\PartType;
use App\Models\User;
use App\Services\Catalog\CatalogConfigurations;
use App\Services\Import\CatalogImportPreviewService;
use Database\Seeders\PartTypeSeeder;
use Database\Seeders\ProductCatalogSeeder;
use Database\Seeders\ProductOptionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Support\IsolatedCatalogMySql;

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql') {
        // This committed cross-process fixture must not become the baseline for transactional tests.
        RefreshDatabaseState::$migrated = false;
    }
});

// Committed fixtures are required for a real worker in a separate PHP process.
test('a real MySQL queue completes the persisted preview after the upload request has ended and duplicate deliveries are harmless', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Requires separately isolated MySQL and real queue workers.');
    }
    IsolatedCatalogMySql::assert(app()->environment(), DB::connection()->getConfig());
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    $directory = sys_get_temp_dir().'/catalog-preview-queue-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    config(['filesystems.disks.local.root' => $directory.'/files', 'queue.default' => 'database']);
    Storage::forgetDisk('local');
    Storage::disk('local')->makeDirectory('fixtures');
    $this->seed([ProductCatalogSeeder::class, ProductOptionSeeder::class, PartTypeSeeder::class]);
    PartType::factory()->create(['title' => 'Queued item', 'parent_id' => null]);
    $csv = Storage::disk('local')->path('fixtures/prices.csv');
    file_put_contents($csv, "Название,Профиль,Положение,Материал,Толщина металла,Цена\nQueued item,-,Левый,ХКС,1 мм,123\n");
    app(CatalogConfigurations::class)->install($csv);
    $xlsx = Storage::disk('local')->path('fixtures/catalog.xlsx');
    $writer = new Writer;
    $writer->openToFile($xlsx);
    $writer->addRow(Row::fromValues(['', '', '', '', '', '', 'Queued item']));
    $writer->addRow(Row::fromValues(['Фото', 'Марка', 'Модель', 'Поколение', 'Годы', 'Кузов', 'Queued item']));
    $writer->addRow(Row::fromValues(['', 'Queued make', 'Queued model', 'One', '2000-2005', 'Body', 1]));
    $writer->close();
    $uploadExcel = getenv('DVASHOP_ASYNC_BENCH_EXCEL') ?: $xlsx;
    $uploadCsv = getenv('DVASHOP_ASYNC_BENCH_CSV') ?: $csv;
    $sourceHashes = [hash_file('sha256', $uploadExcel), hash_file('sha256', $uploadCsv)];
    $admin = User::factory()->superAdmin()->create();
    $this->actingAs($admin);
    $catalogBefore = [];
    foreach (['part_types', 'catalog_configurations', 'products', 'product_variants', 'product_images', 'product_fitments',
        'vehicle_makes', 'vehicle_models', 'vehicle_generations'] as $table) {
        $catalogBefore[$table] = DB::table($table)->orderBy('id')->get()->toJson();
    }
    $page = Livewire::test(CatalogImportPage::class)
        ->set('file', UploadedFile::fake()->createWithContent('catalog.xlsx', file_get_contents($uploadExcel)))
        ->set('configurationFile', UploadedFile::fake()->createWithContent('prices.csv', file_get_contents($uploadCsv)));
    $start = hrtime(true);
    $page->call('submitImport')->assertHasNoErrors()->assertSee('Ожидание очереди');
    $uploadSeconds = (hrtime(true) - $start) / 1e9;
    unlink($xlsx);
    unlink($csv);
    unset($page); // No request/browser object is retained by the preparation.
    $run = ImportRun::firstOrFail();
    $preview = CatalogImportPreview::firstOrFail();
    expect(DB::table('jobs')->where('queue', 'imports')->count())->toBe(1)
        ->and($run->started_at)->toBeNull()->and($uploadSeconds)->toBeLessThan(5.0);
    app(CatalogImportPreviewService::class)->request($run);
    expect(DB::table('jobs')->count())->toBe(1);
    CatalogImportPreviewJob::dispatch($preview->id, $preview->revision)->onConnection('database')->onQueue('imports');
    $c = DB::connection()->getConfig();
    $settings = ['environment' => ['APP_ENV' => 'testing', 'APP_KEY' => config('app.key'),
        'APP_CONFIG_CACHE' => $directory.'/no-config.php', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => $c['host'],
        'DB_PORT' => (string) $c['port'], 'DB_DATABASE' => $c['database'], 'DB_USERNAME' => $c['username'], 'DB_PASSWORD' => $c['password'],
        'DB_URL' => '', 'DB_SOCKET' => '', 'QUEUE_CONNECTION' => 'database', 'DB_QUEUE_CONNECTION' => 'mysql',
        'CACHE_STORE' => 'array', 'SCOUT_DRIVER' => 'null', 'TELESCOPE_ENABLED' => 'false', 'PULSE_ENABLED' => 'false', 'NIGHTWATCH_ENABLED' => 'false'],
        'storage' => $directory.'/files'];
    file_put_contents($directory.'/worker.json', json_encode($settings, JSON_THROW_ON_ERROR));
    chmod($directory.'/worker.json', 0600);
    $processes = [];
    $workerStarted = hrtime(true);
    try {
        foreach ([0, 1] as $i) {
            $processes[] = proc_open([PHP_BINARY, base_path('tests/Support/CatalogPreviewQueueWorker.php'), $directory.'/worker.json'],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$directory/out$i", 'w'], 2 => ['file', "$directory/err$i", 'w']], $pipes, base_path());
        }
        foreach ($processes as $i => $process) {
            expect(proc_close($process))->toBe(0, file_get_contents("$directory/err$i"));
        }
        $processes = [];
        expect($preview->fresh()->state)->toBe('ready')->and($preview->fresh()->attempts)->toBe(1)
            ->and(DB::table('jobs')->count())->toBe(0)->and(DB::table('failed_jobs')->count())->toBe(0)
            ->and(DB::table('products')->count())->toBe(0)->and(DB::table('vehicle_generations')->count())->toBe(0)
            ->and($run->fresh()->started_at)->toBeNull()->and($run->fresh()->processed_rows)->toBe(0);
        foreach ($catalogBefore as $table => $before) {
            expect(DB::table($table)->orderBy('id')->get()->toJson())->toBe($before);
        }
        Livewire::withQueryParams(['preview' => $run->id])->test(CatalogImportPage::class)
            ->assertSet('configurationReview.preview_state', 'ready')->assertSee('Создать этот автомобиль');
        expect(DB::table('jobs')->count())->toBe(0);
        file_put_contents('/tmp/dvashop-async-real-queue-metrics.json', json_encode(['upload_seconds' => $uploadSeconds,
            'summary_bytes' => strlen(json_encode($preview->fresh()->summary)), 'worker_attempts' => $preview->fresh()->attempts, 'worker_seconds' => (hrtime(true) - $workerStarted) / 1e9,
            'real_sources' => (bool) getenv('DVASHOP_ASYNC_BENCH_EXCEL'), 'source_sha256' => $sourceHashes]));
        // A slow confirmation may lock its ImportRun while revalidating the catalogue.
        // The preview row must remain available to polling and repeated HTTP requests.
        $service = app(CatalogImportPreviewService::class);
        $ready = $preview->fresh();
        $reviewed = $service->approvePendingVehicles($run, $admin, $ready->id, $ready->revision, $ready->summary['confirmation']);
        $service->approvePendingVehicles($run, $admin, $ready->id, $ready->revision, $ready->summary['confirmation']);
        expect(DB::table('jobs')->where('queue', 'imports')->count())->toBe(1);
        $process = proc_open([PHP_BINARY, base_path('tests/Support/CatalogPreviewQueueWorker.php'), $directory.'/worker.json'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$directory/review-out", 'w'], 2 => ['file', "$directory/review-err", 'w']], $pipes, base_path());
        expect(proc_close($process))->toBe(0, file_get_contents("$directory/review-err"));
        $service->confirm($run, $admin, $reviewed->fresh()->summary['confirmation']);
        $other = new PDO('mysql:host='.$c['host'].';port='.$c['port'].';dbname='.$c['database'], $c['username'], $c['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $other->beginTransaction();
        $other->query('SELECT id FROM import_runs WHERE id='.(int) $run->id.' FOR UPDATE')->fetchAll();
        DB::statement('SET SESSION innodb_lock_wait_timeout=2');
        try {
            $processes[] = proc_open([PHP_BINARY, base_path('tests/Support/CatalogPreviewQueueWorker.php'), $directory.'/worker.json'],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$directory/confirm-out", 'w'], 2 => ['file', "$directory/confirm-err", 'w']], $pipes, base_path());
            $deadline = hrtime(true) + 10_000_000_000;
            while ($preview->fresh()->state !== 'confirming' && hrtime(true) < $deadline) {
                usleep(20000);
            }
            expect($preview->fresh()->state)->toBe('confirming');
            $httpStarted = hrtime(true);
            Livewire::withQueryParams(['preview' => $run->id])->test(CatalogImportPage::class)
                ->call('refreshPreview')->call('previewConfigurationImport', $run->id)->assertHasNoErrors()
                ->assertSet('configurationReview.preview_state', 'confirming');
            $duringConfirmation = (hrtime(true) - $httpStarted) / 1e9;
            expect($duringConfirmation)->toBeLessThan(2.0);
        } finally {
            $other->rollBack();
            DB::statement('SET SESSION innodb_lock_wait_timeout=50');
        }
        expect(proc_close(array_pop($processes)))->toBe(0, file_get_contents("$directory/confirm-err"));
        expect($preview->fresh()->state)->toBe('confirmed')->and($run->fresh()->started_at)->not->toBeNull();
        expect(DB::table('jobs')->where('queue', 'imports')->count())->toBe(1); // Execution is queued, never run by this test.
        file_put_contents('/tmp/dvashop-async-confirm-poll-metrics.json', json_encode(['seconds' => $duringConfirmation]));
    } finally {
        foreach ($processes as $process) {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
        unlink($directory.'/worker.json');
    }
});
