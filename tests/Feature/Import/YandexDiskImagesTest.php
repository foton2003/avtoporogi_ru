<?php

use App\Enums\ImportRunStatus;
use App\Jobs\DownloadProductImageJob;
use App\Models\ImportRun;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\VehicleGeneration;
use App\Services\Import\ImportImageDownloader;
use App\Services\Import\ImportImageTasks;
use App\Services\ImportStatusService;
use App\Services\Media\ImageDownloadService;
use App\Services\Media\ImageProcessingService;
use App\Services\Media\VehicleImageQuality;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
    Http::preventStrayRequests();
    $downloads = Mockery::mock(ImageDownloadService::class, [app(ImageProcessingService::class)])->makePartial()->shouldAllowMockingProtectedMethods();
    $downloads->shouldReceive('resolveImageHost')->andReturn(['8.8.8.8'])->byDefault();
    app()->instance(ImageDownloadService::class, $downloads);
});

function diskUrl(string $name): string
{
    return 'https://disk.yandex.ru/d/SyntheticKey/Folder/'.rawurlencode($name);
}

function diskFake(array $names = ['Panel.jpg', 'Panel_2.jpg', 'Panel_3.jpg', 'Other.jpg'], ?string $failure = null, bool $folderFailure = false): void
{
    Http::fake(function ($request) use ($names, $failure, $folderFailure) {
        $url = $request->url();
        parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $params);
        if (str_starts_with($url, 'https://cloud-api.yandex.net/')) {
            expect($params['public_key'])->toBe('https://disk.yandex.ru/d/SyntheticKey');
            $path = $params['path'] ?? '';
            if (str_contains($url, '/download?')) {
                return Http::response(['href' => 'https://files.example.test/'.rawurlencode(basename($path))]);
            }
            if ($path === '/Folder') {
                if ($folderFailure) {
                    return Http::response('denied', 403);
                }

                return Http::response(['type' => 'dir', '_embedded' => ['total' => count($names), 'items' => array_map(fn ($name) => [
                    'name' => $name, 'path' => '/Folder/'.$name, 'type' => 'file', 'mime_type' => 'image/jpeg',
                ], $names)]]);
            }

            return Http::response(['type' => 'file', 'name' => basename($path), 'mime_type' => 'image/jpeg']);
        }
        if (str_starts_with($url, 'https://files.example.test/')) {
            if ($failure !== null && str_ends_with($url, rawurlencode($failure))) {
                return Http::response('denied', 403);
            }
            $index = array_search(rawurldecode(basename($url)), $names, true);

            return Http::response(test_image_binary('png', 32 + (int) $index, 24), 200, ['Content-Type' => 'image/png']);
        }

        return Http::response('unavailable', 404);
    });
}

function diskJob(Product $product, string $url): array
{
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::ProcessingImages, 'total_rows' => 1, 'processed_rows' => 1,
        'queued_images' => 0, 'processed_images' => 0, 'failed_images' => 0]);
    app(ImportImageTasks::class)->enqueue($run, 'product', $product->id, $url, preserveMain: true,
        sourceContext: ['row' => 3, 'column' => 'G']);
    $job = Queue::pushed(DownloadProductImageJob::class)->last();

    return [$run, $job];
}

test('public folder file expands only its exact numbered sibling series and reuses metadata', function () {
    diskFake();
    $media = app(ImageDownloadService::class);
    $expected = array_map('diskUrl', ['Panel.jpg', 'Panel_2.jpg', 'Panel_3.jpg']);
    expect($media->productImageSources(diskUrl('Panel.jpg')))->toBe(['urls' => $expected, 'warnings' => []]);
    expect($media->productImageSources(diskUrl('Panel_2.jpg'))['urls'])->toBe($expected);
    $media->productImageSources(diskUrl('Panel.jpg'));
    Http::assertSentCount(2); // Seed + folder; sibling metadata is reused from the listing.
    Http::assertSent(fn ($r) => str_contains($r->url(), 'path=%2FFolder%2FPanel.jpg'));
});

