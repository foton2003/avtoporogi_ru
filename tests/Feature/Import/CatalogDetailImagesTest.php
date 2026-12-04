<?php

use App\Enums\ImportRunStatus;
use App\Jobs\CatalogImportChunkJob;
use App\Jobs\CatalogImportStartJob;
use App\Jobs\DownloadProductImageJob;
use App\Models\ImportRun;
use App\Models\PartType;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductImage;
use App\Models\User;
use App\Models\VehicleGeneration;
use App\Models\VehicleMake;
use App\Models\VehicleModel;
use App\Services\Catalog\CatalogConfigurationInstallation;
use App\Services\Catalog\CatalogConfigurations;
use App\Services\Catalog\CatalogImportProtections;
use App\Services\Import\CatalogImportProductPlan;
use App\Services\Import\CatalogSafePartialImport;
use App\Services\Import\ImportImageDownloader;
use App\Services\ImportStatusService;
use App\Services\Media\ImageDownloadService;
use App\Services\Media\ImageProcessingService;
use App\Services\Media\ProductGalleryService;
use Database\Seeders\ProductCatalogSeeder;
use Database\Seeders\ProductOptionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Support\IsolatedCatalogMySql;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    if (DB::getDriverName() === 'mysql') {
        IsolatedCatalogMySql::assert(app()->environment(), DB::connection()->getConfig());
    }
    Storage::fake('local');
    Storage::fake('public');
    Queue::fake();
    Http::preventStrayRequests();
    $this->seed([ProductCatalogSeeder::class, ProductOptionSeeder::class]);
    $downloads = Mockery::mock(ImageDownloadService::class, [app(ImageProcessingService::class)])->makePartial()->shouldAllowMockingProtectedMethods();
    $downloads->shouldReceive('resolveImageHost')->andReturn(['8.8.8.8'])->byDefault();
    app()->instance(ImageDownloadService::class, $downloads);
});

function detailImageFixture(string $cell, bool $existing = true): array
{
    $type = PartType::factory()->create(['title' => 'Synthetic panel', 'parent_id' => null,
        'product_category_id' => ProductCategory::factory()->create(['is_active' => true])->id]);
    $make = VehicleMake::factory()->create();
    $model = VehicleModel::factory()->forMake($make)->create();
    $generation = VehicleGeneration::factory()->forVehicleModel($model)->create([
        'title' => 'Z91', 'years_label' => '2001-2008', 'body' => 'Body', 'platform' => null, 'restyling' => null]);
    $csv = Storage::disk('local')->path('photos-prices.csv');
    file_put_contents($csv, "Название,Профиль,Положение,Материал,Толщина металла,Цена\nSynthetic panel,-,Левый,ХКС,1 мм,125\n");
    app(CatalogConfigurations::class)->install($csv);
    $product = null;
    if ($existing) {
        $product = Product::factory()->create(['part_type_id' => $type->id, 'import_source' => 'catalog',
            'import_key' => 'catalog:opaque:'.bin2hex(random_bytes(8)), 'status' => 'active', 'price_mode' => 'unknown']);
        $product->fitments()->create(['vehicle_generation_id' => $generation->id, 'is_primary' => true]);
        app(CatalogConfigurations::class)->synchronize($product);
    }
    $xlsx = Storage::disk('local')->path('photos.xlsx');
    $writer = new Writer;
    $writer->openToFile($xlsx);
    $writer->addRow(Row::fromValues(['', '', '', '', '', '', 'Synthetic panel']));
    $writer->addRow(Row::fromValues(['Фото', 'Марка', 'Модель', 'Поколение', 'Годы', 'Кузов', 'Synthetic panel']));
    $writer->addRow(Row::fromValues(['', $make->title, $model->title, 'Z91', '2001-2008', 'Body', $cell]));
    $writer->close();

    return compact('product', 'type', 'generation', 'csv', 'xlsx');
}

