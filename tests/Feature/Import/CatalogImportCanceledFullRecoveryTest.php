<?php

use App\Enums\ImportRunStatus;
use App\Enums\ProductStatus;
use App\Filament\Pages\CatalogImportPage;
use App\Jobs\CatalogImportChunkJob;
use App\Jobs\CatalogImportFullRecoveryJob;
use App\Jobs\CatalogImportPreviewJob;
use App\Jobs\CatalogImportStartJob;
use App\Jobs\DownloadProductImageJob;
use App\Jobs\Middleware\VerifyRecoveredCatalogWorker;
use App\Models\CatalogImportPreview;
use App\Models\ImportLog;
use App\Models\ImportRun;
use App\Models\PartType;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use App\Services\Catalog\CatalogImportProtections;
use App\Services\Import\CatalogImportCanceledFullRecovery;
use App\Services\Import\CatalogImportIdentity;
use App\Services\Import\CatalogImportPreviewService;
use App\Services\Import\ImportImageTasks;
use App\Services\Import\ImportRowProcessor;
use App\Services\ImportStatusService;
use App\Services\Media\ImageDownloadService;
use App\Services\Media\ImageProcessingService;
use App\Services\SpreadsheetReader;
use Database\Seeders\ProductCatalogSeeder;
use Database\Seeders\ProductOptionSeeder;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\IsolatedCatalogMySql;

/** One owned MySQL schema per process; retain additive migrations, reset only its fixture rows. */
function &recoveryMySqlState(): array
{
    static $state = [];

    return $state;
}