test('two queued sources yield four images in source order and a repeat cannot replace manual main', function () {
    diskFake();
    $product = Product::factory()->create();
    [$run, $first] = diskJob($product, diskUrl('Panel.jpg'));
    $key = app(ImportImageTasks::class)->spec($first, 'product')['key'];
    app(ImportImageTasks::class)->enqueue($run, 'product', $product->id, diskUrl('Other.jpg'), preserveMain: true,
        sourceContext: ['row' => 3, 'column' => 'G', 'previous_task_key' => $key]);
    $second = Queue::pushed(DownloadProductImageJob::class)->last();
    expect(app(ImportImageTasks::class)->start($second, 'product')['state'])->toBe('busy');
    app()->call([$first, 'handle']);
    app()->call([$second, 'handle']);
    $images = $product->images()->orderBy('position')->get();
    expect($images->pluck('source_url')->all())->toBe(array_map('diskUrl', ['Panel.jpg', 'Panel_2.jpg', 'Panel_3.jpg', 'Other.jpg']))
        ->and($images->first()->is_main)->toBeTrue()->and($run->fresh()->status)->toBe(ImportRunStatus::Done)
        ->and($run->fresh()->processed_images)->toBe(2)->and($run->fresh()->failed_images)->toBe(0);
    $images->first()->forceFill(['source_type' => ProductImage::SOURCE_MANUAL])->save();
    $requests = count(Http::recorded());
    [$again, $repeat] = diskJob($product, diskUrl('Panel.jpg'));
    app()->call([$repeat, 'handle']);
    expect($product->images()->count())->toBe(4)->and(count(Http::recorded()))->toBe($requests)
        ->and($images->first()->fresh()->is_main)->toBeTrue();
});

test('partial series failure retains successful photos and finishes with source row diagnostics', function () {
    diskFake(failure: 'Panel_2.jpg');
    $product = Product::factory()->create();
    [$run, $job] = diskJob($product, diskUrl('Panel.jpg'));
    app()->call([$job, 'handle']);
    expect($product->images()->count())->toBe(2)->and($run->fresh()->status)->toBe(ImportRunStatus::Done)
        ->and($run->fresh()->failed_images)->toBe(1);
    $log = $run->logs()->whereNotNull('context->product_image_result_key')->firstOrFail();
    expect($log->context)->toMatchArray(['row' => 3, 'column' => 'G', 'result' => 'failed'])
        ->and($log->context['failed_sources'][0]['url'])->toBe(diskUrl('Panel_2.jpg'));
});

test('ambiguous series and directory listing failure keep the confirmed seed', function (bool $folderFailure) {
    diskFake(['Panel.jpg', 'Panel_2.jpg', 'Panel_2.png', 'Other.jpg'], folderFailure: $folderFailure);
    $result = app(ImageDownloadService::class)->productImageSources(diskUrl('Panel.jpg'));
    expect($result['urls'])->toBe([diskUrl('Panel.jpg')])->and($result['warnings'])->not->toBeEmpty();
})->with([false, true]);

test('public i file uses original download endpoint and vehicle binding without product gallery', function () {
    Http::fake([
        'https://cloud-api.yandex.net/*' => Http::response(['href' => 'https://files.example.test/car.png']),
        'https://files.example.test/car.png' => Http::response(test_image_binary('png', 800, 500), 200, ['Content-Type' => 'image/png']),
    ]);
    $quality = Mockery::mock(VehicleImageQuality::class)->makePartial();
    $quality->shouldReceive('assess')->andReturn(['state' => 'accepted']);
    $quality->shouldReceive('inherit')->once();
    app()->instance(VehicleImageQuality::class, $quality);
    $vehicle = VehicleGeneration::factory()->create();
    app(ImportImageDownloader::class)->downloadVehicleGenerationImage($vehicle, 'https://disk.yandex.ru/i/SyntheticFile');
    expect($vehicle->fresh()->image_source_url)->toBe('https://disk.yandex.ru/i/SyntheticFile')
        ->and(ProductImage::count())->toBe(0);
    Http::assertSent(fn ($r) => str_contains($r->url(), 'public_key=https%3A%2F%2Fdisk.yandex.ru%2Fi%2FSyntheticFile') && ! str_contains($r->url(), 'path='));
});

