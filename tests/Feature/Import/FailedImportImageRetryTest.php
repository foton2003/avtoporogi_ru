<?php

use App\Enums\ImportRunStatus;
use App\Jobs\DownloadProductImageJob;
use App\Jobs\DownloadVehicleGenerationImageJob;
use App\Jobs\Middleware\VerifyImageRetryWorker;
use App\Models\ImportRun;
use App\Models\PartType;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\VehicleGeneration;
use App\Services\Catalog\CatalogImportProtections;
use App\Services\Import\ImportImageDownloader;
use App\Services\Import\ImportImageRetry;
use App\Services\Import\ImportImageTasks;
use App\Services\Import\ImportPartTypeResolver;
use App\Services\Media\ImageDownloadService;
use App\Services\Media\ImageProcessingService;
use App\Services\Media\ProductGalleryService;
use App\Services\Media\VehicleImageNotFound;
use App\Services\Media\VehicleImageQuality;
use App\Services\SpreadsheetReader;
use Database\Seeders\ProductCatalogSeeder;
use Database\Seeders\ProductOptionSeeder;
use Illuminate\Bus\Dispatcher;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Support\IsolatedCatalogMySql;

/** One owned MySQL schema per process; retain additive migrations, reset only its fixture rows. */
function &imageRetryMySqlState(): array
{
    static $state = [];

    return $state;
}

// Deliberately no RefreshDatabase/DatabaseMigrations: never invoke migrate:fresh.
// Every application has its own new SQLite :memory: PDO and runs additive migrations only.
beforeEach(function (): void {
    expect(app()->environment())->toBe('testing');
    $this->travelTo(now()->startOfSecond()); // Deterministic queue available_at; only explicit test travel advances time.
    if (config('database.default') === 'mysql') {
        $cfg = config('database.connections.mysql');
        IsolatedCatalogMySql::assert(app()->environment(), $cfg);
        config(['database.connections.recovery_admin' => array_replace($cfg, ['database' => 'mysql'])]);
        $state = &imageRetryMySqlState();
        if (! isset($state['database'])) {
            $state['database'] = 'dvashop_image_retry_test_'.bin2hex(random_bytes(6));
            $admin = DB::connection('recovery_admin');
            $admin->statement('CREATE DATABASE `'.$state['database'].'`');
            $ownedDatabase = $state['database'];
            $cleanupPdo = $admin->getPdo();
            register_shutdown_function(fn () => $cleanupPdo->exec('DROP DATABASE IF EXISTS `'.$ownedDatabase.'`'));
        }
        $this->imageRetryDatabase = $state['database'];
        config(['database.connections.mysql.database' => $this->imageRetryDatabase]);
        DB::purge('mysql');
    } else {
        expect(DB::getDriverName())->toBe('sqlite')->and(DB::connection()->getDatabaseName())->toBe(':memory:');
    }
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    if (isset($this->imageRetryDatabase)) {
        $state = &imageRetryMySqlState();
        if (! isset($state['baseline'])) {
            $state['baseline'] = [];
            foreach (DB::getSchemaBuilder()->getTableListing(null, false) as $table) {
                $state['baseline'][$table] = DB::table($table)->get()->map(fn ($r) => (array) $r)->all();
            }
        }
    }
    config(['queue.default' => 'database', 'queue.connections.database.connection' => config('database.default'),
        'queue.connections.database.retry_after' => 660, 'queue.failed.database' => config('database.default')]);
    Storage::fake('local');
    Storage::fake('public');
    Http::preventStrayRequests();
    Bus::fake();
    $this->seed([ProductCatalogSeeder::class, ProductOptionSeeder::class]);
    $this->actingAs($this->admin = User::factory()->superAdmin()->create());
});

afterEach(function (): void {
    if (isset($this->imageRetryDatabase)) {
        $state = &imageRetryMySqlState();
        expect(DB::connection()->getDatabaseName())->toBe($state['database']);
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            // This table is deliberately immutable by DELETE; truncate only this owned test table.
            if (DB::table('catalog_import_protections')->exists()) {
                DB::table('catalog_import_protections')->truncate();
            }
            DB::transaction(function () use ($state): void {
                foreach ($state['baseline'] as $table => $rows) {
                    if (in_array($table, ['migrations', 'catalog_import_protections'], true)) {
                        continue;
                    }
                    DB::table($table)->delete();
                }
                foreach ($state['baseline'] as $table => $rows) {
                    if ($table !== 'migrations' && $rows !== []) {
                        DB::table($table)->insert($rows);
                    }
                }
            });
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }
});

function retryImageFixture(string $kind = 'product', array $details = []): array
{
    $run = ImportRun::factory()->create(['type' => 'catalog', 'import_mode' => 'full', 'status' => ImportRunStatus::ProcessingImages,
        'total_rows' => 1, 'current_row' => 1, 'processed_rows' => 1, 'queued_images' => 0, 'processed_images' => 0, 'failed_images' => 0]);
    $entity = $kind === 'product' ? Product::factory()->create(['import_source' => null])
        : VehicleGeneration::factory()->create(['import_source' => 'catalog', 'last_import_run_id' => $run->id, 'image' => null, 'years_label' => '2000-2005', 'body' => 'SUV']);
    if ($kind === 'product') {
        ProductVariant::factory()->create(['product_id' => $entity->id, 'is_default' => true]);
        DB::table('products')->where('id', $entity->id)->update(['import_source' => 'catalog', 'last_import_run_id' => $run->id]);
        $entity->refresh();
    }
    $url = 'https://images.example.test/'.$entity->id.'.png';
    $job = $kind === 'product' ? new DownloadProductImageJob($entity->id, $url, $run->id) : new DownloadVehicleGenerationImageJob($entity->id, $url, $run->id);
    $tasks = app(ImportImageTasks::class);
    $tasks->enqueue($run, $kind, $entity->id, $url);
    $tasks->complete($job, $kind, false, $details + ['error' => 'network timed out']);
    expect($run->fresh()->status)->toBe(ImportRunStatus::Done);

    return [$run->fresh(), $entity, $job];
}

