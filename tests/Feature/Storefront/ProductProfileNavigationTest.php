<?php

use App\Models\PartType;
use App\Models\Product;
use App\Models\ProductCharacteristic;
use App\Models\ProductFitment;
use App\Models\ProductOptionGroup;
use App\Models\ProductOptionValue;
use App\Models\ProductVariant;
use App\Models\ProductVariantOptionValue;
use App\Models\VehicleGeneration;
use App\Models\VehicleMake;
use App\Models\VehicleModel;
use App\Services\Catalog\PartTypeTreeService;
use App\Services\Catalog\ProductProfileNavigation;
use Database\Seeders\PartTypeSeeder;
use Database\Seeders\ProductCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

// A fresh in-memory connection per test: additive migrations only, no database resets.
beforeEach(function (): void {
    expect(app()->environment())->toBe('testing');
    expect(DB::getDriverName())->toBe('sqlite')->and(DB::connection()->getDatabaseName())->toBe(':memory:');
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    Storage::fake('public');
    Http::preventStrayRequests();
    $this->seed([ProductCatalogSeeder::class, PartTypeSeeder::class]);
});

function profileProduct(string $group, string $child, VehicleGeneration $generation, ?string $note = null): Product
{
    $tree = app(PartTypeTreeService::class);
    $type = PartType::where('full_slug', $tree->slugForTitle($group).'/'.$tree->slugForTitle($child))->firstOrFail();
    $product = Product::factory()->forPartType($type)->withDefaultVariant()->create(['title' => 'Без названия вида '.bin2hex(random_bytes(4))]);
    ProductFitment::factory()->forProduct($product)->forVehicleGeneration($generation)->primary()->create(['note' => $note]);

    return $product;
}

function profileLinks(Product $product): array
{
    $product->load('partType', 'fitments');

    return app(ProductProfileNavigation::class)->links($product, $product->fitments->first());
}

test('profile navigation switches real threshold pages and keeps canonical and cart inputs', function (): void {
    $generation = VehicleGeneration::factory()->create();
    $standard = profileProduct('Порог', 'Стандартный', $generation);
    $large = profileProduct('Порог', 'Увеличенный', $generation);
    $profile = ProductOptionGroup::factory()->create(['title' => 'Профиль', 'code' => 'profile']);
    $value = ProductOptionValue::factory()->forGroup($profile)->create(['title' => 'Увеличенный']);
    $variant = $large->variants()->first();
    ProductVariantOptionValue::factory()->create(['product_variant_id' => $variant->id,
        'product_option_group_id' => $profile->id, 'product_option_value_id' => $value->id]);
    $variant->update(['stock_quantity' => 10]);
    $material = ProductOptionGroup::factory()->create(['title' => 'Материал', 'code' => 'material']);
    $steel = ProductOptionValue::factory()->forGroup($material)->create(['title' => 'Сталь']);
    $zinc = ProductOptionValue::factory()->forGroup($material)->create(['title' => 'Оцинковка']);
    $second = ProductVariant::factory()->forProduct($large)->create(['price' => 4500, 'stock_quantity' => 10]);
    foreach ([[$variant, $steel], [$second, $zinc], [$second, $value]] as [$v, $option]) {
        ProductVariantOptionValue::factory()->create(['product_variant_id' => $v->id,
            'product_option_group_id' => $option->product_option_group_id, 'product_option_value_id' => $option->id]);
    }
    ProductCharacteristic::factory()->create(['product_id' => $large->id, 'name' => 'Толщина металла', 'value' => '1.2', 'unit' => 'мм']);
    $before = $variant->getRawOriginal();
    $response = $this->get(route('products.show', $large->slug))->assertOk();
    if ($path = getenv('PROFILE_NAVIGATION_HTML')) {
        file_put_contents($path, $response->getContent());
    }
    $response->assertSee('Материал')->assertSee('Толщина металла')->assertSee('1.2');
    $links = $response->viewData('profileNavigation');
    expect(array_column($links, 'label'))->toBe(['Стандартный', 'Увеличенный'])
        ->and(array_column($links, 'active'))->toBe([false, true]);
    $response->assertSee('class="part-profile-links"', false)->assertSee('aria-current="page"', false)
        ->assertSee('href="'.e($links[0]['url']).'"', false)
        ->assertSee('<link rel="canonical" href="'.route('products.show', $large->slug).'">', false)
        ->assertSee('data-selected-variant', false)->assertSee('data-product-option', false)
        ->assertSee('data-variant-matrix', false)->assertSee('data-add-to-cart', false);
    $other = $this->get($links[0]['url'])->assertOk();
    if ($path = getenv('PROFILE_NAVIGATION_HTML')) {
        file_put_contents($path.'.other.html', $other->getContent());
    }
    expect(array_column($other->viewData('profileNavigation'), 'active'))->toBe([true, false]);
    expect($variant->fresh()->getRawOriginal())->toBe($before);
    $this->postJson(route('cart.items.store'), ['product_variant_id' => $variant->id, 'quantity' => 1])
        ->assertCreated()->assertJsonPath('item.product_variant_id', $variant->id);
});

