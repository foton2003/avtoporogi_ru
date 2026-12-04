<?php

use App\Models\PartType;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Services\Media\DefaultProductImageService;
use App\Services\Media\ProductGalleryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('public');
    $type = PartType::factory()->create(['default_image_key' => 'porog']);
    $this->product = Product::factory()->forPartType($type)->create();
    $this->gallery = app(ProductGalleryService::class);
    $this->default = $this->gallery->ensureDefaultImage($this->product);
});

function storedRealGalleryImage(Product $product, int $position = 1, array $attributes = []): ProductImage
{
    $path = 'uploads/products/'.$product->id.'/real-'.$position.'.webp';
    $bytes = test_image_binary('webp', 30 + $position, 24);
    Storage::disk('public')->put($path, $bytes);

    return ProductImage::factory()->forProduct($product)->create($attributes + [
        'path' => $path, 'position' => $position, 'source_type' => ProductImage::SOURCE_IMPORT,
        'mime' => 'image/webp', 'checksum' => hash('sha256', $bytes), 'is_visible' => true, 'is_main' => false,
    ]);
}

test('a default alone stays visible and main without gallery updates', function (): void {
    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->gallery->synchronizeDefaultVisibility($this->product);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    expect(collect($queries)->filter(fn ($q) => str_starts_with(strtolower($q['query']), 'update')))->toHaveCount(0)
        ->and($this->default->refresh()->is_visible)->toBeTrue()
        ->and($this->default->is_main)->toBeTrue();
});

test('one or three stored real photographs replace defaults without deleting rows or files', function (int $count): void {
    $real = collect(range(1, $count))->map(fn ($position) => storedRealGalleryImage($this->product, $position));
    $files = Storage::disk('public')->allFiles();
    $this->gallery->synchronizeDefaultVisibility($this->product);
    expect($this->default->refresh()->is_visible)->toBeFalse()->and($this->default->is_main)->toBeFalse()
        ->and($this->product->visibleImages()->pluck('id')->all())->toBe($real->pluck('id')->all())
        ->and($this->product->images()->count())->toBe($count + 1)
        ->and($this->product->mainImage()->value('id'))->toBe($real->first()->id)
        ->and($this->product->images()->where('is_main', true)->count())->toBe(1)
        ->and(Storage::disk('public')->allFiles())->toBe($files);
})->with([1, 3]);

test('synchronization preserves reordered images and the selected visible real main', function (string $source): void {
    $first = storedRealGalleryImage($this->product, 20);
    $selected = storedRealGalleryImage($this->product, 30, ['is_main' => true, 'source_type' => $source]);
    $last = storedRealGalleryImage($this->product, 10);
    $before = $this->product->images()->pluck('position', 'id')->all();
    $this->gallery->synchronizeDefaultVisibility($this->product);
    expect($this->product->images()->pluck('position', 'id')->all())->toBe($before)
        ->and($this->product->visibleImages()->pluck('id')->all())->toBe([$last->id, $first->id, $selected->id])
        ->and($this->product->mainImage()->value('id'))->toBe($selected->id)
        ->and($selected->refresh()->source_type)->toBe($source)
        ->and($selected->is_visible)->toBeTrue();
})->with([ProductImage::SOURCE_MANUAL, ProductImage::SOURCE_IMPORT]);

test('a gallery without a real main chooses position then id and clears hidden invalid mains', function (): void {
    $later = storedRealGalleryImage($this->product, 20);
    $first = storedRealGalleryImage($this->product, 2);
    $tied = storedRealGalleryImage($this->product, 3);
    DB::table('product_images')->where('id', $tied->id)->update(['position' => 2]);
    DB::table('product_images')->where('id', $later->id)->update(['is_main' => true, 'is_visible' => false]);
    $this->gallery->synchronizeDefaultVisibility($this->product);
    expect($this->product->mainImage()->value('id'))->toBe($first->id)
        ->and($this->product->images()->where('is_main', true)->count())->toBe(1)
        ->and($later->refresh()->is_visible)->toBeFalse();
});

test('hidden missing and unsupported real files never hide the default', function (string $state): void {
    $image = storedRealGalleryImage($this->product);
    if ($state === 'hidden') {
        $image->forceFill(['is_visible' => false])->save();
    } elseif ($state === 'missing') {
        Storage::disk('public')->delete($image->path);
    } else {
        $image->forceFill(['disk' => 'local'])->saveQuietly();
    }
    $this->gallery->synchronizeDefaultVisibility($this->product);
    expect($this->default->refresh()->is_visible)->toBeTrue()->and($this->default->is_main)->toBeTrue()
        ->and($image->refresh()->is_main)->toBeFalse();
})->with(['hidden', 'missing', 'private_disk']);

test('a hidden default recovers as working cover when real files disappear', function (): void {
    $image = storedRealGalleryImage($this->product);
    $this->gallery->synchronizeDefaultVisibility($this->product);
    Storage::disk('public')->delete($image->path);
    $this->gallery->synchronizeDefaultVisibility($this->product);
    expect($this->default->refresh()->is_visible)->toBeTrue()->and($this->default->is_main)->toBeTrue()
        ->and($image->refresh()->is_main)->toBeFalse()
        ->and($this->product->images()->count())->toBe(2);
});