function retryImageNetwork(?string $bytes = null): void
{
    $media = Mockery::mock(ImageDownloadService::class, [app(ImageProcessingService::class)])
        ->makePartial()->shouldAllowMockingProtectedMethods();
    $media->shouldReceive('resolveImageHost')->andReturn(['8.8.8.8']);
    app()->instance(ImageDownloadService::class, $media);
    Http::fake(['https://images.example.test/*' => Http::response($bytes ?? test_image_binary('png', 64, 48), 200, ['Content-Type' => 'image/png'])]);
}

function retryImageWorker(): void
{
    $delivery = Queue::connection('database')->pop('imports-images');
    expect($delivery)->not->toBeNull('Queue state: '.json_encode(DB::table('jobs')->get(['queue', 'available_at', 'reserved_at'])->all()).' now='.now()->timestamp);
    Bus::swap(new Dispatcher(app()));
    app('queue.worker')->process('database', $delivery, new WorkerOptions(maxTries: 3));
}

test('new product image payload has no queue age deadline and executes after thirteen hours', function (): void {
    [$run, $product, $job] = retryImageFixture();
    // Build a fresh ordinary task on the synthetic run, preserving its original failed history.
    $run->update(['status' => ImportRunStatus::ProcessingImages]);
    $job = new DownloadProductImageJob($product->id, 'https://images.example.test/long-wait.png', $run->id);
    app(ImportImageTasks::class)->enqueue($run, 'product', $product->id, $job->url);
    Queue::connection('database')->push($job, '', 'imports-images');
    $payload = json_decode(DB::table('jobs')->first()->payload, true);
    expect($payload['retryUntil'])->toBeNull()->and($payload['maxTries'])->toBe(3)->and($payload['timeout'])->toBe(420)
        ->and($payload['failOnTimeout'])->toBeTrue();
    $this->travel(13)->hours();
    retryImageNetwork();
    retryImageWorker();
    expect($run->fresh()->processed_images)->toBe(1)->and($product->images()->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(0);
    Http::assertSentCount(1);
});

test('dry-run is read only and confirmed retries preserve IDs prices variants and manual gallery', function (): void {
    [$run, $product, $original] = retryImageFixture();
    Storage::disk('public')->put('manual.png', test_image_binary('png'));
    $manual = ProductImage::factory()->create(['product_id' => $product->id, 'path' => 'manual.png', 'source_type' => 'manual', 'is_main' => true]);
    $before = [$product->fresh()->getRawOriginal(), $product->variants()->get()->map->getRawOriginal()->all(), $manual->fresh()->getRawOriginal()];
    $counters = $run->only(['status', 'processed_images', 'failed_images', 'queued_images', 'current_row']);
    $retry = app(ImportImageRetry::class);
    $logCount = $run->logs()->count();
    $plan = $retry->inspect($run);
    expect($plan['counts'])->toBe(['product' => 1])->and($plan['states'])->toBe(['eligible' => 1])
        ->and($run->logs()->count())->toBe($logCount)->and(DB::table('jobs')->count())->toBe(0);
    $applied = $retry->apply($run, $plan['confirmation']);
    expect($applied['queued'])->toBe(1)->and($retry->apply($run, $plan['confirmation'])['already_applied'])->toBeTrue()
        ->and(DB::table('jobs')->count())->toBe(1);
    retryImageNetwork();
    retryImageWorker();
    expect($product->images()->count())->toBe(2)->and($manual->fresh()->getRawOriginal())->toBe($before[2])
        ->and($product->fresh()->getRawOriginal())->toBe($before[0])
        ->and($product->variants()->get()->map->getRawOriginal()->all())->toBe($before[1])
        ->and($run->fresh()->only(array_keys($counters)))->toBe($counters);
    expect($retry->inspect($run)['states'])->toBe(['already_retried_successfully' => 1]);
    Http::assertSentCount(1);
});

test('partial series retries only failed sources and preserves already saved source rows', function (): void {
    [$run, $product, $original] = retryImageFixture(details: ['saved_urls' => ['https://images.example.test/part1.png'],
        'failed_sources' => [['url' => 'https://images.example.test/part2.png', 'error' => '429']]]);
    Storage::disk('public')->put('part1.png', test_image_binary('png'));
    $saved = ProductImage::factory()->create(['product_id' => $product->id, 'path' => 'part1.png', 'source_url' => 'https://images.example.test/part1.png', 'source_type' => 'import', 'is_main' => true]);
    $before = $saved->fresh()->getRawOriginal();
    $retry = app(ImportImageRetry::class);
    $plan = $retry->inspect($run);
    expect($plan['items'][0]['urls'])->toBe(['https://images.example.test/part2.png']);
    $retry->apply($run, $plan['confirmation']);
    retryImageNetwork();
    retryImageWorker();
    expect($saved->fresh()->getRawOriginal())->toBe($before);
    Http::assertSent(fn ($r) => $r->url() === 'https://images.example.test/part2.png');
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'part1'));
    expect($product->images()->count())->toBe(2);
});