test('a lone supported type keeps one active link even without fitments', function (bool $hasFitment): void {
    $product = profileProduct('Порог', 'Стандартный', VehicleGeneration::factory()->create());
    if (! $hasFitment) {
        $product->fitments()->delete();
    }
    $links = $this->get(route('products.show', $product->slug))->assertOk()->viewData('profileNavigation');
    expect($links)->toHaveCount(1)->and($links[0]['active'])->toBeTrue();
})->with([true, false]);

test('supported groups link only their own catalog types independent of product titles', function (string $group, array $children): void {
    $generation = VehicleGeneration::factory()->create();
    $products = collect($children)->map(fn ($child) => profileProduct($group, $child, $generation));
    foreach (['Порог' => 'Стандартный', 'Арка' => 'Задняя', 'Пенка' => 'Задней двери'] as $other => $child) {
        if ($other !== $group) {
            profileProduct($other, $child, $generation);
        }
    }
    expect(array_column(profileLinks($products->first()), 'label'))->toBe($children);
})->with([
    ['Порог', ['Стандартный', 'Увеличенный']],
    ['Арка', ['Задняя', 'Передняя', 'Внутренняя задняя', 'Внутренняя передняя']],
    ['Пенка', ['Задней двери', 'Передней двери', 'Багажника']],
]);

test('foreign make model generation body platform restyling and fitment restrictions never mix', function (string $difference): void {
    $make = VehicleMake::factory()->create();
    $model = VehicleModel::factory()->forMake($make)->create(['title' => 'A6']);
    $generation = VehicleGeneration::factory()->forVehicleModel($model)->create(['title' => 'C4', 'years_label' => '1994–1997', 'body' => 'Универсал 5 дв.', 'platform' => 'C4', 'restyling' => 'до']);
    $current = profileProduct('Порог', 'Стандартный', $generation);
    $attrs = ['title' => 'C4', 'years_label' => '1994–1997', 'body' => 'Универсал 5 дв.', 'platform' => 'C4', 'restyling' => 'до'];
    $otherModel = $model;
    if ($difference === 'make') {
        $otherModel = VehicleModel::factory()->create(['title' => 'A6']);
    } elseif ($difference === 'model') {
        $otherModel = VehicleModel::factory()->forMake($make)->create(['title' => 'A8']);
    } elseif ($difference !== 'note') {
        $attrs[$difference] = 'другое';
    }
    $other = $difference === 'note' ? $generation : VehicleGeneration::factory()->forVehicleModel($otherModel)->create($attrs);
    profileProduct('Порог', 'Увеличенный', $other, $difference === 'note' ? 'Только специальное исполнение' : null);
    expect(profileLinks($current))->toHaveCount(1);
})->with(['make', 'model', 'title', 'body', 'platform', 'restyling', 'note']);

