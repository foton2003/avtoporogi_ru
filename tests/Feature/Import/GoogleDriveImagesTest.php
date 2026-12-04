<?php

use App\Enums\ImportRunStatus;
use App\Jobs\DownloadProductImageJob;
use App\Models\ImportRun;
use App\Models\Product;
use App\Models\VehicleGeneration;
use App\Services\Import\CatalogImportCell;
use App\Services\Import\ImportImageDownloader;
use App\Services\Import\ImportImageTasks;
use App\Services\Media\ImageDownloadService;
use App\Services\Media\ImageProcessingService;
use App\Services\Media\VehicleImageNotFound;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    expect(app()->environment())->toBe('testing');
    expect(DB::getDriverName())->toBe('sqlite')->and(DB::connection()->getDatabaseName())->toBe(':memory:');
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    Storage::fake('public');
    Queue::fake();
    Http::preventStrayRequests();
    $service = Mockery::mock(ImageDownloadService::class, [app(ImageProcessingService::class)])
        ->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('resolveImageHost')->andReturn(['8.8.8.8'])->byDefault();
    app()->instance(ImageDownloadService::class, $service);
});

test('public Drive viewer links use the original download endpoint and retain source identity', function (string $suffix, array $extra): void {
    $source = 'https://drive.google.com/file/d/Test_File-123/view'.$suffix;
    Http::fake(function ($request, $options) use ($extra) {
        expect(parse_url($request->url(), PHP_URL_HOST))->toBe('drive.google.com')
            ->and(parse_url($request->url(), PHP_URL_PATH))->toBe('/uc');
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
        expect($query)->toBe(['export' => 'download', 'id' => 'Test_File-123'] + $extra);
        expect($options['allow_redirects'])->toBeFalse()
            ->and($options['curl'][CURLOPT_RESOLVE])->toBe(['drive.google.com:443:8.8.8.8']);

        return Http::response(test_image_binary('jpeg'), 200, ['Content-Type' => 'image/jpeg']);
    });
    $image = app(ImageDownloadService::class)->download($source, 'product_gallery', 'test');
    expect($image->originalUrl)->toBe($source)->and($image->toProductImageAttributes()['source_url'])->toBe($source);
    Storage::disk('public')->assertExists($image->path);
    Http::assertSentCount(1);
})->with([
    ['', []],
    ['?usp=sharing&resourcekey=0-Test_Key&foo=a%2Bb', ['usp' => 'sharing', 'resourcekey' => '0-Test_Key', 'foo' => 'a+b']],
    ['?id=wrong&export=preview&resourcekey=0-Key', ['resourcekey' => '0-Key']],
    ['/?usp=drive_link#ignored', ['usp' => 'drive_link']],
]);

test('direct download and unrelated image URLs are unchanged including lookalike domains', function (string $url): void {
    Http::fake(function ($request) use ($url) {
        expect($request->url())->toBe($url);

        return Http::response(test_image_binary('jpeg'), 200, ['Content-Type' => 'image/jpeg']);
    });
    $image = app(ImageDownloadService::class)->download($url, 'product_gallery', 'test');
    expect($image->originalUrl)->toBe($url);
    Http::assertSentCount(1);
})->with([
    'https://drive.google.com/uc?export=download&id=Test_File-123&resourcekey=0-Key',
    'https://images.example.test/photo.jpg?size=original',
    'https://drive.google.com.evil.test/file/d/Test_File-123/view',
    'https://notdrive.google.com/file/d/Test_File-123/view',
    'https://evil.test/file/d/Test_File-123/view?host=drive.google.com',
]);

test('Drive access errors and confirmation pages produce failed receipts without files or previews', function (int $status, string $type, string $body): void {
    $source = 'https://drive.google.com/file/d/Private_File/view';
    Http::fake(['*' => Http::response($body, $status, ['Content-Type' => $type])]);
    $product = Product::factory()->create();
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::ProcessingImages, 'queued_images' => 0, 'processed_images' => 0, 'failed_images' => 0]);
    app(ImportImageTasks::class)->enqueue($run, 'product', $product->id, $source);
    app()->call([Queue::pushed(DownloadProductImageJob::class)->first(), 'handle']);
    $receipt = $run->logs()->whereNotNull('context->image_task_result_key')->firstOrFail()->context;
    expect($receipt['result'])->toBe('failed')->and($receipt['url'])->toBe($source)
        ->and($receipt['failed_sources'][0]['error'])->not->toBeEmpty()
        ->and($run->fresh()->failed_images)->toBe(1)->and($product->images()->count())->toBe(0);
    expect(Storage::disk('public')->allFiles())->toBeEmpty();
    Http::assertSentCount(1);
})->with([
    [403, 'text/html', '<html>Access denied</html>'],
    [404, 'text/plain', 'Not found'],
    [200, 'text/html; charset=UTF-8', '<html>Sign in <meta property="og:image" content="https://preview.example.test/logo.jpg"></html>'],
    [200, 'Text/HTML', '<html><form action="https://drive.google.com/confirm">Download anyway</form></html>'],
    [200, 'image/jpeg', '<html>Disguised login page</html>'],
]);