test('already saved failed-source URL is excluded even if its receipt says failed', function (): void {
    [$run, $product, $job] = retryImageFixture();
    Storage::disk('public')->put('saved.png', test_image_binary('png'));
    ProductImage::factory()->create(['product_id' => $product->id, 'path' => 'saved.png', 'source_url' => $job->url, 'source_type' => 'import']);
    $plan = app(ImportImageRetry::class)->inspect($run);
    expect($plan['states'])->toBe(['already_saved_or_duplicate' => 1]);
    expect(app(ImportImageRetry::class)->apply($run, $plan['confirmation'])['queued'])->toBe(0);
    Http::assertNothingSent();
});

test('changed target gallery journal or confirmation is refused without queue writes', function (string $change): void {
    [$run, $product] = retryImageFixture();
    $retry = app(ImportImageRetry::class);
    $plan = $retry->inspect($run);
    if ($change === 'owner') {
        DB::table('products')->where('id', $product->id)->update(['last_import_run_id' => null]);
    }
    if ($change === 'price') {
        DB::table('product_variants')->where('product_id', $product->id)->update(['price' => 987]);
    }
    if ($change === 'journal') {
        $run->logs()->first()->update(['context' => []]);
    }
    if ($change === 'token') {
        $plan['confirmation'] = str_repeat('0', 64);
    }
    expect(fn () => $retry->apply($run, $plan['confirmation']))->toThrow(RuntimeException::class)
        ->and(DB::table('jobs')->count())->toBe(0);
})->with(['owner', 'price', 'journal', 'token']);

test('vehicle retries retain inconclusive light checks and never replace an existing vehicle image', function (bool $existing): void {
    [$run, $g] = retryImageFixture('vehicle', ['failed_sources' => [['url' => 'https://images.example.test/car.png', 'error' => 'inconclusive_light_checks']]]);
    if ($existing) {
        DB::table('vehicle_generations')->where('id', $g->id)->update(['image' => 'manual-car.png', 'image_source_url' => null]);
    }
    $retry = app(ImportImageRetry::class);
    $plan = $retry->inspect($run);
    expect($plan['reasons']['vehicle'])->toBe(['inconclusive_light_checks' => 1]);
    if ($existing) {
        expect($plan['states'])->toBe(['existing_vehicle_image_preserved' => 1]);

        return;
    }
    $before = $g->fresh()->getRawOriginal();
    $retry->apply($run, $plan['confirmation']);
    $downloader = Mockery::mock(ImportImageDownloader::class);
    $downloader->shouldReceive('canReuseVehicleImage')->andReturnFalse();
    $downloader->shouldReceive('downloadVehicleGenerationImage')->andThrow(new RuntimeException('inconclusive_light_checks'));
    app()->instance(ImportImageDownloader::class, $downloader);
    for ($i = 0; $i < 3; $i++) {
        retryImageWorker();
        $this->travel(3)->minutes();
    }
    expect($g->fresh()->getRawOriginal())->toBe($before)->and(DB::table('jobs')->count())->toBe(0)
        ->and($retry->inspect($run)['items'][0]['rounds'])->toBe(1);
})->with([false, true]);

test('product retries are bounded on network or rate failures and record every final result', function (string $error): void {
    [$run, $p] = retryImageFixture();
    $retry = app(ImportImageRetry::class);
    $retry->apply($run, $retry->inspect($run)['confirmation']);
    $downloader = Mockery::mock(ImportImageDownloader::class);
    $downloader->shouldReceive('download')->times(3)->andThrow(new RuntimeException($error));
    app()->instance(ImportImageDownloader::class, $downloader);
    for ($i = 0; $i < 3; $i++) {
        retryImageWorker();
        $this->travel(3)->minutes();
    }
    expect(DB::table('jobs')->count())->toBe(0)->and($p->images()->count())->toBe(0)
        ->and($run->fresh()->failed_images)->toBe(1)->and($retry->inspect($run)['items'][0]['rounds'])->toBe(1);
    $tasks = $run->logs()->whereNotNull('context->image_task->retry_of_log_id')->get();
    expect($tasks)->toHaveCount(1)->and($tasks[0]->context['image_task']['attempts'])->toBe(3)
        ->and($tasks[0]->context['image_task']['result'])->toBe('failed');
})->with(['cURL connection timed out', '429 rate limited']);

test('pause and cancel keep ordinary long queued jobs from downloading', function (string $state): void {
    [$run, $p] = retryImageFixture();
    $run->update(['status' => $state === 'pause' ? ImportRunStatus::Paused : ImportRunStatus::Canceled]);
    $job = new DownloadProductImageJob($p->id, 'https://images.example.test/not-run.png', $run->id);
    Queue::connection('database')->push($job, '', 'imports-images');
    retryImageWorker();
    expect($p->images()->count())->toBe(0);
    Http::assertNothingSent();
})->with(['pause', 'cancel']);