test('temporary API rate limit retries within a bound and invalid bytes never enter a gallery', function () {
    Http::fake([
        'https://cloud-api.yandex.net/*' => Http::sequence()->push('', 429)->push(['href' => 'https://files.example.test/not-image']),
        'https://files.example.test/not-image' => Http::response('not an image', 200, ['Content-Type' => 'image/jpeg']),
    ]);
    $product = Product::factory()->create();
    [$run, $job] = diskJob($product, 'https://disk.yandex.ru/i/SyntheticFile');
    app()->call([$job, 'handle']);
    expect($product->images()->count())->toBe(0)->and($product->fresh())->not->toBeNull()
        ->and($run->fresh()->status)->toBe(ImportRunStatus::Done)->and($run->fresh()->failed_images)->toBe(1);
    Http::assertSentCount(3);
});

test('a public directory is rejected before any ZIP download endpoint is requested', function () {
    Http::fake(['https://cloud-api.yandex.net/*' => Http::response(['type' => 'dir'])]);
    $product = Product::factory()->create();
    [$run, $job] = diskJob($product, 'https://disk.yandex.ru/d/FolderOnly');
    app()->call([$job, 'handle']);
    expect($product->fresh())->not->toBeNull()->and($product->images()->count())->toBe(0)
        ->and($run->fresh()->failed_images)->toBe(1)->and($run->fresh()->status)->toBe(ImportRunStatus::Done);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/download'));
});

test('unavailable or invalid individual images finish without deleting the product', function (string $case) {
    Http::fake(function ($request) use ($case) {
        if (str_starts_with($request->url(), 'https://cloud-api.yandex.net/')) {
            return Http::response(['href' => 'https://files.example.test/image']);
        }
        if ($case === 'timeout') {
            throw new ConnectionException('simulated timeout');
        }
        if ($case === 'mime') {
            return Http::response('plain text', 200, ['Content-Type' => 'text/plain']);
        }

        return Http::response('unavailable', (int) $case);
    });
    $product = Product::factory()->create();
    [$run, $job] = diskJob($product, 'https://disk.yandex.ru/i/SyntheticFile');
    app()->call([$job, 'handle']);
    expect($product->fresh())->not->toBeNull()->and($product->images()->count())->toBe(0)
        ->and($run->fresh()->failed_images)->toBe(1)->and($run->fresh()->status)->toBe(ImportRunStatus::Done);
})->with(['403', '404', '429', '500', 'timeout', 'mime']);

test('real database queue retries partial series three times then releases the next source and finalizes', function () {
    config(['queue.default' => 'database']);
    Queue::swap(Queue::getFacadeRoot()->queue);
    diskFake(failure: 'Panel_2.jpg');
    $product = Product::factory()->create();
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::ProcessingImages, 'total_rows' => 1, 'processed_rows' => 1,
        'queued_images' => 0, 'processed_images' => 0, 'failed_images' => 0]);
    $tasks = app(ImportImageTasks::class);
    $tasks->enqueue($run, 'product', $product->id, diskUrl('Panel.jpg'), preserveMain: true, sourceContext: ['row' => 3, 'column' => 'G']);
    $first = new DownloadProductImageJob($product->id, diskUrl('Panel.jpg'), $run->id, true);
    $key = $tasks->spec($first, 'product')['key'];
    $tasks->enqueue($run, 'product', $product->id, diskUrl('Other.jpg'), preserveMain: true,
        sourceContext: ['row' => 3, 'column' => 'G', 'previous_task_key' => $key]);
    for ($step = 0; $step < 20 && $run->fresh()->status !== ImportRunStatus::Done; $step++) {
        $job = Queue::connection('database')->pop('imports-images');
        if ($job) {
            $job->fire();
        } else {
            $this->travel(61)->seconds();
        }
    }
    expect($run->fresh()->status)->toBe(ImportRunStatus::Done)->and($run->fresh()->queued_images)->toBe(2)
        ->and($run->fresh()->processed_images)->toBe(1)->and($run->fresh()->failed_images)->toBe(1)
        ->and($tasks->task($run, $key)->context['image_task']['attempts'])->toBe(3)
        ->and($product->images()->orderBy('position')->pluck('source_url')->all())->toBe(array_map('diskUrl', ['Panel.jpg', 'Panel_3.jpg', 'Other.jpg']))
        ->and(DB::table('jobs')->count())->toBe(0);
});