test('repeat synchronization and default ensuring issue no updates or duplicate rows', function (): void {
    storedRealGalleryImage($this->product);
    $this->gallery->synchronizeDefaultVisibility($this->product);
    $before = $this->product->images()->get()->map->getRawOriginal()->all();
    $this->product->load(['partType', 'category', 'defaultVariant']);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->gallery->synchronizeDefaultVisibility($this->product);
    $syncQueries = DB::getQueryLog();
    $this->gallery->ensureDefaultImage($this->product);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    expect(collect($syncQueries)->filter(fn ($q) => str_starts_with(strtolower($q['query']), 'select')))->toHaveCount(2)
        ->and(collect($queries)->filter(fn ($q) => str_starts_with(strtolower($q['query']), 'update')))->toHaveCount(0)
        ->and($this->product->images()->get()->map->getRawOriginal()->all())->toBe($before)
        ->and($this->default->refresh()->is_visible)->toBeFalse();
});

test('all historical default references are hidden but explicit admin default selection still works', function (): void {
    $legacy = ProductImage::factory()->forProduct($this->product)->create([
        'path' => $this->default->path, 'disk' => DefaultProductImageService::DISK,
        'source_type' => ProductImage::SOURCE_DEFAULT, 'is_default' => true, 'is_visible' => true,
    ]);
    storedRealGalleryImage($this->product);
    $this->gallery->synchronizeDefaultVisibility($this->product);
    expect($this->default->refresh()->is_visible)->toBeFalse()->and($legacy->refresh()->is_visible)->toBeFalse();
    $main = $this->gallery->makeDefaultMain($this->product);
    expect($main->is_visible)->toBeTrue()->and($main->is_main)->toBeTrue()
        ->and($this->product->images()->where('is_main', true)->count())->toBe(1);
});

test('the storefront product gallery exposes exactly three real photographs', function (): void {
    ProductVariant::factory()->forProduct($this->product)->default()->create(['is_active' => true, 'price' => 100]);
    $real = collect(range(1, 3))->map(fn ($position) => storedRealGalleryImage($this->product, $position));
    $this->gallery->synchronizeDefaultVisibility($this->product);
    $this->withoutVite()->get(route('products.show', $this->product->slug))
        ->assertOk()->assertViewHas('gallery', fn ($gallery) => $gallery->count() === 3
            && $gallery->pluck('url')->all() === $real->map(fn ($image) => $image->url)->all());
});

test('ensuring historical default metadata cannot replace a selected real main', function (): void {
    storedRealGalleryImage($this->product, 1);
    $selected = storedRealGalleryImage($this->product, 2, ['is_main' => true]);
    DB::table('product_images')->where('id', $this->default->id)->update(['is_main' => true, 'is_visible' => true, 'alt' => null]);
    $this->gallery->ensureDefaultImage($this->product);
    expect($this->default->refresh()->is_visible)->toBeFalse()->and($this->default->is_main)->toBeFalse()
        ->and($selected->refresh()->is_main)->toBeTrue();
});

test('every default representation is hidden when a visible real file is present', function (): void {
    $defaults = collect([
        ['source_type' => ProductImage::SOURCE_DEFAULT, 'is_default' => false, 'disk' => 'public'],
        ['source_type' => ProductImage::SOURCE_MANUAL, 'is_default' => true, 'disk' => 'public'],
        ['source_type' => ProductImage::SOURCE_MANUAL, 'is_default' => false, 'disk' => DefaultProductImageService::DISK],
        ['source_type' => ProductImage::SOURCE_MANUAL, 'is_default' => false, 'disk' => 'public', 'path' => DefaultProductImageService::DIRECTORY.'/legacy.webp'],
    ])->map(function (array $flags): ProductImage {
        $image = ProductImage::factory()->forProduct($this->product)->create([
            'source_type' => ProductImage::SOURCE_DEFAULT, 'is_default' => true,
            'disk' => DefaultProductImageService::DISK, 'path' => $this->default->path,
        ]);
        DB::table('product_images')->where('id', $image->id)->update($flags + ['is_main' => true, 'is_visible' => true]);

        return $image;
    })->push($this->default);
    $real = storedRealGalleryImage($this->product);
    $this->gallery->synchronizeDefaultVisibility($this->product);
    foreach ($defaults as $default) {
        expect($default->refresh()->is_main)->toBeFalse()->and($default->is_visible)->toBeFalse();
    }
    $this->gallery->ensureDefaultImage($this->product);
    foreach ($defaults as $default) {
        expect($default->refresh()->is_main)->toBeFalse()->and($default->is_visible)->toBeFalse();
    }
    expect($real->refresh()->is_main)->toBeTrue()->and($real->is_visible)->toBeTrue();
});