test('a worker timeout records one failed receipt without consuming a different lease', function (): void {
    [$run, $p] = retryImageFixture();
    $retry = app(ImportImageRetry::class);
    $retry->apply($run, $retry->inspect($run)['confirmation']);
    $delivery = Queue::connection('database')->pop('imports-images');
    $payload = $delivery->payload();
    $job = unserialize($payload['data']['command']);
    $job->setJob($delivery);
    app(ImportImageTasks::class)->start($job, 'product');
    $job->failed(new TimeoutExceededException('420 second timeout'));
    $delivery->delete();
    $count = $run->logs()->where('context->retry_of_log_id', $job->retryOfLogId)->count();
    $job->failed(new RuntimeException('duplicate failed callback'));
    expect($run->logs()->where('context->retry_of_log_id', $job->retryOfLogId)->count())->toBe($count)->and($count)->toBe(1);
});

test('checksum deduplication never rewrites the saved source URL or manual main image', function (): void {
    [$run, $p, $job] = retryImageFixture();
    retryImageNetwork();
    $saved = app(ImportImageDownloader::class)->download($p, 'https://images.example.test/old-source.png');
    $before = $saved->fresh()->getRawOriginal();
    $retry = app(ImportImageRetry::class);
    $retry->apply($run, $retry->inspect($run)['confirmation']);
    retryImageWorker();
    expect($p->images()->count())->toBe(1)->and($saved->fresh()->getRawOriginal())->toBe($before);
    Storage::disk('public')->assertExists($saved->path);
    expect($retry->inspect($run)['states'])->toBe(['already_retried_successfully' => 1]);
});

test('late manual gallery or ownership changes prevent queued retries from writing', function (string $change): void {
    [$run, $p] = retryImageFixture();
    $retry = app(ImportImageRetry::class);
    $retry->apply($run, $retry->inspect($run)['confirmation']);
    if ($change === 'owner') {
        DB::table('products')->where('id', $p->id)->update(['last_import_run_id' => null]);
    } else {
        Storage::disk('public')->put('late.png', test_image_binary('png'));
        ProductImage::factory()->create(['product_id' => $p->id, 'path' => 'late.png', 'source_type' => 'manual', 'is_main' => true]);
    }
    $before = $p->images()->get()->map->getRawOriginal()->all();
    retryImageNetwork();
    retryImageWorker();
    expect($p->images()->get()->map->getRawOriginal()->all())->toBe($before);
    Http::assertNothingSent();
})->with(['owner', 'gallery']);

test('a bounded batch can append separate proven failed sources for the same product', function (): void {
    [$run, $p] = retryImageFixture();
    $run->update(['status' => ImportRunStatus::ProcessingImages]);
    $url = 'https://images.example.test/second.png';
    app(ImportImageTasks::class)->enqueue($run, 'product', $p->id, $url);
    app(ImportImageTasks::class)->complete(new DownloadProductImageJob($p->id, $url, $run->id), 'product', false, ['error' => '429']);
    $retry = app(ImportImageRetry::class);
    expect($retry->apply($run, $retry->inspect($run)['confirmation'])['queued'])->toBe(2);
    retryImageNetwork();
    retryImageWorker();
    retryImageWorker();
    // Equal fixture pixels deduplicate, but both retry receipts prove successful processing.
    expect($p->images()->count())->toBe(1)->and($retry->inspect($run)['states'])->toBe(['already_retried_successfully' => 2]);
});

test('failed retry chains require a new confirmation and stop at the manual round limit', function (): void {
    [$run] = retryImageFixture();
    $retry = app(ImportImageRetry::class);
    for ($round = 0; $round < ImportImageRetry::MAX_ROUNDS; $round++) {
        $plan = $retry->inspect($run);
        $retry->apply($run, $plan['confirmation']);
        $delivery = Queue::connection('database')->pop('imports-images');
        $job = unserialize($delivery->payload()['data']['command']);
        $job->failed(new RuntimeException('network failure'));
        $delivery->delete();
    }
    expect($retry->inspect($run)['states'])->toBe(['retry_limit_reached' => 1]);
});

function shiftedImageWorkbook(string $name, bool $gaps): string
{
    $path = Storage::disk('local')->path($name);
    $writer = new Writer;
    $writer->openToFile($path);
    $headers = ['', '', '', '', '', '', 'Порог', 'Порог', 'Арка', 'Арка', 'Пенка', '', '', '', ''];
    $fields = ['Фото', 'Марка', 'Модель', 'Поколение', 'Годы выпуска', 'Кузов', 'Стандартный', 'Увеличенный', 'Задняя', 'Передняя', 'Задней двери', 'Платформа', 'Рестайлинг', 'Барабан', 'Ссылка на фото детали автомобиля'];
    $data = ['https://images.example.test/car.png', 'Ford', 'Maverick', '1', '2000-2005', '3 двери', 1, 1, 1, 1, 1, 'P1', 'до рестайлинга', 1, 'https://disk.yandex.ru/d/reference-folder'];
    foreach ([$headers, $fields, $data] as $row) {
        if ($gaps) {
            array_splice($row, 8, 0, ['', '', '']);
        }
        $writer->addRow(Row::fromValues($row));
    }
    $writer->close();

    return $path;
}