function executeDetailImages(array $f, string $mode, bool $expectImages = true): ImportRun
{
    $run = ImportRun::factory()->create(['type' => 'catalog', 'import_mode' => $mode, 'status' => ImportRunStatus::Ready,
        'stored_path' => basename($f['xlsx']), 'file_hash' => hash_file('sha256', $f['xlsx']),
        'configuration_path' => basename($f['csv']), 'configuration_hash' => hash_file('sha256', $f['csv'])]);
    $installation = app(CatalogConfigurationInstallation::class);
    $review = $installation->previewImport($run);
    $decisions = array_fill_keys(array_column($review['new_vehicle_identities'] ?? [], 'key'), 'approve');
    $review = $installation->previewImport($run, $decisions);
    $installation->confirmImport($run, User::factory()->superAdmin()->create(), $review['confirmation'], $decisions);
    if ($mode === 'safe_partial') {
        $safe = app(CatalogSafePartialImport::class);
        $run = $safe->start($run);
        while ($safe->batch($run, (int) ($run->fresh()->prepared_rows['last_item_id'] ?? 0))) {
        }
    } else {
        app()->call([new CatalogImportStartJob($run->id), 'handle']);
        while ($run->fresh()->status->isRowsRunning()) {
            app()->call([new CatalogImportChunkJob($run->id), 'handle']);
        }
    }
    expect($run->fresh()->status)->toBe($expectImages ? ImportRunStatus::ProcessingImages : ImportRunStatus::Done);

    return $run->fresh();
}

test('detail photo cells use one existing or new product and the durable image lifecycle in every Excel mode', function (string $mode, bool $existing): void {
    $urls = ['https://images.example.test/a.jpg', 'https://images.example.test/A.jpg', 'https://images.example.test/c.jpg'];
    $f = detailImageFixture($urls[0].', '.$urls[1]."\n".$urls[2].', '.$urls[0], $existing);
    $id = $f['product']?->id;
    $key = $f['product']?->import_key;
    $variantIds = $f['product']?->variants()->pluck('id')->all();
    $review = app(CatalogImportProductPlan::class)->full($f['xlsx'], csvPath: $f['csv'], archiveMissing: $mode === 'full');
    expect($review['execution_counts'])->toMatchArray(['new' => $existing ? 0 : 1, 'updates' => $existing ? 1 : 0]);
    Http::assertNothingSent();
    Queue::assertNotPushed(DownloadProductImageJob::class);
    expect(ProductImage::count())->toBe(0);
    $run = executeDetailImages($f, $mode);
    $product = Product::firstOrFail();
    expect(Product::count())->toBe(1)->and($run->queued_images)->toBe(3);
    if ($existing) {
        expect($product->id)->toBe($id)->and($product->import_key)->toBe($key)->and($product->variants()->pluck('id')->all())->toBe($variantIds);
    }
    foreach ($urls as $i => $url) {
        Http::fake([$url => Http::response(test_image_binary('png', 32 + $i, 24), 200, ['Content-Type' => 'image/png'])]);
    }
    $jobs = Queue::pushed(DownloadProductImageJob::class);
    expect($jobs->pluck('url')->all())->toBe($urls);
    foreach ($jobs as $job) {
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
    }
    expect($product->images()->count())->toBe(3)->and($product->images()->where('is_main', true)->count())->toBe(1)
        ->and($run->fresh()->status)->toBe(ImportRunStatus::Done)->and($run->fresh()->processed_images)->toBe(3);
    foreach ($urls as $url) {
        $image = $product->images()->where('source_url', $url)->get()->first(fn ($image) => $image->source_url === $url);
        expect($image)->not->toBeNull();
        expect(Storage::disk('public')->exists($image->path))->toBeTrue();
    }
})->with([['full', false], ['full', true], ['excel', false], ['excel', true], ['safe_partial', false], ['safe_partial', true]]);

test('an invalid mixed photo cell preserves its historical product and cannot prove FULL absence', function (): void {
    $f = detailImageFixture('https://images.example.test/a.jpg, not a URL');
    $before = $f['product']->fresh()->getRawOriginal();
    $plan = app(CatalogImportProductPlan::class)->full($f['xlsx'], csvPath: $f['csv']);
    expect($plan['execution_counts'])->toMatchArray(['new' => 0, 'updates' => 0, 'archive' => 0])
        ->and(array_column($plan['exceptions'], 'code'))->toContain('invalid_applicability')
        ->and($f['product']->fresh()->getRawOriginal())->toBe($before);
    Http::assertNothingSent();
    Queue::assertNotPushed(DownloadProductImageJob::class);
});