test('a dependent photo task parks during pause instead of waiting forever for its predecessor', function () {
    $product = Product::factory()->create();
    [$run, $first] = diskJob($product, diskUrl('Panel.jpg'));
    $tasks = app(ImportImageTasks::class);
    $key = $tasks->spec($first, 'product')['key'];
    $tasks->enqueue($run, 'product', $product->id, diskUrl('Other.jpg'), preserveMain: true,
        sourceContext: ['previous_task_key' => $key]);
    $second = Queue::pushed(DownloadProductImageJob::class)->last();
    app(ImportStatusService::class)->pause($run);
    expect($tasks->start($second, 'product')['state'])->toBe('parked');
    Http::assertNothingSent();
});

test('a numbered source always imports base first and the first success owns main unless manual', function (bool $baseFails, bool $manual) {
    diskFake(failure: $baseFails ? 'Panel.jpg' : null);
    $product = Product::factory()->create();
    if ($manual) {
        Storage::disk('public')->put('manual.png', test_image_binary('png', 40, 40));
        $manualImage = $product->images()->create(['disk' => 'public', 'path' => 'manual.png', 'source_type' => ProductImage::SOURCE_MANUAL,
            'is_main' => true, 'is_visible' => true, 'position' => 0]);
    }
    [$run, $job] = diskJob($product, diskUrl('Panel_3.jpg'));
    app()->call([$job, 'handle']);
    $expected = $baseFails ? ['Panel_2.jpg', 'Panel_3.jpg'] : ['Panel.jpg', 'Panel_2.jpg', 'Panel_3.jpg'];
    expect($product->images()->where('source_type', ProductImage::SOURCE_IMPORT)->orderBy('position')->pluck('source_url')->all())
        ->toBe(array_map('diskUrl', $expected));
    $main = $product->images()->where('is_main', true)->sole();
    if ($manual) {
        expect($main->id)->toBe($manualImage->id)->and($main->source_type)->toBe(ProductImage::SOURCE_MANUAL);
    } else {
        expect($main->source_url)->toBe(diskUrl($expected[0]));
    }
})->with([[false, false], [true, false], [false, true], [true, true]]);

test('unreachable public IPv6 falls back to a pinned IPv4 and retains redirect screening', function (bool $privateRedirect, string $failure) {
    app(ImageDownloadService::class)->shouldReceive('resolveImageHost')->with('dual.example.test')
        ->andReturn(['2606:4700:4700::1111', '8.8.8.8']);
    $attempts = [];
    Http::fake(function ($request, $options) use (&$attempts, $privateRedirect, $failure) {
        $attempts[] = $options['curl'][CURLOPT_RESOLVE];
        expect($options['allow_redirects'])->toBeFalse()->and($options['proxy'])->toBe('');
        if ($options['curl'][CURLOPT_IPRESOLVE] === CURL_IPRESOLVE_V6) {
            if ($failure === '5xx') {
                return Http::response('route unavailable', 500);
            }
            throw new ConnectionException('IPv6 network unreachable');
        }
        expect($options['curl'][CURLOPT_IPRESOLVE])->toBe(CURL_IPRESOLVE_V4);

        return $privateRedirect ? Http::response('', 302, ['Location' => 'http://127.0.0.1/private'])
            : Http::response(test_image_binary('png', 32, 24), 200, ['Content-Type' => 'image/png']);
    });
    $download = fn () => app(ImageDownloadService::class)->download('https://dual.example.test/image.png', 'product_gallery', 'test');
    if ($privateRedirect) {
        expect($download)->toThrow(InvalidArgumentException::class, 'непубличные');
    } else {
        expect(Storage::disk('public')->exists($download()->path))->toBeTrue();
    }
    expect($attempts)->toBe([['dual.example.test:443:[2606:4700:4700::1111]'], ['dual.example.test:443:8.8.8.8']]);
})->with([[false, 'connection'], [true, 'connection'], [false, '5xx'], [true, '5xx']]);

test('a mixed public IPv6 and private IPv4 DNS answer cannot use fallback', function () {
    app(ImageDownloadService::class)->shouldReceive('resolveImageHost')->with('mixed.example.test')
        ->andReturn(['2606:4700:4700::1111', '192.168.1.1']);
    expect(fn () => app(ImageDownloadService::class)->download('https://mixed.example.test/image.png', 'product_gallery', 'test'))
        ->toThrow(InvalidArgumentException::class, 'непубличные');
    Http::assertNothingSent();
});