function imageWorkbookMeaning(string $path): array
{
    $reader = app(SpreadsheetReader::class);
    $headers = $reader->readMergedDetailHeaders($path);
    $paths = [];
    foreach ($headers as $index => $header) {
        $paths[$index] = app(ImportPartTypeResolver::class)->structuralPath($header);
    }
    $rows = [];
    foreach ($reader->catalogRows($path) as $entry) {
        if ($entry['row'] === null) {
            $rows[] = [$entry['number'], $entry['reason']];

            continue;
        }
        $row = $entry['row'];
        $details = [];
        foreach ($paths as $index => $type) {
            $details[$type] = $row['_details'][$index] ?? null;
        }
        $rows[] = ['row' => $entry['number'], 'vehicle' => array_slice($row, 0, 6), 'photos' => $row['_photo_urls'],
            'platform' => $row['_platform'], 'restyling' => $row['_restyling'], 'details' => $details];
    }

    return ['types' => array_values($paths), 'rows' => $rows];
}

test('deleting empty I to K preserves semantic vehicle detail and image inputs by named headers', function (): void {
    $old = imageWorkbookMeaning(shiftedImageWorkbook('old.xlsx', true));
    $new = imageWorkbookMeaning(shiftedImageWorkbook('new.xlsx', false));
    expect($new)->toBe($old)->and($new['rows'][0]['photos'])->toBe(['https://images.example.test/car.png'])
        ->and(implode(' ', $new['types']))->not->toContain('ssylka')->and($new['rows'][0]['platform'])->toBe('P1');
});

test('actual renamed workbook matches the completed import source after header-based shifting', function (): void {
    $old = '/tmp/dvashop-images-old.xlsx';
    $new = '/tmp/dvashop-images-base-auto.xlsx';
    if (! is_file($old) || ! is_file($new)) {
        $this->markTestSkipped('Real source fixtures are absent; synthetic shift regression still runs.');
    }
    expect(hash_file('sha256', $old))->toBe('454880aa496b4289318e43d386ff9d5792775784ccf80e334c11bdb015b228df');
    expect(hash_file('sha256', $new))->toBe('42d5748dad528c4632ebbbc81befeeeb3cc3aa8ee053b8953a76b8742190e4fb');
    expect(imageWorkbookMeaning($new))->toBe(imageWorkbookMeaning($old));
    $readCells = function (string $path, bool $removeGaps): array {
        $reader = new Reader;
        $reader->open($path);
        $sheets = [];
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $rows = [];
                foreach ($sheet->getRowIterator() as $row) {
                    $cells = array_map(fn ($cell) => $cell->getValue(), $row->getCells());
                    if ($removeGaps) {
                        expect(array_filter(array_slice($cells, 8, 3), fn ($v) => $v !== null && $v !== ''))->toBe([]);
                        array_splice($cells, 8, 3);
                    }
                    while ($cells !== [] && in_array(end($cells), [null, ''], true)) {
                        array_pop($cells);
                    }
                    $rows[] = $cells;
                }
                $sheets[] = $rows;
            }
        } finally {
            $reader->close();
        }

        return $sheets;
    };
    expect($readCells($new, false))->toEqual($readCells($old, true));
});

test('old serialized expired deadlines fail once before download while fresh retries have no deadline', function (): void {
    [$run, $p] = retryImageFixture();
    $run->update(['status' => ImportRunStatus::ProcessingImages]);
    $url = 'https://images.example.test/expired.png';
    app(ImportImageTasks::class)->enqueue($run, 'product', $p->id, $url);
    Queue::connection('database')->push(new DownloadProductImageJob($p->id, $url, $run->id), '', 'imports-images');
    $record = DB::table('jobs')->first();
    $payload = json_decode($record->payload, true);
    $payload['retryUntil'] = now()->subHour()->timestamp;
    DB::table('jobs')->where('id', $record->id)->update(['payload' => json_encode($payload)]);
    expect(fn () => retryImageWorker())->toThrow(MaxAttemptsExceededException::class);
    expect($run->fresh()->failed_images)->toBe(2)->and($p->images()->count())->toBe(0);
    Http::assertNothingSent();
    $retry = app(ImportImageRetry::class);
    $retry->apply($run, $retry->inspect($run)['confirmation']);
    foreach (DB::table('jobs')->get() as $job) {
        expect(json_decode($job->payload, true)['retryUntil'])->toBeNull();
    }
});

test('protected products and virtual default image disks are handled without generating placeholders', function (): void {
    [$run, $p] = retryImageFixture();
    DB::table('product_images')->insert(['product_id' => $p->id, 'disk' => 'public_default', 'path' => 'img/products_default/missing.png', 'source_type' => 'default', 'is_default' => true, 'is_main' => true, 'is_visible' => true, 'position' => 0]);
    $retry = app(ImportImageRetry::class);
    $before = Storage::disk('public')->allFiles();
    expect($retry->inspect($run)['states'])->toBe(['eligible' => 1])->and(Storage::disk('public')->allFiles())->toBe($before);
    DB::transaction(fn () => app(CatalogImportProtections::class)->persist($run->id, [$p->id => 'fixture'], 2, str_repeat('a', 64)));
    expect($retry->inspect($run)['states'])->toBe(['protected_target' => 1]);
});