// Deliberately no RefreshDatabase/DatabaseMigrations: never invoke migrate:fresh.
// Every application has its own new SQLite :memory: PDO and runs additive migrations only.
beforeEach(function (): void {
    expect(app()->environment())->toBe('testing');
    if (config('database.default') === 'mysql') {
        $cfg = config('database.connections.mysql');
        IsolatedCatalogMySql::assert(app()->environment(), $cfg);
        config(['database.connections.recovery_admin' => array_replace($cfg, ['database' => 'mysql'])]);
        $state = &recoveryMySqlState();
        if (! isset($state['database'])) {
            $state['database'] = 'dvashop_recovery_test_'.bin2hex(random_bytes(6));
            $admin = DB::connection('recovery_admin');
            $admin->statement('CREATE DATABASE `'.$state['database'].'`');
            $ownedDatabase = $state['database'];
            $cleanupPdo = $admin->getPdo();
            register_shutdown_function(fn () => $cleanupPdo->exec('DROP DATABASE IF EXISTS `'.$ownedDatabase.'`'));
        }
        $this->recoveryDatabase = $state['database'];
        config(['database.connections.mysql.database' => $this->recoveryDatabase]);
        DB::purge('mysql');
    } else {
        expect(DB::getDriverName())->toBe('sqlite')->and(DB::connection()->getDatabaseName())->toBe(':memory:');
    }
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    if (isset($this->recoveryDatabase)) {
        $state = &recoveryMySqlState();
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
    if (isset($this->recoveryDatabase)) {
        $state = &recoveryMySqlState();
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

function canceledFullFixture(bool $inflight = true, int $vehicles = 4, int $chunkSize = 2, bool $overlapping = false): ImportRun
{
    test()->travelTo(now()->subHour());
    PartType::factory()->create(['title' => 'Recovery panel', 'parent_id' => null]);
    $csv = Storage::disk('local')->path('recovery.csv');
    file_put_contents($csv, "Название,Профиль,Положение,Материал,Толщина металла,Цена\nRecovery panel,-,Левый,ХКС,1 мм,125\n");
    $xlsx = Storage::disk('local')->path('recovery.xlsx');
    $writer = new Writer;
    $writer->openToFile($xlsx);
    $writer->addRow(Row::fromValues(['', '', '', '', '', '', 'Recovery panel']));
    $writer->addRow(Row::fromValues(['Фото', 'Марка', 'Модель', 'Поколение', 'Годы', 'Кузов', 'Recovery panel']));
    for ($i = 1; $i <= $vehicles; $i++) {
        $writer->addRow(Row::fromValues($overlapping && $i <= 2
            ? ['', 'Ford', 'Maverick', (string) $i, '2001-2005', 'Body', 1]
            : ['', 'Recovery make', 'Model '.$i, 'First', '2001-2005', 'Body', 1]));
    }
    $writer->close();
    $run = ImportRun::factory()->create(['type' => 'catalog', 'import_mode' => 'full', 'chunk_size' => $chunkSize,
        'stored_path' => basename($xlsx), 'file_hash' => hash_file('sha256', $xlsx),
        'configuration_path' => basename($csv), 'configuration_hash' => hash_file('sha256', $csv)]);

    return initializeCanceledFull($run, $inflight);
}

function initializeCanceledFull(ImportRun $run, bool $inflight = true): ImportRun
{
    $preview = app(CatalogImportPreviewService::class);
    $p = $preview->request($run);
    app()->call([new CatalogImportPreviewJob($p->id, $p->revision), 'handle']);
    $choices = array_fill_keys(array_column($preview->report($p->fresh())['new_vehicle_identities'], 'key'), 'approve');
    $preview->saveDecisions($run, $choices);
    $p = $preview->request($run, true);
    app()->call([new CatalogImportPreviewJob($p->id, $p->revision), 'handle']);
    $preview->confirm($run, test()->admin, $p->fresh()->summary['confirmation']);
    app()->call([new CatalogImportPreviewJob($p->id, $p->revision, true), 'handle']);
    app()->call([new CatalogImportStartJob($run->id), 'handle']);
    $run->refresh();
    expect($run->initialized_at)->not->toBeNull()->and($run->status)->toBe(ImportRunStatus::RunningRows);
    $rows = app(SpreadsheetReader::class)->readPreparedChunk($run->prepared_rows, 0, $inflight ? 2 : 1);
    foreach ($rows as $i => $row) {
        DB::transaction(fn () => app(ImportRowProcessor::class)->process($run, $row, $run->detail_columns, $row['_row_number']));
        if ($i === 0) {
            app(ImportStatusService::class)->updateRowsProgress($run, 1);
        }
    }
    app(ImportStatusService::class)->cancel($run);
    DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'imports',
        'payload' => json_encode(['displayName' => CatalogImportChunkJob::class, 'data' => ['command' => serialize(new CatalogImportChunkJob($run->id))]]),
        'exception' => 'Illuminate\\Queue\\TimeoutExceededException: CatalogImportChunkJob exceeded 600 seconds', 'failed_at' => now()->toDateTimeString()]);
    test()->travelBack();

    return $run->fresh();
}

function recoveryProductState(): array
{
    return Product::orderBy('id')->with('variants', 'fitments', 'images')->get()->map(fn ($p) => [
        $p->only(['id', 'import_key', 'title', 'status', 'price', 'import_price_override', 'publication_override']),
        $p->variants->map->only(['id', 'product_id', 'price', 'old_price', 'options', 'catalog_configuration_id', 'import_price_override'])->all(),
        $p->fitments->map->only(['id', 'product_id', 'vehicle_generation_id', 'note', 'is_primary'])->all(),
        $p->images->map->getRawOriginal()->all(),
    ])->all();
}

function queuedRecoveryChunk(): CatalogImportChunkJob
{
    $job = Queue::connection('database')->pop('imports');
    expect($job)->not->toBeNull();
    $payload = $job->payload();
    $chunk = unserialize($payload['data']['command'], ['allowed_classes' => [CatalogImportChunkJob::class, VerifyRecoveredCatalogWorker::class]]);
    $job->delete(); // Consume only this isolated test delivery, never clear a queue.

    return $chunk;
}

test('recovery commits once queues after commit and replays the saved offset without replacing products', function (): void {
    $run = canceledFullFixture();
    $before = recoveryProductState();
    $history = DB::table('failed_jobs')->get()->toJson();
    $service = app(CatalogImportCanceledFullRecovery::class);
    DB::beginTransaction();
    expect($service->recover($run->id, $this->admin))->toBeTrue();
    expect(DB::table('jobs')->count())->toBe(0);
    DB::commit();
    expect($run->fresh()->status)->toBe(ImportRunStatus::RunningRows)
        ->and($run->fresh()->current_row)->toBe(1)->and($run->fresh()->processed_rows)->toBe(1)
        ->and(DB::table('jobs')->where('queue', 'imports')->count())->toBe(1)
        ->and(recoveryProductState())->toBe($before);
    expect($service->recover($run->id, $this->admin))->toBeFalse();
    expect(DB::table('jobs')->count())->toBe(1);
    $chunk = queuedRecoveryChunk();
    expect($chunk->expectedCursor)->toBe(1)->and($chunk->recoveryToken)->toBeString();
    app()->call([$chunk, 'handle']);
    expect($run->fresh()->current_row)->toBe(3)->and(Product::count())->toBe(3);
    $afterFirst = recoveryProductState();
    app()->call([$chunk, 'handle']); // Duplicate delivery of a completed window.
    app()->call([new CatalogImportChunkJob($run->id), 'handle']); // Retrying an old failed payload is inert.
    expect($run->fresh()->current_row)->toBe(3)->and(recoveryProductState())->toBe($afterFirst);
    Bus::assertDispatched(CatalogImportChunkJob::class, fn ($job) => $job->expectedCursor === 3 && $job->recoveryToken === $chunk->recoveryToken);
    app()->call([new CatalogImportChunkJob($run->id, 3, $chunk->recoveryToken), 'handle']);
    $published = $before;
    foreach ($published as &$state) {
        $state[0]['status'] = ProductStatus::Active;
    }
    unset($state);
    expect($run->fresh()->status)->toBe(ImportRunStatus::Done)->and(Product::count())->toBe(4)
        ->and($run->fresh()->created_products)->toBe(4)
        ->and(array_slice(recoveryProductState(), 0, 2))->toBe($published)
        ->and(DB::table('failed_jobs')->get()->toJson())->toBe($history);
});

test('invalid recovery evidence refuses atomically with a specific diagnosis', function (string $change, string $message): void {
    $run = canceledFullFixture();
    if ($change === 'excel') {
        file_put_contents(Storage::disk('local')->path($run->stored_path), 'changed', FILE_APPEND);
    }
    if ($change === 'csv') {
        file_put_contents(Storage::disk('local')->path($run->configuration_path), 'changed', FILE_APPEND);
    }
    if ($change === 'scope') {
        $p = $run->prepared_rows;
        $p['full_scope']['rows'] = [];
        $run->update(['prepared_rows' => $p]);
    }
    if ($change === 'prepared') {
        file_put_contents($run->prepared_rows['path'], "{}\n");
    }
    if ($change === 'cursor') {
        $run->update(['processed_rows' => 0]);
    }
    if ($change === 'mode') {
        $run->update(['import_mode' => 'partial']);
    }
    if ($change === 'state') {
        $run->update(['status' => ImportRunStatus::Failed]);
    }
    if ($change === 'conflict') {
        ImportRun::factory()->create(['status' => ImportRunStatus::Paused]);
    }
    if ($change === 'product') {
        DB::table('products')->where('id', Product::first()->id)->update(['import_key' => 'foreign:key']);
    }
    if ($change === 'confirmation') {
        $run->forceFill(['configuration_confirmed_hash' => str_repeat('a', 64)])->save();
    }
    if ($change === 'timeout') {
        DB::table('failed_jobs')->update(['exception' => 'Other failure']);
    }
    if ($change === 'lease') {
        $run->update(['finished_at' => now()]);
    }
    if ($change === 'matrix') {
        DB::table('catalog_configurations')->update(['price' => 126]);
    }
    if ($change === 'bindings') {
        DB::table('catalog_import_type_bindings')->insert(['source' => 'catalog', 'label' => 'Changed',
            'label_key' => hash('sha256', 'changed'), 'part_type_id' => PartType::where('full_slug', 'recovery-panel')->firstOrFail()->id,
            'approved_by' => $this->admin->id, 'approved_at' => now()]);
    }
    if ($change === 'snapshot') {
        DB::table('catalog_import_snapshot_items')->where('id', DB::table('catalog_import_snapshot_items')->min('id'))->delete();
    }
    if ($change === 'variant') {
        DB::table('product_variants')->where('id', DB::table('product_variants')->min('id'))->delete();
    }
    if ($change === 'generation') {
        DB::table('vehicle_generations')->update(['deleted_at' => now()]);
    }
    if ($change === 'headers') {
        $headers = $run->detail_columns;
        $headers[array_key_first($headers)]['part_type_id'] = 99999;
        $run->update(['detail_columns' => $headers]);
    }
    if ($change === 'report') {
        $p = CatalogImportPreview::where('import_run_id', $run->id)->firstOrFail();
        file_put_contents(Storage::disk('local')->path($p->report_path), 'changed');
    }
    if ($change === 'offset') {
        $prepared = $run->prepared_rows;
        $prepared['offsets'][1]++;
        $run->update(['prepared_rows' => $prepared]);
    }
    if ($change === 'token') {
        $review = $run->configuration_review;
        $review['confirmation'] = str_repeat('a', 64);
        $run->forceFill(['configuration_review' => $review])->save();
    }
    if ($change === 'image_journal') {
        $run->update(['queued_images' => 1]);
    }
    if ($change === 'counter') {
        $run->update(['created_products' => 999]);
    }
    if ($change === 'protection') {
        DB::transaction(fn () => app(CatalogImportProtections::class)->persist($run->id, [Product::first()->id => 'test protection'], 2, str_repeat('a', 64)));
    }

    $before = $run->fresh()->getRawOriginal();
    $products = recoveryProductState();
    try {
        app(CatalogImportCanceledFullRecovery::class)->recover($run->id, $this->admin);
        $this->fail('Unsafe recovery accepted');
    } catch (Throwable $e) {
        expect($e->getMessage())->toContain($message);
    }
    expect($run->fresh()->getRawOriginal())->toBe($before)->and(recoveryProductState())->toBe($products)
        ->and(DB::table('jobs')->count())->toBe(0)->and(DB::table('failed_jobs')->count())->toBe(1);
})->with([
    ['excel', 'файл'], ['csv', 'файл'], ['scope', 'план'], ['prepared', 'строка'],
    ['cursor', 'счётчики'], ['mode', 'FULL'], ['state', 'отменённого'], ['conflict', 'Другой'],
    ['product', 'идентичность'], ['confirmation', 'Подтверждение'], ['timeout', 'тайм-аута'], ['lease', 'аренды'],
    ['matrix', 'Матрица'], ['bindings', 'соответствия'], ['snapshot', 'Снимок'], ['variant', 'Варианты'], ['generation', 'Применимость'],
    ['headers', 'колонки'], ['report', 'отчёт'], ['offset', 'смещение'], ['token', 'токен'], ['counter', 'Счётчики'], ['protection', 'защищён'], ['image_journal', 'журнал изображений'],
]);

test('unauthorized users cannot recover and normal resume still cannot reopen canceled FULL', function (): void {
    $run = canceledFullFixture();
    $user = User::factory()->create();
    try {
        app(CatalogImportCanceledFullRecovery::class)->recover($run->id, $user);
        $this->fail('Missing permission accepted');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(403);
    }
    app(ImportStatusService::class)->resume($run);
    expect($run->fresh()->status)->toBe(ImportRunStatus::Canceled)->and(DB::table('jobs')->count())->toBe(0);
});

test('pending delivery survives a queue failure and retry delivers just one command', function (): void {
    $run = canceledFullFixture();
    $service = app(CatalogImportCanceledFullRecovery::class);
    $real = Queue::getFacadeRoot();
    $broken = Mockery::mock();
    $broken->shouldReceive('connection')->with('database')->andReturnSelf();
    $broken->shouldReceive('push')->once()->andThrow(new RuntimeException('Test delivery unavailable'));
    Queue::swap($broken);
    try {
        $service->recover($run->id, $this->admin);
        $this->fail('Expected delivery failure');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('Test delivery unavailable');
    } finally {
        Queue::swap($real);
    }
    expect($run->fresh()->status)->toBe(ImportRunStatus::RunningRows)
        ->and($service->candidate($run->fresh()))->toBeTrue()->and(DB::table('jobs')->count())->toBe(0);
    expect($service->recover($run->id, $this->admin))->toBeTrue()
        ->and($service->recover($run->id, $this->admin))->toBeFalse()
        ->and(DB::table('jobs')->count())->toBe(1);
});

test('rolled back recovery never dispatches and busy worker locks are not stolen', function (): void {
    $run = canceledFullFixture();
    $service = app(CatalogImportCanceledFullRecovery::class);
    DB::beginTransaction();
    $service->recover($run->id, $this->admin);
    DB::rollBack();
    expect($run->fresh()->status)->toBe(ImportRunStatus::Canceled)->and(DB::table('jobs')->count())->toBe(0);
    $middleware = (new CatalogImportChunkJob($run->id))->middleware()[0];
    $lock = app(Repository::class)->lock($middleware->getLockKey(new CatalogImportChunkJob($run->id)), 630);
    expect($lock->get())->toBeTrue();
    try {
        expect(fn () => $service->recover($run->id, $this->admin))->toThrow(ValidationException::class, 'блокировку');
    } finally {
        $lock->release();
    }
    expect(DB::table('jobs')->count())->toBe(0);
});

test('checkpoint retries keep the original range and duplicate paused resumes cannot fork the chain', function (): void {
    $run = canceledFullFixture(true, 45, 30);
    app(CatalogImportCanceledFullRecovery::class)->recover($run->id, $this->admin);
    $chunk = queuedRecoveryChunk();
    $real = app(ImportStatusService::class);
    $status = Mockery::mock(ImportStatusService::class)->makePartial();
    $status->shouldReceive('updateRowsProgress')->once()->withArgs(fn ($r, $cursor) => $cursor === 21)
        ->andReturnUsing(function ($r, $cursor) use ($real) {
            $r = $real->updateRowsProgress($r, $cursor);
            $real->pause($r);

            return $r->fresh();
        });
    app()->instance(ImportStatusService::class, $status);
    app()->call([$chunk, 'handle']);
    expect($run->fresh()->current_row)->toBe(21)->and($run->fresh()->status)->toBe(ImportRunStatus::Paused);
    app()->instance(ImportStatusService::class, $real);
    Livewire::test(CatalogImportPage::class)->call('resume', $run->id)->assertNotified('Импорт продолжен');
    expect(CatalogImportChunkJob::continuationCursor($run->fresh()))->toBe(1);
    app()->call([new CatalogImportChunkJob($run->id, 1, $chunk->recoveryToken), 'handle']);
    expect($run->fresh()->current_row)->toBe(31);
    app()->call([$chunk, 'handle']);
    expect($run->fresh()->current_row)->toBe(31)->and(Product::count())->toBe(31);
    app()->call([new CatalogImportChunkJob($run->id, 31, $chunk->recoveryToken), 'handle']);
    expect($run->fresh()->current_row)->toBe(45)->and($run->fresh()->status)->toBe(ImportRunStatus::Done)
        ->and(Product::count())->toBe(45);
});

test('photos already saved are not requeued and lost image tasks finish through existing recovery', function (): void {
    $run = canceledFullFixture();
    // Register image tasks on the synthetic active run, then restore the prior canceled state.
    $this->travelTo(now()->subHour());
    $run->update(['status' => ImportRunStatus::RunningRows, 'finished_at' => null]);
    $downloads = Mockery::mock(ImageDownloadService::class, [app(ImageProcessingService::class)])
        ->makePartial()->shouldAllowMockingProtectedMethods();
    $downloads->shouldReceive('resolveImageHost')->andReturn(['8.8.8.8']);
    app()->instance(ImageDownloadService::class, $downloads);
    Http::fake(['https://images.example.test/*' => Http::response(test_image_binary('png'), 200, ['Content-Type' => 'image/png'])]);
    $products = Product::orderBy('id')->get();
    $tasks = app(ImportImageTasks::class);
    $tasks->enqueue($run, 'product', $products[0]->id, 'https://images.example.test/saved.png');
    app()->call([new DownloadProductImageJob($products[0]->id, 'https://images.example.test/saved.png', $run->id), 'handle']);
    $saved = $products[0]->images()->get()->map->getRawOriginal()->all();
    expect($saved)->not->toBeEmpty();
    $tasks->enqueue($run, 'product', $products[1]->id, 'https://images.example.test/lost.png');
    app(ImportStatusService::class)->cancel($run);
    $this->travelBack();
    Bus::fake();
    app(CatalogImportCanceledFullRecovery::class)->recover($run->id, $this->admin);
    $chunk = queuedRecoveryChunk();
    app()->call([$chunk, 'handle']);
    app()->call([new CatalogImportChunkJob($run->id, 3, $chunk->recoveryToken), 'handle']);
    expect($run->fresh()->status)->toBe(ImportRunStatus::ProcessingImages);
    Bus::assertDispatched(DownloadProductImageJob::class, 1);
    $pending = Bus::dispatched(DownloadProductImageJob::class)->first();
    expect($pending->productId)->toBe($products[1]->id);
    app()->call([$pending, 'handle']);
    expect($run->fresh()->status)->toBe(ImportRunStatus::Done)
        ->and($run->fresh()->processed_images)->toBe(2)->and($run->fresh()->queued_images)->toBe(2)
        ->and($products[0]->images()->get()->map->getRawOriginal()->all())->toBe($saved);
    Http::assertSentCount(2);
});

test('Filament shows explicit recovery only for candidates and does not claim an unchanged resume succeeded', function (): void {
    $run = canceledFullFixture();
    Livewire::test(CatalogImportPage::class)->assertTableActionVisible('recover_canceled_full', $run)
        ->call('resume', $run->id)->assertNotified('Состояние импорта не изменилось');
    Livewire::test(CatalogImportPage::class)->callTableAction('recover_canceled_full', $run)
        ->assertNotified('Проверка восстановления FULL поставлена в очередь');
    Livewire::test(CatalogImportPage::class)->call('recoverCanceledFull', $run->id)
        ->assertNotified('Проверка восстановления уже запрошена');
    expect(DB::table('jobs')->count())->toBe(1);
});

test('recovery preserves manual overrides photos and the cached large prepared JSON', function (): void {
    $run = canceledFullFixture();
    $product = Product::orderBy('id')->skip(1)->firstOrFail(); // Committed tail row will be replayed.
    // Stored shape produced by explicit catalog mass-price actions.
    DB::table('products')->where('id', $product->id)->update(['publication_override' => 'draft', 'status' => 'draft', 'import_price_override' => 999, 'price' => 999, 'price_mode' => 'individual']);
    $variant = $product->variants()->firstOrFail();
    DB::table('product_variants')->where('id', $variant->id)->update(['import_price_override' => 777, 'price' => 777, 'price_mode' => 'individual']);
    Storage::disk('public')->put('manual.png', test_image_binary('png'));
    $image = ProductImage::factory()->create(['product_id' => $product->id, 'path' => 'manual.png', 'source_type' => ProductImage::SOURCE_MANUAL, 'is_main' => true]);
    $manual = $image->fresh()->only(['id', 'product_id', 'path', 'checksum', 'conversions', 'source_type', 'is_main', 'is_visible']);
    $prepared = $run->prepared_rows;
    $prepared['test_padding'] = str_repeat('x', 3523959);
    $run->update(['prepared_rows' => $prepared]);
    $run->refresh(); // Measure a cold hydrated value, not the accessor warmed during save.
    $decodes = 0;
    Json::decodeUsing(function ($value, $associative) use (&$decodes) {
        if (strlen($value) > 3000000) {
            $decodes++;
        }

        return json_decode($value, $associative);
    });
    try {
        for ($i = 0; $i < 100; $i++) {
            expect($run->prepared_rows['format_version'])->toBe(2);
        }
        expect($decodes)->toBe(1);
        app(CatalogImportCanceledFullRecovery::class)->recover($run->id, $this->admin);
        $chunk = queuedRecoveryChunk();
        app()->call([$chunk, 'handle']);
        app()->call([new CatalogImportChunkJob($run->id, 3, $chunk->recoveryToken), 'handle']);
        expect($run->fresh()->status)->toBe(ImportRunStatus::Done)->and($product->fresh()->price)->toBe('999.00')
            ->and($product->fresh()->status->value)->toBe('draft')->and($variant->fresh()->price)->toBe('777.00')
            ->and($image->fresh()->only(array_keys($manual)))->toBe($manual);
        Storage::disk('public')->assertExists($manual['path']);
    } finally {
        Json::decodeUsing(null);
    }
});

test('serialized recovery middleware refuses a worker with the old cached command class', function (): void {
    $guard = new VerifyRecoveredCatalogWorker;
    expect(fn () => $guard->handle(new stdClass, fn () => throw new LogicException('Rows must not run')))
        ->toThrow(RuntimeException::class, 'старый код');
    $chunk = new CatalogImportChunkJob(100, 10, 'token');
    expect($chunk->middleware[0])->toBeInstanceOf(VerifyRecoveredCatalogWorker::class);
    expect($guard->handle($chunk, fn () => 'compatible'))->toBe('compatible');
});

test('queued or reserved jobs block recovery without deleting anything', function (): void {
    $run = canceledFullFixture();
    Queue::connection('database')->push(new CatalogImportChunkJob($run->id), '', 'imports');
    DB::table('jobs')->update(['reserved_at' => now()->timestamp]);
    $before = DB::table('jobs')->get()->toJson();
    expect(fn () => app(CatalogImportCanceledFullRecovery::class)->recover($run->id, $this->admin))
        ->toThrow(ValidationException::class, 'зарезервированные');
    expect(DB::table('jobs')->get()->toJson())->toBe($before)->and($run->fresh()->status)->toBe(ImportRunStatus::Canceled);
});

test('Filament queues verification and worker reports changed file without recovery success', function (): void {
    $run = canceledFullFixture();
    file_put_contents(Storage::disk('local')->path($run->configuration_path), 'changed');
    Livewire::test(CatalogImportPage::class)->call('recoverCanceledFull', $run->id)
        ->assertNotified('Проверка восстановления FULL поставлена в очередь');
    $request = ImportLog::whereNotNull('context->full_recovery_request')->firstOrFail();
    expect(fn () => app()->call([new CatalogImportFullRecoveryJob($request->id), 'handle']))->toThrow(Exception::class);
    DB::table('jobs')->where('payload', 'like', '%CatalogImportFullRecoveryJob%')->delete(); // Only synthetic delivered test job.
    expect($run->fresh()->status)->toBe(ImportRunStatus::Canceled)->and(DB::table('jobs')->count())->toBe(0);
});

test('ordinary paused FULL chunks retain their existing continuation semantics', function (): void {
    $run = canceledFullFixture();
    $run->update(['status' => ImportRunStatus::Paused, 'finished_at' => null]);
    expect(app(CatalogImportCanceledFullRecovery::class)->candidate($run))->toBeFalse();
    Livewire::test(CatalogImportPage::class)->call('resume', $run->id)->assertNotified('Импорт продолжен');
    $ordinary = new CatalogImportChunkJob($run->id);
    app()->call([$ordinary, 'handle']);
    expect($run->fresh()->current_row)->toBe(3)->and($run->fresh()->prepared_rows)->not->toHaveKey(CatalogImportCanceledFullRecovery::MARKER);
    app()->call([new CatalogImportChunkJob($run->id), 'handle']);
    expect($run->fresh()->status)->toBe(ImportRunStatus::Done)->and(Product::count())->toBe(4);
});

test('changed prepared data after enqueue is rejected before replay writes', function (string $change): void {
    $run = canceledFullFixture();
    app(CatalogImportCanceledFullRecovery::class)->recover($run->id, $this->admin);
    $chunk = queuedRecoveryChunk();
    $before = recoveryProductState();
    if ($change === 'file') {
        file_put_contents($run->prepared_rows['path'], "{}\n");
    }
    if ($change === 'metadata') {
        $headers = $run->fresh()->detail_columns;
        $headers[array_key_first($headers)]['product_category_id'] = 99999;
        $run->update(['detail_columns' => $headers]);
    }
    app()->call([$chunk, 'handle']);
    expect($run->fresh()->status)->toBe(ImportRunStatus::Failed)
        ->and($run->fresh()->last_error)->toContain('Подготовленный план')
        ->and(recoveryProductState())->toBe($before)->and($run->fresh()->current_row)->toBe(1);
})->with(['file', 'metadata']);

test('new FULL Ford Maverick products use the baseline instead of treating sibling generations as history', function (): void {
    $run = canceledFullFixture(overlapping: true);
    $row = app(SpreadsheetReader::class)->readPreparedChunk($run->prepared_rows, 0, 1)[0];
    $path = array_values($run->detail_columns)[0]['part_type_full_slug'];
    $identity = app(CatalogImportIdentity::class);
    $identity->loadExisting();
    expect($identity->resolve($row, $path, 'catalog')['code'])->toBe('generation_change')
        ->and($identity->resolve($row, $path, 'catalog', $run)['error'])->toBeNull();
    $before = recoveryProductState();
    $started = microtime(true);
    expect(app(CatalogImportCanceledFullRecovery::class)->inspect($run->id)['eligible'])->toBeTrue();
    file_put_contents('/tmp/dvashop-recovery-inspect-'.DB::getDriverName().'.json', json_encode(['inspection_ms' => (microtime(true) - $started) * 1000, 'fixture_vehicles' => 4]));
    expect(recoveryProductState())->toBe($before)->and(DB::table('jobs')->count())->toBe(0);
    app(CatalogImportCanceledFullRecovery::class)->recover($run->id, $this->admin);
    $chunk = queuedRecoveryChunk();
    app()->call([$chunk, 'handle']);
    app()->call([$chunk, 'handle']);
    expect(Product::count())->toBe(3)->and($run->fresh()->current_row)->toBe(3);
    app()->call([new CatalogImportChunkJob($run->id, 3, $chunk->recoveryToken), 'handle']);
    expect($run->fresh()->status)->toBe(ImportRunStatus::Done)->and(Product::count())->toBe(4);
    expect(array_column(array_column(array_slice(recoveryProductState(), 0, count($before)), 0), 'id'))
        ->toBe(array_column(array_column($before, 0), 'id'));
});

test('new FULL products reject swapped or forged vehicle relations and ownership', function (string $change): void {
    $run = canceledFullFixture(overlapping: true);
    $p = Product::orderBy('id')->firstOrFail();
    $g = $p->fitments->first()->generation;
    if ($change === 'generation') {
        DB::table('product_fitments')->where('product_id', $p->id)->update(['vehicle_generation_id' => $g->id + 1]);
    } elseif ($change === 'make') {
        DB::table('vehicle_makes')->where('id', $g->model->vehicle_make_id)->update(['title' => 'Ford Other']);
    } elseif ($change === 'model') {
        DB::table('vehicle_models')->where('id', $g->vehicle_model_id)->update(['title' => 'Maverick Other']);
    } elseif ($change === 'restyling') {
        DB::table('vehicle_generations')->where('id', $g->id)->update(['restyling' => 'after']);
    } elseif ($change === 'generation_owner') {
        DB::table('vehicle_generations')->where('id', $g->id)->update(['last_import_run_id' => null]);
    } elseif ($change === 'key') {
        DB::table('products')->where('id', $p->id)->update(['import_key' => 'different:key']);
    } elseif ($change === 'part_type') {
        DB::table('products')->where('id', $p->id)->update(['part_type_id' => PartType::factory()->create()->id]);
    } else {
        DB::table('products')->where('id', $p->id)->update(['last_import_run_id' => null]);
    }
    $before = recoveryProductState();
    expect(fn () => app(CatalogImportCanceledFullRecovery::class)->inspect($run->id))->toThrow(Exception::class);
    expect(recoveryProductState())->toBe($before)->and($run->fresh()->status)->toBe(ImportRunStatus::Canceled)
        ->and(DB::table('jobs')->count())->toBe(0);
})->with(['generation', 'make', 'model', 'restyling', 'generation_owner', 'key', 'part_type', 'owner']);

test('HTTP request does no heavy validation and background verification rechecks data and delivers once', function (): void {
    $run = canceledFullFixture(overlapping: true);
    $recovery = app(CatalogImportCanceledFullRecovery::class);
    $before = $run->getRawOriginal();
    $start = microtime(true);
    expect($recovery->requestRecovery($run->id, $this->admin))->toBeTrue();
    $requestMs = (microtime(true) - $start) * 1000;
    expect($recovery->requestRecovery($run->id, $this->admin))->toBeFalse()
        ->and($run->fresh()->getRawOriginal())->toBe($before)->and(DB::table('jobs')->count())->toBe(1);
    $payload = json_decode(DB::table('jobs')->first()->payload, true);
    $job = unserialize($payload['data']['command'], ['allowed_classes' => [CatalogImportFullRecoveryJob::class]]);
    app()->call([$job, 'handle']); // Keep the reserved delivery present during both validations.
    expect($run->fresh()->status)->toBe(ImportRunStatus::RunningRows)->and(DB::table('jobs')->count())->toBe(2);
    app()->call([$job, 'handle']);
    expect(DB::table('jobs')->count())->toBe(2);
    file_put_contents('/tmp/dvashop-recovery-http-'.DB::getDriverName().'.json', json_encode(['http_request_ms' => $requestMs, 'fixture_vehicles' => 4]));
});

test('background request refuses changes after confirmation and logs the reason', function (): void {
    $run = canceledFullFixture();
    $recovery = app(CatalogImportCanceledFullRecovery::class);
    $recovery->requestRecovery($run->id, $this->admin);
    $request = ImportLog::whereNotNull('context->full_recovery_request')->firstOrFail();
    $run->update(['processed_rows' => 0]);
    expect(fn () => app()->call([new CatalogImportFullRecoveryJob($request->id), 'handle']))
        ->toThrow(ValidationException::class, 'изменился');
    expect($run->fresh()->status)->toBe(ImportRunStatus::Canceled)
        ->and($request->fresh()->context['full_recovery_request']['state'])->toBe('rejected');
});

test('historical products retain the exact signed ID and binding during recovery', function (bool $tamper): void {
    $seed = canceledFullFixture();
    $seed->update(['status' => ImportRunStatus::RunningRows, 'finished_at' => null]);
    app()->call([new CatalogImportChunkJob($seed->id), 'handle']);
    app()->call([new CatalogImportChunkJob($seed->id), 'handle']);
    expect($seed->fresh()->status)->toBe(ImportRunStatus::Done);
    $ids = Product::orderBy('id')->pluck('id')->all();
    $variantIds = DB::table('product_variants')->orderBy('id')->pluck('id')->all();
    $this->travelTo(now()->subMinutes(30));
    $run = ImportRun::factory()->create(['type' => 'catalog', 'import_mode' => 'full', 'chunk_size' => 2,
        'stored_path' => $seed->stored_path, 'file_hash' => $seed->file_hash,
        'configuration_path' => $seed->configuration_path, 'configuration_hash' => $seed->configuration_hash]);
    $run = initializeCanceledFull($run);
    $scopeRows = $run->prepared_rows['full_scope']['rows'];
    expect(array_values(reset($scopeRows))[0]['product_id'])->toBe($ids[0]);
    if ($tamper) {
        DB::table('product_fitments')->where('product_id', $ids[0])->update(['vehicle_generation_id' => Product::findOrFail($ids[1])->fitments->first()->vehicle_generation_id]);
        expect(fn () => app(CatalogImportCanceledFullRecovery::class)->inspect($run->id))->toThrow(Exception::class);
    } else {
        expect(app(CatalogImportCanceledFullRecovery::class)->inspect($run->id)['eligible'])->toBeTrue();
        app(CatalogImportCanceledFullRecovery::class)->recover($run->id, $this->admin);
        $chunk = queuedRecoveryChunk();
        app()->call([$chunk, 'handle']);
        app()->call([new CatalogImportChunkJob($run->id, 3, $chunk->recoveryToken), 'handle']);
        expect($run->fresh()->status)->toBe(ImportRunStatus::Done);
    }
    expect(Product::orderBy('id')->pluck('id')->all())->toBe($ids)
        ->and(DB::table('product_variants')->orderBy('id')->pluck('id')->all())->toBe($variantIds);
})->with([false, true]);