test('existing manual and imported main images survive additions and repeated imports do not redownload', function (string $source): void {
    $f = detailImageFixture('https://images.example.test/new.jpg');
    $product = $f['product'];
    $product->forceFill(['status' => 'draft', 'publication_override' => 'draft'])->save();
    Storage::disk('public')->put('manual.webp', test_image_binary('webp', 60, 40));
    $main = ProductImage::factory()->forProduct($product)->main()->create(['path' => 'manual.webp', 'source_type' => $source]);
    $variants = $product->variants()->get()->map->getRawOriginal()->all();
    $run = executeDetailImages($f, 'full');
    Http::fake(['*' => Http::response(test_image_binary('png'), 200, ['Content-Type' => 'image/png'])]);
    foreach (Queue::pushed(DownloadProductImageJob::class) as $job) {
        app()->call([$job, 'handle']);
    }
    expect($main->fresh()->is_main)->toBeTrue()->and($product->images()->count())->toBe(2)
        ->and($product->variants()->get()->map->getRawOriginal()->all())->toBe($variants);
    $image = app(ImportImageDownloader::class)->download($product, 'https://images.example.test/new.jpg', true);
    expect($product->images()->count())->toBe(2)->and($main->fresh()->is_main)->toBeTrue();
    Queue::fake();
    executeDetailImages($f, 'full', false);
    Queue::assertNotPushed(DownloadProductImageJob::class);
    expect($product->fresh()->status->value)->toBe('draft')->and($main->fresh()->is_main)->toBeTrue();
    Http::assertSentCount(1);
})->with([ProductImage::SOURCE_MANUAL, ProductImage::SOURCE_IMPORT]);

test('a failed image does not discard successful siblings and all counters finish', function (): void {
    $f = detailImageFixture('https://images.example.test/good.png, https://images.example.test/bad.png');
    $run = executeDetailImages($f, 'full');
    Http::fake(['https://images.example.test/good.png' => Http::response(test_image_binary('png'), 200, ['Content-Type' => 'image/png']),
        'https://images.example.test/bad.png' => Http::response('missing', 404)]);
    foreach (Queue::pushed(DownloadProductImageJob::class) as $job) {
        app()->call([$job, 'handle']);
    }
    expect($f['product']->images()->count())->toBe(1)->and($run->fresh()->processed_images)->toBe(1)
        ->and($run->fresh()->failed_images)->toBe(1)->and($run->fresh()->status)->toBe(ImportRunStatus::Done);
});

test('image count is configurable and excessive lists preserve historical products', function (): void {
    config(['media.import_cell_max_urls' => 2]);
    $f = detailImageFixture('https://images.example.test/1.jpg, https://images.example.test/2.jpg, https://images.example.test/3.jpg');
    $plan = app(CatalogImportProductPlan::class)->full($f['xlsx'], csvPath: $f['csv']);
    expect($plan['execution_counts'])->toMatchArray(['new' => 0, 'updates' => 0, 'archive' => 0]);
});

test('long signed URL survives Excel reading and reaches only the confirmed product image task', function (): void {
    $url = 'https://images.example.test/a.jpg?signature='.str_repeat('q', 1300);
    $f = detailImageFixture($url);
    executeDetailImages($f, 'full');
    Queue::assertPushed(DownloadProductImageJob::class, fn ($job) => $job->url === $url && $job->productId === $f['product']->id && $job->preserveMain);
    Http::assertNothingSent();
});

test('ambiguous product ownership queues no photos and cannot archive either candidate', function (): void {
    $f = detailImageFixture('https://images.example.test/a.jpg');
    $other = Product::factory()->create(['part_type_id' => $f['type']->id, 'import_source' => 'catalog',
        'import_key' => 'catalog:ambiguous:'.bin2hex(random_bytes(8)), 'status' => 'active']);
    $other->fitments()->create(['vehicle_generation_id' => $f['generation']->id, 'is_primary' => true]);
    $plan = app(CatalogImportProductPlan::class)->full($f['xlsx'], csvPath: $f['csv']);
    expect($plan['execution_counts'])->toMatchArray(['new' => 0, 'updates' => 0, 'archive' => 0]);
    Queue::assertNotPushed(DownloadProductImageJob::class);
    Http::assertNothingSent();
});

test('image download cannot bypass a product protection imposed after queueing', function (): void {
    $f = detailImageFixture('https://images.example.test/a.jpg');
    $run = executeDetailImages($f, 'full');
    DB::transaction(fn () => app(CatalogImportProtections::class)->persist($run->id, [$f['product']->id => 'test hold'], 2, str_repeat('a', 64)));
    foreach (Queue::pushed(DownloadProductImageJob::class) as $job) {
        app()->call([$job, 'handle']);
    }
    expect($f['product']->images()->count())->toBe(0)->and($run->fresh()->failed_images)->toBe(1);
    Http::assertNothingSent();
});

test('private destinations are rejected before any image request', function (string $url): void {
    expect(fn () => app(ImageDownloadService::class)->download($url, 'product_gallery', 'test'))
        ->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
})->with(['http://127.0.0.1/x', 'http://10.1.2.3/x', 'http://169.254.169.254/x', 'http://100.64.0.1/x',
    'http://224.1.2.3/x', 'http://[::1]/x', 'http://[::ffff:127.0.0.1]/x', 'file:///etc/passwd']);