test('real vehicle verification rejects inconclusive pixels rather than adopting a foreign photo', function (): void {
    config(['vehicle_images.verifier_url' => null]);
    [$run, $g] = retryImageFixture('vehicle');
    $retry = app(ImportImageRetry::class);
    $retry->apply($run, $retry->inspect($run)['confirmation']);
    $im = imagecreatetruecolor(640, 360);
    for ($x = 0; $x < 640; $x++) {
        $n = (int) ($x / 80) * 30;
        imageline($im, $x, 0, $x, 359, ($n << 16) | ($n << 8) | $n);
    }
    ob_start();
    imagepng($im);
    $bytes = ob_get_clean();
    imagedestroy($im);
    expect(app(VehicleImageQuality::class)->assess($g, $bytes)['state'])->toBe('unverified');
    retryImageNetwork($bytes);
    for ($i = 0; $i < 3; $i++) {
        retryImageWorker();
        $this->travel(3)->minutes();
    }
    expect($g->fresh()->image)->toBeNull()->and($retry->inspect($run)['items'][0]['reason'])->toBe('inconclusive_light_checks');
});

test('queued retry is bound to its failed receipt and completed run state', function (string $change): void {
    [$run, $p] = retryImageFixture();
    $retry = app(ImportImageRetry::class);
    $retry->apply($run, $retry->inspect($run)['confirmation']);
    if ($change === 'receipt') {
        $receipt = $run->logs()->where('context->result', 'failed')->firstOrFail();
        $context = $receipt->context;
        $context['result'] = 'saved';
        $receipt->update(['context' => $context]);
    } else {
        $run->update(['status' => ImportRunStatus::Canceled]);
    }
    retryImageNetwork();
    retryImageWorker();
    expect($p->images()->count())->toBe(0);
    Http::assertNothingSent();
})->with(['receipt', 'run_state']);

test('kind filtering is confirmation bound and conflicting queues block apply', function (): void {
    [$run, $g] = retryImageFixture('vehicle');
    $retry = app(ImportImageRetry::class);
    $productPlan = $retry->inspect($run, 'product');
    expect($productPlan['states'])->toBe(['excluded_by_kind' => 1]);
    expect(fn () => $retry->apply($run, $productPlan['confirmation']))->toThrow(RuntimeException::class);
    $plan = $retry->inspect($run);
    Queue::connection('database')->push(new DownloadVehicleGenerationImageJob($g->id, 'https://images.example.test/foreign.png', $run->id), '', 'imports-images');
    expect(fn () => $retry->apply($run, $plan['confirmation']))->toThrow(RuntimeException::class);
    expect(DB::table('jobs')->count())->toBe(1);
});

test('vehicle failure receipts retain verification outcomes and bounded nested network causes', function (): void {
    $network = new RuntimeException('cURL connection timed out');
    $failure = new VehicleImageNotFound('Источник не дал подтверждённой фотографии автомобиля.', previous: $network, outcome: 'absent');
    $details = app(ImportImageTasks::class)->failure($failure);
    expect($details['outcome'])->toBe('absent')->and($details['causes'][0]['message'])->toContain('cURL')
        ->and($details['error_class'])->toBe(VehicleImageNotFound::class);
});

test('a timeout after saving part of a retry series retains the remaining approved manifest', function (): void {
    [$run, $p] = retryImageFixture(details: ['failed_sources' => [
        ['url' => 'https://images.example.test/one.png', 'error' => '429'],
        ['url' => 'https://images.example.test/two.png', 'error' => '429'],
    ]]);
    $retry = app(ImportImageRetry::class);
    $retry->apply($run, $retry->inspect($run)['confirmation']);
    $delivery = Queue::connection('database')->pop('imports-images');
    $job = unserialize($delivery->payload()['data']['command']);
    $job->setJob($delivery);
    app(ImportImageTasks::class)->start($job, 'product');
    retryImageNetwork();
    app(ImportImageDownloader::class)->download($p, $job->retrySourceUrls[0], true, $job);
    $before = $p->images()->get()->map->getRawOriginal()->all();
    $job->failed(new TimeoutExceededException('420 second timeout'));
    $delivery->delete();
    $next = $retry->inspect($run);
    expect($next['items'][0]['urls'])->toBe(['https://images.example.test/two.png'])
        ->and($p->images()->get()->map->getRawOriginal()->all())->toBe($before)
        ->and($p->images()->count())->toBe(1)
        ->and($p->mainImage()->firstOrFail()->is_visible)->toBeTrue();
});

test('failure classification uses error evidence instead of numeric vehicle IDs or URLs', function (bool $actualRateLimit): void {
    [$run] = retryImageFixture('vehicle', ['error' => 'Источник не дал подтверждённой фотографии автомобиля.',
        'failed_sources' => [['url' => 'https://images.example.test/429-vehicle.png', 'error' => $actualRateLimit ? 'HTTP 429' : 'Источник не дал подтверждённой фотографии автомобиля.']]]);
    $plan = app(ImportImageRetry::class)->inspect($run);
    expect($plan['items'][0]['reason'])->toBe($actualRateLimit ? 'rate_limited' : 'no_verified_vehicle_image');
})->with([false, true]);

test('serialized retry middleware refuses an old cached worker before any downloader can run', function (): void {
    $guard = new VerifyImageRetryWorker;
    expect(fn () => $guard->handle(new stdClass, fn () => throw new LogicException('Must never download')))
        ->toThrow(RuntimeException::class, 'старый код');
    [$run] = retryImageFixture();
    $retry = app(ImportImageRetry::class);
    $retry->apply($run, $retry->inspect($run)['confirmation']);
    $payload = json_decode(DB::table('jobs')->first()->payload, true);
    $job = unserialize($payload['data']['command']);
    expect($job->middleware[0])->toBeInstanceOf(VerifyImageRetryWorker::class)
        ->and($guard->handle($job, fn () => 'compatible'))->toBe('compatible');
});