test('unpublished and unavailable target pages are excluded', function (string $state): void {
    $generation = VehicleGeneration::factory()->create();
    $current = profileProduct('Порог', 'Стандартный', $generation);
    $target = profileProduct('Порог', 'Увеличенный', $generation);
    match ($state) {
        'draft' => DB::table('products')->where('id', $target->id)->update(['status' => 'draft']),
        'archived' => DB::table('products')->where('id', $target->id)->update(['status' => 'archived']),
        'deleted' => DB::table('products')->where('id', $target->id)->update(['deleted_at' => now()]),
        'category' => DB::table('product_categories')->where('id', $target->product_category_id)->update(['is_active' => false]),
        'type' => DB::table('part_types')->where('id', $target->part_type_id)->update(['is_active' => false]),
        'variant' => $target->variants()->update(['is_active' => false]),
    };
    expect(profileLinks($current))->toHaveCount(1);
    $this->get(route('products.show', $target->slug))->assertNotFound();
})->with(['draft', 'archived', 'deleted', 'category', 'type', 'variant']);

test('multiple fitments retain the selected vehicle context across profile links', function (): void {
    $a = VehicleGeneration::factory()->create();
    $b = VehicleGeneration::factory()->create();
    $current = profileProduct('Порог', 'Стандартный', $a);
    ProductFitment::factory()->forProduct($current)->forVehicleGeneration($b)->create(['note' => null]);
    $forA = profileProduct('Порог', 'Увеличенный', $a);
    $forB = profileProduct('Порог', 'Увеличенный', $b);
    ProductFitment::factory()->forProduct($forB)->forVehicleGeneration($a)->create(['note' => null]);
    $forB->fitments()->where('vehicle_generation_id', $b->id)->update(['is_primary' => true]);
    $forB->fitments()->where('vehicle_generation_id', $a->id)->update(['is_primary' => false]);
    $links = $this->get(route('products.show', ['productSlug' => $current->slug, 'generation' => $b->id]))->assertOk()->viewData('profileNavigation');
    expect($links[1]['url'])->toBe(route('products.show', ['productSlug' => $forB->slug, 'generation' => $b->id]));
    $back = $this->get($links[1]['url'])->assertOk()->viewData('profileNavigation');
    expect($back[0]['url'])->toContain('generation='.$b->id)->and($back[1]['active'])->toBeTrue();
    $default = $this->get(route('products.show', $current->slug))->assertOk()->viewData('profileNavigation');
    expect($default[1]['url'])->toContain($forA->slug);
    foreach (['999999', '0', 'invalid', ['1']] as $id) {
        $this->get(route('products.show', ['productSlug' => $current->slug, 'generation' => $id]))->assertNotFound();
    }
});

test('duplicate candidates produce one button per type with a bounded query count', function (): void {
    $generation = VehicleGeneration::factory()->create();
    $current = profileProduct('Порог', 'Стандартный', $generation);
    $first = profileProduct('Порог', 'Увеличенный', $generation);
    $current->load('partType', 'fitments');
    $counts = [];
    $pageCounts = [];
    foreach ([0, 12] as $extra) {
        for ($i = 0; $i < $extra; $i++) {
            profileProduct('Порог', 'Увеличенный', $generation);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $links = app(ProductProfileNavigation::class)->links($current, $current->fitments->first());
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $counts[] = count($queries);
        expect($links)->toHaveCount(2)->and($links[1]['url'])->toContain($first->slug);
        expect(collect($queries)->every(fn ($q) => str_starts_with(strtolower($q['query']), 'select')))->toBeTrue();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('products.show', $current->slug))->assertOk();
        $pageCounts[] = count(DB::getQueryLog());
        DB::disableQueryLog();
    }
    expect($counts[1])->toBe($counts[0])->toBeLessThanOrEqual(4);
    expect($pageCounts[1])->toBeLessThanOrEqual($pageCounts[0] + 2);
    if ($path = getenv('PROFILE_NAVIGATION_QUERY_REPORT')) {
        file_put_contents($path, json_encode(['candidate_counts' => [1, 13], 'navigation_queries' => $counts, 'page_queries' => $pageCounts], JSON_PRETTY_PRINT));
    }
});