test('a public-looking hostname resolving to any internal address is rejected', function (): void {
    app(ImageDownloadService::class)->shouldReceive('resolveImageHost')->with('internal.example.test')->andReturn(['8.8.8.8', '192.168.1.1']);
    expect(fn () => app(ImageDownloadService::class)->download('https://internal.example.test/a.png', 'product_gallery', 'test'))
        ->toThrow(InvalidArgumentException::class, 'непубличные');
    Http::assertNothingSent();
});

test('redirects cannot reach internal addresses and public requests pin the validated address', function (): void {
    Http::fake(function ($request, $options) {
        expect($options['allow_redirects'])->toBeFalse()->and($options['proxy'])->toBe('')
            ->and($options['curl'][CURLOPT_RESOLVE])->toBe(['images.example.test:443:8.8.8.8']);

        return Http::response('', 302, ['Location' => 'http://127.0.0.1/secret']);
    });
    expect(fn () => app(ImageDownloadService::class)->download('https://images.example.test/a.png', 'product_gallery', 'test'))
        ->toThrow(InvalidArgumentException::class, 'непубличные');
    Http::assertSentCount(1);
});

test('oversized image responses fail without writing gallery files', function (): void {
    config(['media.max_source_size' => 10]);
    Http::fake(['*' => Http::response(str_repeat('x', 20), 200, ['Content-Type' => 'image/png'])]);
    expect(fn () => app(ImageDownloadService::class)->download('https://images.example.test/large.png', 'product_gallery', 'test'))
        ->toThrow(RuntimeException::class, 'слишком большой');
    expect(Storage::disk('public')->allFiles())->toBeEmpty();
});

test('safe partial resumes only its parked image tasks without replaying catalogue rows', function (): void {
    config(['queue.default' => 'database']);
    $f = detailImageFixture('https://images.example.test/paused.png');
    $run = executeDetailImages($f, 'safe_partial');
    $original = Queue::pushed(DownloadProductImageJob::class)->first();
    $status = app(ImportStatusService::class);
    $status->pause($run);
    app()->call([$original, 'handle']);
    Http::assertNothingSent();
    $before = $f['product']->fresh()->getRawOriginal();
    Queue::fake();
    expect($status->resume($run->fresh())->status)->toBe(ImportRunStatus::ProcessingImages);
    $recovered = Queue::pushed(DownloadProductImageJob::class)->first();
    expect($recovered)->not->toBeNull()->and($recovered->preserveMain)->toBeTrue()
        ->and($f['product']->fresh()->getRawOriginal())->toBe($before);
    Http::fake(['*' => Http::response(test_image_binary('png'), 200, ['Content-Type' => 'image/png'])]);
    app()->call([$recovered, 'handle']);
    app()->call([$original, 'handle']);
    expect($f['product']->images()->count())->toBe(1)->and($run->fresh()->processed_images)->toBe(1)
        ->and($run->fresh()->status)->toBe(ImportRunStatus::Done);
});

test('a new product remains created with valid variants when its only photo is unavailable', function (string $mode) {
    $f = detailImageFixture('https://images.example.test/unavailable.jpg', false);
    $plan = app(CatalogImportProductPlan::class)->full($f['xlsx'], csvPath: $f['csv']);
    Http::assertNothingSent();
    expect($plan['execution_counts']['new'])->toBe(1)->and(Product::count())->toBe(0);
    $run = executeDetailImages($f, $mode);
    Http::fake(['https://images.example.test/unavailable.jpg' => Http::response('not found', 404)]);
    foreach (Queue::pushed(DownloadProductImageJob::class) as $job) {
        app()->call([$job, 'handle']);
    }
    expect(Product::count())->toBe(1)->and(Product::firstOrFail()->variants()->count())->toBe(1)
        ->and(ProductImage::count())->toBe(0)->and($run->fresh()->status)->toBe(ImportRunStatus::Done)
        ->and($run->fresh()->failed_images)->toBe(1);
})->with(['full', 'excel', 'safe_partial']);