test('expired original tasks retain failed series members in the previous attempt journal', function (): void {
    [$run, $p, $original] = retryImageFixture(details: ['attempts_exhausted' => true]);
    $tasks = app(ImportImageTasks::class);
    $log = $tasks->task($run, $tasks->spec($original, 'product')['key']);
    $tasks->updateTask($log, $log->context['image_task'], ['last_error' => ['saved_urls' => [$original->url],
        'failed_sources' => [['url' => 'https://images.example.test/remaining.png', 'error' => 'HTTP 429']]]]);
    Storage::disk('public')->put('original.png', test_image_binary('png'));
    ProductImage::factory()->create(['product_id' => $p->id, 'source_type' => 'import', 'path' => 'original.png', 'source_url' => $original->url]);
    $plan = app(ImportImageRetry::class)->inspect($run);
    expect($plan['items'][0]['source_evidence'])->toBe('recorded_attempt_failed_sources')
        ->and($plan['items'][0]['urls'])->toBe(['https://images.example.test/remaining.png'])
        ->and($plan['states'])->toBe(['eligible' => 1]);
});

test('incomplete or invalid journal evidence blocks confirmed retries', function (string $damage): void {
    [$run, $product, $job] = retryImageFixture();
    $tasks = app(ImportImageTasks::class);
    $receipt = $run->logs()->whereNotNull('context->image_task_result_key')->firstOrFail();
    if ($damage === 'missing_receipt') {
        $receipt->delete();
    } elseif ($damage === 'invalid_result') {
        $context = $receipt->context;
        $context['result'] = 'unknown';
        $receipt->update(['context' => $context]);
    } else {
        $job->retryOfLogId = $receipt->id + 100000;
        $tasks->journal($run, $tasks->spec($job, 'product'));
    }
    $retry = app(ImportImageRetry::class);
    $plan = $retry->inspect($run);
    expect($plan['conflicts'])->not->toBeEmpty();
    expect(fn () => $retry->apply($run, $plan['confirmation']))->toThrow(RuntimeException::class);
    expect(DB::table('jobs')->count())->toBe(0)->and($product->images()->count())->toBe(0);
    Http::assertNothingSent();
})->with(['missing_receipt', 'invalid_result', 'orphan_retry']);

test('confirmed retry siblings preserve guards while real photos replace the default cover', function (): void {
    [$run, $product] = retryImageFixture();
    $product->update(['part_type_id' => PartType::factory()->create(['default_image_key' => 'porog'])->id]);
    $default = app(ProductGalleryService::class)->ensureDefaultImage($product->refresh());
    $run->update(['status' => ImportRunStatus::ProcessingImages]);
    $secondUrl = 'https://images.example.test/second.png';
    app(ImportImageTasks::class)->enqueue($run, 'product', $product->id, $secondUrl);
    app(ImportImageTasks::class)->complete(new DownloadProductImageJob($product->id, $secondUrl, $run->id), 'product', false, ['error' => '429']);
    $retry = app(ImportImageRetry::class);
    expect($retry->apply($run, $retry->inspect($run)['confirmation'])['queued'])->toBe(2);
    retryImageNetwork();
    retryImageWorker();
    retryImageWorker();
    expect($retry->inspect($run)['states'])->toBe(['already_retried_successfully' => 2])
        ->and($default->refresh()->is_visible)->toBeFalse()->and($default->is_main)->toBeFalse()
        ->and($product->visibleImages()->count())->toBe(1)
        ->and($product->images()->where('is_main', true)->count())->toBe(1)
        ->and($product->mainImage()->first()->source_type)->toBe(ProductImage::SOURCE_IMPORT);
});

test('rejected retries never reconcile late admin defaults or protected galleries', function (string $change): void {
    [$run, $product] = retryImageFixture();
    $product->update(['part_type_id' => PartType::factory()->create(['default_image_key' => 'porog'])->id]);
    $gallery = app(ProductGalleryService::class);
    $gallery->ensureDefaultImage($product->refresh());
    retryImageNetwork();
    app(ImportImageDownloader::class)->download($product, 'https://images.example.test/existing.png');
    $retry = app(ImportImageRetry::class);
    $retry->apply($run, $retry->inspect($run)['confirmation']);
    if ($change === 'admin_default') {
        $gallery->makeDefaultMain($product);
    } else {
        DB::transaction(fn () => app(CatalogImportProtections::class)->persist($run->id, [$product->id => 'fixture'], 2, str_repeat('a', 64)));
    }
    $before = $product->images()->get()->map->getRawOriginal()->all();
    Http::fake();
    for ($i = 0; $i < 3; $i++) {
        retryImageWorker();
        $this->travel(3)->minutes();
    }
    expect($product->images()->get()->map->getRawOriginal()->all())->toBe($before);
    Http::assertNothingSent();
})->with(['admin_default', 'protection']);