test('mixed cell sources preserve order gallery main and original URLs without duplicates', function (): void {
    $drive = 'https://drive.google.com/file/d/Mixed_File/view?resourcekey=0-Key';
    $jpg = 'https://images.example.test/original.jpg';
    $disk = 'https://disk.yandex.ru/i/PublicImageKey';
    $cell = CatalogImportCell::parse($drive."\n".$jpg.', '.$disk."\n".$drive);
    expect($cell['image_urls'])->toBe([$drive, $jpg, $disk]);
    Http::fake(function ($request) {
        if (str_starts_with($request->url(), 'https://cloud-api.yandex.net/')) {
            return Http::response(['href' => 'https://files.example.test/yandex.jpg']);
        }
        $width = match (parse_url($request->url(), PHP_URL_HOST)) {
            'drive.google.com' => 32,
            'images.example.test' => 33,
            'files.example.test' => 34,
            default => throw new LogicException('Unexpected image request'),
        };

        return Http::response(test_image_binary('jpeg', $width, 24), 200, ['Content-Type' => 'image/jpeg']);
    });
    $product = Product::factory()->create();
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::ProcessingImages, 'queued_images' => 0, 'processed_images' => 0, 'failed_images' => 0]);
    foreach ($cell['image_urls'] as $index => $url) {
        app(ImportImageTasks::class)->enqueue($run, 'product', $product->id, $url, preserveMain: $index > 0);
    }
    foreach (Queue::pushed(DownloadProductImageJob::class) as $job) {
        app()->call([$job, 'handle']);
    }
    $images = $product->images()->orderBy('position')->get();
    expect($images->pluck('source_url')->all())->toBe([$drive, $jpg, $disk])
        ->and($images->pluck('is_main')->all())->toBe([true, false, false]);
    $before = $images->map->getRawOriginal()->all();
    $requests = count(Http::recorded());
    app(ImportImageDownloader::class)->download($product, $drive, true);
    expect($product->images()->orderBy('position')->get()->map->getRawOriginal()->all())->toBe($before);
    Http::assertSentCount($requests);
    // Another Drive URL with identical bytes must not add a duplicate gallery entry.
    app(ImportImageDownloader::class)->download($product, 'https://drive.google.com/uc?export=download&id=Mixed_File', true);
    expect($product->images()->count())->toBe(3);
});

test('Drive normalization cannot erase unsafe authority or accept array access parameters', function (string $url): void {
    expect(fn () => app(ImageDownloadService::class)->download($url, 'product_gallery', 'test'))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
})->with([
    'https://user:pass@drive.google.com/file/d/Test_File/view',
    'https://drive.google.com@evil.test/file/d/Test_File/view',
    'https://drive.google.com:81/file/d/Test_File/view',
    'https://drive.google.com/file/d/Test_File/view?resourcekey[]=key',
    'file:///file/d/Test_File/view',
    'http://127.0.0.1/file/d/Test_File/view',
]);

test('normalized Drive requests and redirects retain public DNS enforcement', function (bool $redirect): void {
    $service = app(ImageDownloadService::class);
    if ($redirect) {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/metadata'])]);
    } else {
        $service->shouldReceive('resolveImageHost')->with('drive.google.com')->andReturn(['8.8.8.8', '10.0.0.1']);
    }
    expect(fn () => $service->download('https://drive.google.com/file/d/Test_File/view', 'product_gallery', 'test'))
        ->toThrow(InvalidArgumentException::class, 'непубличные');
    Http::assertSentCount($redirect ? 1 : 0);
    expect(Storage::disk('public')->allFiles())->toBeEmpty();
})->with([false, true]);

test('Drive redirects to a public file are checked again and preserve the original source', function (): void {
    $source = 'https://drive.google.com/file/d/Test_File/view';
    Http::fake([
        'https://drive.google.com/uc?*' => Http::response('', 302, ['Location' => 'https://drive.usercontent.google.com/download?id=Test_File']),
        'https://drive.usercontent.google.com/*' => Http::response(test_image_binary('jpeg'), 200, ['Content-Type' => 'image/jpeg']),
    ]);
    expect(app(ImageDownloadService::class)->download($source, 'product_gallery', 'test')->originalUrl)->toBe($source);
    Http::assertSentCount(2);
});

test('Drive downloads retain the existing byte and pixel limits', function (bool $pixels): void {
    config($pixels ? ['media.max_source_pixels' => 10] : ['media.max_source_size' => 10]);
    Http::fake(['*' => Http::response(test_image_binary('jpeg'), 200, ['Content-Type' => 'image/jpeg'])]);
    expect(fn () => app(ImageDownloadService::class)->download('https://drive.google.com/file/d/Test_File/view', 'product_gallery', 'test'))
        ->toThrow(RuntimeException::class);
    expect(Storage::disk('public')->allFiles())->toBeEmpty();
})->with([false, true]);

test('Drive vehicle sources still require the existing vehicle verification', function (bool $accepted): void {
    config(['vehicle_images.verifier_url' => 'https://vision.example.test/check',
        'vehicle_images.min_width' => 1, 'vehicle_images.min_height' => 1]);
    $source = 'https://drive.google.com/file/d/Vehicle_File/view';
    $generation = VehicleGeneration::factory()->create(['years_label' => '2000-2005', 'body' => 'Седан 4 дв.']);
    Http::fake(function ($request) use ($accepted) {
        if ($request->url() === 'https://vision.example.test/check') {
            return Http::response(test_vehicle_verdict($request, $accepted ? [] : ['verdict' => 'reject', 'reason' => 'wrong_vehicle']));
        }
        expect($request->url())->toBe('https://drive.google.com/uc?export=download&id=Vehicle_File');

        return Http::response(test_image_binary('jpeg'), 200, ['Content-Type' => 'image/jpeg']);
    });
    $download = fn () => app(ImageDownloadService::class)->downloadVehicle($generation, $source, 'test');
    if ($accepted) {
        expect($download()->originalUrl)->toBe($source);
    } else {
        expect($download)->toThrow(VehicleImageNotFound::class);
        expect(Storage::disk('public')->allFiles())->toBeEmpty();
    }
})->with([true, false]);