test('successful download URL reuse and checksum reuse hide historical defaults', function (string $reuse): void {
    $product = Product::factory()->forPartType(PartType::factory()->create(['default_image_key' => 'porog']))->create();
    $gallery = app(ProductGalleryService::class);
    $default = $gallery->ensureDefaultImage($product);
    Http::fake(['*' => Http::response(test_image_binary('png'), 200, ['Content-Type' => 'image/png'])]);
    $downloader = app(ImportImageDownloader::class);
    if ($reuse !== 'new') {
        $stored = $downloader->download($product, 'https://images.example.test/original.png');
        // Reproduce a historical gallery with an incorrectly visible default.
        DB::table('product_images')->where('id', $default->id)->update(['is_visible' => true, 'is_main' => true]);
        DB::table('product_images')->where('id', $stored->id)->update(['is_main' => false]);
    }
    $url = $reuse === 'url' ? 'https://images.example.test/original.png' : 'https://images.example.test/next.png';
    $image = $downloader->download($product, $url);
    expect($default->refresh()->is_visible)->toBeFalse()->and($default->is_main)->toBeFalse()
        ->and($image->is_main)->toBeTrue()->and($image->is_visible)->toBeTrue()
        ->and($product->images()->count())->toBe(2)
        ->and(Storage::disk('public')->exists($image->path))->toBeTrue();
    if ($reuse !== 'new') {
        expect($image->id)->toBe($stored->id);
    }
    Http::assertSentCount($reuse === 'checksum' ? 2 : 1);
})->with(['new', 'url', 'checksum']);

test('a failed download leaves the working default as the sole visible main', function (): void {
    $product = Product::factory()->forPartType(PartType::factory()->create(['default_image_key' => 'porog']))->create();
    $default = app(ProductGalleryService::class)->ensureDefaultImage($product);
    Http::fake(['*' => Http::response('missing', 404)]);
    expect(fn () => app(ImportImageDownloader::class)->download($product, 'https://images.example.test/fails.png'))->toThrow(RequestException::class);
    expect($default->refresh()->is_visible)->toBeTrue()->and($default->is_main)->toBeTrue()
        ->and($product->images()->count())->toBe(1);
});

test('repeat imports without photo URLs hide historical defaults without downloading again', function (string $mode): void {
    $f = detailImageFixture('1');
    $f['type']->update(['default_image_key' => 'porog']);
    $product = $f['product']->refresh();
    $gallery = app(ProductGalleryService::class);
    $default = $gallery->ensureDefaultImage($product);
    Http::fake(['*' => Http::response(test_image_binary('png'), 200, ['Content-Type' => 'image/png'])]);
    $image = app(ImportImageDownloader::class)->download($product, 'https://images.example.test/historical.png');
    $paths = $product->images()->pluck('path', 'id')->all();
    DB::table('product_images')->where('id', $default->id)->update(['is_visible' => true, 'is_main' => true]);
    DB::table('product_images')->where('id', $image->id)->update(['is_main' => false]);
    for ($i = 0; $i < 2; $i++) {
        Queue::fake();
        executeDetailImages($f, $mode, false);
        Queue::assertNotPushed(DownloadProductImageJob::class);
        expect($default->refresh()->is_visible)->toBeFalse()->and($default->is_main)->toBeFalse()
            ->and($image->refresh()->is_main)->toBeTrue()->and($image->is_visible)->toBeTrue()
            ->and($product->images()->pluck('path', 'id')->all())->toBe($paths);
    }
    Http::assertSentCount(1);
})->with(['full', 'excel', 'safe_partial']);

test('ordinary downloads preserve the selected imported main and hidden administrator choices', function (): void {
    $product = Product::factory()->create();
    $downloader = app(ImportImageDownloader::class);
    $pixels = imagecreatefromstring(test_image_binary('png'));
    imagefilledrectangle($pixels, 0, 0, 15, 23, imagecolorallocate($pixels, 0, 0, 0));
    ob_start();
    imagepng($pixels);
    $differentBytes = ob_get_clean();
    imagedestroy($pixels);
    Http::fake([
        'https://images.example.test/main.png' => Http::response(test_image_binary('png'), 200, ['Content-Type' => 'image/png']),
        'https://images.example.test/next.png' => Http::response($differentBytes, 200, ['Content-Type' => 'image/png']),
    ]);
    $main = $downloader->download($product, 'https://images.example.test/main.png');
    $next = $downloader->download($product, 'https://images.example.test/next.png');
    expect($main->refresh()->is_main)->toBeTrue()->and($next->is_main)->toBeFalse();
    app(ProductGalleryService::class)->setVisible($next, false);
    $downloader->download($product, 'https://images.example.test/next.png');
    expect($next->refresh()->is_visible)->toBeFalse()->and($main->refresh()->is_main)->toBeTrue();
    Http::assertSentCount(2);
});