test('each saved visible retry photo immediately hides every default while sibling guards remain valid', function (): void {
    [$run, $product] = retryImageFixture();
    $product->update(['part_type_id' => PartType::factory()->create(['default_image_key' => 'porog'])->id]);
    $gallery = app(ProductGalleryService::class);
    $default = $gallery->ensureDefaultImage($product->refresh());
    $run->update(['status' => ImportRunStatus::ProcessingImages]);
    $secondUrl = 'https://images.example.test/second.png';
    app(ImportImageTasks::class)->enqueue($run, 'product', $product->id, $secondUrl);
    app(ImportImageTasks::class)->complete(new DownloadProductImageJob($product->id, $secondUrl, $run->id), 'product', false, ['error' => '429']);
    $retry = app(ImportImageRetry::class);
    expect($retry->apply($run, $retry->inspect($run)['confirmation'])['queued'])->toBe(2);
    retryImageNetwork();
    retryImageWorker();
    expect($product->visibleImages()->where('source_type', ProductImage::SOURCE_IMPORT)->count())->toBe(1)
        ->and($default->refresh()->is_visible)->toBeFalse()->and($default->is_main)->toBeFalse();
    retryImageWorker();
    expect($retry->inspect($run)['states'])->toBe(['already_retried_successfully' => 2]);
});

test('retry normalization never authorizes unrelated metadata file or confirmation changes', function (string $change): void {
    [$run, $product] = retryImageFixture();
    $product->update(['part_type_id' => PartType::factory()->create(['default_image_key' => 'porog'])->id]);
    app(ProductGalleryService::class)->ensureDefaultImage($product->refresh());
    $path = 'uploads/products/'.$product->id.'/original.webp';
    $bytes = test_image_binary('webp');
    Storage::disk('public')->put($path, $bytes);
    $original = ProductImage::factory()->forProduct($product)->create([
        'path' => $path, 'mime' => 'image/webp', 'checksum' => hash('sha256', $bytes),
        'source_type' => ProductImage::SOURCE_IMPORT, 'is_main' => false, 'is_visible' => true, 'position' => 0,
    ]);
    $run->update(['status' => ImportRunStatus::ProcessingImages]);
    $url = 'https://images.example.test/second.png';
    app(ImportImageTasks::class)->enqueue($run, 'product', $product->id, $url);
    app(ImportImageTasks::class)->complete(new DownloadProductImageJob($product->id, $url, $run->id), 'product', false, ['error' => '429']);
    $retry = app(ImportImageRetry::class);
    $retry->apply($run, $retry->inspect($run)['confirmation']);
    retryImageNetwork();
    retryImageWorker();
    expect($original->refresh()->is_main)->toBeTrue();
    $payload = json_decode(DB::table('jobs')->first()->payload, true);
    $next = unserialize($payload['data']['command']);
    $retry->assertTarget($next, 'product'); // The automatic flag transition is allowed.
    if ($change === 'seal') {
        $next->retryGuard['seal'] = str_repeat('0', 64);
    } elseif ($change === 'bytes') {
        Storage::disk('public')->put($path, 'changed bytes');
    } else {
        $value = match ($change) {
            'position' => 999, 'checksum' => str_repeat('0', 64),
            'is_main', 'is_visible' => false,
            default => 'changed',
        };
        DB::table('product_images')->where('id', $original->id)->update([$change => $value]);
    }
    expect(fn () => $retry->assertTarget($next, 'product'))->toThrow(RuntimeException::class);
})->with(['alt', 'position', 'source_url', 'path', 'checksum', 'bytes', 'is_main', 'is_visible', 'seal']);

test('three distinct photos in one confirmed retry retain every guard and hide the default immediately', function (): void {
    $urls = ['https://images.example.test/one.png', 'https://images.example.test/two.png', 'https://images.example.test/three.png'];
    [$run, $product] = retryImageFixture(details: ['failed_sources' => array_map(fn ($url) => ['url' => $url, 'error' => '429'], $urls)]);
    $product->update(['part_type_id' => PartType::factory()->create(['default_image_key' => 'porog'])->id]);
    $default = app(ProductGalleryService::class)->ensureDefaultImage($product->refresh());
    $retry = app(ImportImageRetry::class);
    $retry->apply($run, $retry->inspect($run)['confirmation']);
    $media = Mockery::mock(ImageDownloadService::class, [app(ImageProcessingService::class)])
        ->makePartial()->shouldAllowMockingProtectedMethods();
    $media->shouldReceive('resolveImageHost')->andReturn(['8.8.8.8']);
    app()->instance(ImageDownloadService::class, $media);
    $requests = 0;
    Http::fake(function () use (&$requests, $default, $product) {
        if ($requests > 0) {
            expect($default->refresh()->is_visible)->toBeFalse()->and($default->is_main)->toBeFalse()
                ->and($product->visibleImages()->count())->toBe($requests);
        }
        $pixels = imagecreatetruecolor(64, 48);
        imagefill($pixels, 0, 0, imagecolorallocate($pixels, 20 + $requests * 70, 80, 40));
        ob_start();
        imagepng($pixels);
        $bytes = ob_get_clean();
        imagedestroy($pixels);
        $requests++;

        return Http::response($bytes, 200, ['Content-Type' => 'image/png']);
    });
    retryImageWorker();
    expect($retry->inspect($run)['states'])->toBe(['already_retried_successfully' => 1])
        ->and($product->visibleImages()->count())->toBe(3)
        ->and($product->images()->where('is_main', true)->count())->toBe(1)
        ->and($default->refresh()->is_visible)->toBeFalse()->and($default->is_main)->toBeFalse();
    Http::assertSentCount(3);
});
