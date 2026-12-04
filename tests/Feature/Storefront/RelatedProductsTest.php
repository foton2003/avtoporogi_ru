<?php

use App\Models\CatalogConfiguration;
use App\Models\PartType;
use App\Models\Product;
use App\Models\ProductFitment;
use App\Models\ProductOptionGroup;
use App\Models\ProductOptionTemplate;
use App\Models\ProductOptionValue;
use App\Models\ProductVariant;
use App\Models\ProductVariantOptionValue;
use App\Models\VehicleGeneration;
use App\Models\VehicleModel;
use App\Services\Catalog\CatalogConfigurations;
use App\Services\Catalog\RelatedProducts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RelatedProductsDatabase;
use Tests\Support\RelatedProductsFixture;

beforeEach(function (): void {
    expect(app()->environment())->toBe('testing');
    RelatedProductsDatabase::prepare();
    RelatedProductsFixture::types();
    $this->withoutVite();
    Storage::fake('public');
    Http::preventStrayRequests();
    $this->generation = VehicleGeneration::factory()->create(['body' => 'sedan']);
});

function relatedFixture(string $path, VehicleGeneration $generation, array $attributes = [], ?string $note = null): Product
{
    return RelatedProductsFixture::product($path, $generation, $attributes, $note);
}

afterEach(fn () => RelatedProductsDatabase::finish());

function relatedIds(Product $product): array
{
    $product->load('partType', 'fitments.generation.model.make');

    return app(RelatedProducts::class)->forProduct($product)->pluck('id')->all();
}

test('only the fixed ordered types are recommended regardless of titles or categories', function (string $sourcePath, array $expectedPaths): void {
    $source = relatedFixture($sourcePath, $this->generation);
    $products = [];
    foreach (['porog/standartnyi', 'porog/uvelichennyi', 'usilitel', 'soedinitel', 'tortsevaia-zaglushka',
        'arka/zadniaia', 'arka/peredniaia', 'arka/vnutrenniaia-zadniaia', 'arka/vnutrenniaia-peredniaia',
        'arka/vnutrenniaia-universalnaia', 'baraban', 'arka/vnutrenniaia', 'lonzheron'] as $path) {
        $products[$path] = relatedFixture($path, $this->generation, ['title' => 'Одинаковое название']);
    }
    expect(relatedIds($source))->toBe(array_map(fn ($p) => $products[$p]->id, $expectedPaths));
})->with([
    ['porog/standartnyi', ['usilitel', 'soedinitel', 'tortsevaia-zaglushka']],
    ['porog/uvelichennyi', ['usilitel', 'soedinitel', 'tortsevaia-zaglushka']],
    ['arka/zadniaia', ['arka/vnutrenniaia-zadniaia', 'arka/peredniaia', 'baraban']],
    ['arka/peredniaia', ['arka/vnutrenniaia-peredniaia', 'arka/zadniaia']],
    ['lonzheron', []], ['usilitel', []], ['arka/vnutrenniaia', []],
]);

test('empty block has neither heading nor container and one match renders one card', function (): void {
    $source = relatedFixture('porog/standartnyi', $this->generation);
    $this->get(route('products.show', $source->slug))->assertOk()
        ->assertDontSee('С этим товаром покупают')->assertDontSee('class="part-related"', false);
    $match = relatedFixture('usilitel', $this->generation);
    $response = $this->get(route('products.show', $source->slug))->assertOk()->assertSee('С этим товаром покупают');
    expect($response->viewData('related')->pluck('id')->all())->toBe([$match->id]);
    expect(substr_count($response->getContent(), '<li class="related-grid__item">'))->toBe(1);
});

test('does not mix models generations makes or bodies', function (string $difference): void {
    $source = relatedFixture('porog/standartnyi', $this->generation);
    $model = $this->generation->model;
    $other = match ($difference) {
        'model' => VehicleGeneration::factory()->create(['vehicle_model_id' => VehicleModel::factory()->create(['vehicle_make_id' => $model->vehicle_make_id])->id, 'body' => 'sedan']),
        'make' => VehicleGeneration::factory()->create(['vehicle_model_id' => VehicleModel::factory()->create(['title' => $model->title])->id, 'body' => 'sedan']),
        'body' => VehicleGeneration::factory()->create(['vehicle_model_id' => $model->id, 'title' => $this->generation->title, 'body' => 'wagon']),
        default => VehicleGeneration::factory()->create(['vehicle_model_id' => $model->id, 'body' => 'sedan']),
    };
    relatedFixture('usilitel', $other);
    expect(relatedIds($source))->toBe([]);
})->with(['model', 'generation', 'make', 'body']);

test('unknown body and free text limitations fail closed', function (string $restriction): void {
    if ($restriction === 'body') {
        $this->generation->update(['body' => null]);
    }
    $source = relatedFixture('porog/standartnyi', $this->generation, [], $restriction === 'source note' ? 'Только 3 двери' : null);
    relatedFixture('usilitel', $this->generation, [], $restriction === 'candidate note' ? 'Только 5 дверей' : null);
    expect(relatedIds($source))->toBe([]);
})->with(['body', 'source note', 'candidate note']);

test('multiple fitments use the actual intersection and do not duplicate a card', function (): void {
    $source = relatedFixture('porog/standartnyi', $this->generation);
    $other = VehicleGeneration::factory()->create(['body' => 'wagon']);
    $match = relatedFixture('usilitel', $other);
    foreach ([$source, $match] as $product) {
        $generation = $product->id === $source->id ? $other : $this->generation;
        ProductFitment::factory()->forProduct($product)->forVehicleGeneration($generation)->create(['note' => null]);
    }
    expect(relatedIds($source))->toBe([$match->id])->not->toContain($source->id);
});

test('unavailable products and variants are excluded', function (string $unavailable): void {
    $source = relatedFixture('porog/standartnyi', $this->generation);
    $candidate = relatedFixture('usilitel', $this->generation);
    match ($unavailable) {
        'archived' => $candidate->update(['status' => 'archived']),
        'draft' => $candidate->update(['status' => 'draft']),
        'deleted' => $candidate->delete(),
        'type' => $candidate->partType->update(['is_active' => false]),
        'variant' => $candidate->variants()->update(['is_active' => false]),
        'stock' => $candidate->variants()->update(['stock_status' => 'out_of_stock']),
        'quantity' => $candidate->variants()->update(['stock_quantity' => 0]),
        'price' => $candidate->variants()->update(['price' => 0]),
    };
    expect(relatedIds($source))->toBe([]);
})->with(['archived', 'draft', 'deleted', 'type', 'variant', 'stock', 'quantity', 'price']);

test('available nondefault variant supplies the card price', function (): void {
    $source = relatedFixture('porog/standartnyi', $this->generation);
    $candidate = relatedFixture('usilitel', $this->generation);
    $candidate->variants()->update(['stock_quantity' => 0]);
    ProductVariant::factory()->forProduct($candidate)->create(['stock_quantity' => 5, 'price' => 1234]);
    expect(relatedIds($source))->toBe([$candidate->id]);
    expect(app(RelatedProducts::class)->forProduct($source)->first()->price)->toBe('1 234');
});

test('order uses position title then id and one product per type', function (): void {
    $source = relatedFixture('porog/standartnyi', $this->generation);
    relatedFixture('usilitel', $this->generation, ['position' => 2]);
    relatedFixture('usilitel', $this->generation, ['position' => 1, 'title' => 'Б']);
    $winner = relatedFixture('usilitel', $this->generation, ['position' => 1, 'title' => 'А']);
    relatedFixture('usilitel', $this->generation, ['position' => 1, 'title' => 'А']);
    expect(relatedIds($source))->toBe([$winner->id])->and(relatedIds($source))->toBe([$winner->id]);
});

test('drum uses the actual catalogue type without substituting universal inner arches', function (): void {
    $source = relatedFixture('arka/zadniaia', $this->generation);
    relatedFixture('arka/vnutrenniaia-universalnaia', $this->generation);
    expect(relatedIds($source))->toBe([]);
    $drum = relatedFixture('baraban', $this->generation);
    expect(relatedIds($source))->toBe([$drum->id]);
});

test('other types execute no recommendation queries', function (): void {
    $source = relatedFixture('lonzheron', $this->generation)->load('partType', 'fitments.generation.model.make');
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect(app(RelatedProducts::class)->forProduct($source))->toBeEmpty();
    expect(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();
});

test('eager loading keeps query count constant as candidates grow', function (): void {
    $source = relatedFixture('porog/standartnyi', $this->generation)->load('partType', 'fitments.generation.model.make');
    $richCandidate = function (string $path): Product {
        $candidate = relatedFixture($path, $this->generation);
        $candidate->update(['product_category_id' => $candidate->partType->product_category_id]);
        $group = ProductOptionGroup::where('code', 'material')->first()
            ?? ProductOptionGroup::factory()->create(['code' => 'material']);
        $value = $group->values()->where('code', 'steel')->first()
            ?? ProductOptionValue::factory()->forGroup($group)->create(['code' => 'steel']);
        $variant = $candidate->variants()->first();
        ProductVariantOptionValue::factory()->create([
            'product_variant_id' => $variant->id, 'product_option_group_id' => $group->id,
            'product_option_value_id' => $value->id,
        ]);
        $signature = app(CatalogConfigurations::class)->signature($variant->load('optionValues.group'));
        $configuration = CatalogConfiguration::firstOrCreate([
            'part_type_id' => $candidate->part_type_id, 'signature' => $signature,
        ], [
            'product_option_template_id' => ProductOptionTemplate::factory()->create()->id,
            'options' => ['material' => 'steel'], 'price' => 1000, 'is_active' => true,
        ]);
        $candidate->forceFill(['configuration_managed' => true])->save();
        $variant->update(['catalog_configuration_id' => $configuration->id]);
        $candidate->images()->create(['path' => 'test.jpg', 'is_main' => true, 'is_visible' => true]);

        return $candidate;
    };
    $richCandidate('usilitel');
    $measure = function () use ($source): array {
        DB::enableQueryLog();
        DB::flushQueryLog();
        app(RelatedProducts::class)->forProduct($source);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return $queries;
    };
    $measure(); // Warm schema/visibility caches.
    $one = $measure();
    foreach (['soedinitel', 'tortsevaia-zaglushka', 'usilitel', 'usilitel'] as $path) {
        $richCandidate($path);
    }
    $many = $measure();
    expect(count($many))->toBe(count($one))->toBe(9);
    expect(collect($many)->filter(fn ($q) => preg_match('/from [`"]products[`"]/', $q['query']) === 1 && str_contains($q['query'], 'limit 48')))->toHaveCount(1);
});

test('unlisted product page hides the whole block even with compatible products', function (): void {
    $source = relatedFixture('lonzheron', $this->generation);
    relatedFixture('usilitel', $this->generation);
    $this->get(route('products.show', $source->slug))->assertOk()
        ->assertDontSee('С этим товаром покупают')->assertDontSee('class="part-related"', false);
});

test('inactive option values and groups exclude the variant', function (string $inactive): void {
    $source = relatedFixture('porog/standartnyi', $this->generation);
    $candidate = relatedFixture('usilitel', $this->generation);
    $group = ProductOptionGroup::factory()->create();
    $value = ProductOptionValue::factory()->forGroup($group)->create();
    ProductVariantOptionValue::factory()->create([
        'product_variant_id' => $candidate->variants()->first()->id,
        'product_option_group_id' => $group->id, 'product_option_value_id' => $value->id,
    ]);
    ($inactive === 'group' ? $group : $value)->update(['is_active' => false]);
    expect(relatedIds($source))->toBe([]);
})->with(['group', 'value']);

test('managed configurations use the existing signature and activity guards', function (string $state): void {
    $source = relatedFixture('porog/standartnyi', $this->generation);
    $candidate = relatedFixture('usilitel', $this->generation);
    $configuration = CatalogConfiguration::create([
        'part_type_id' => $candidate->part_type_id,
        'product_option_template_id' => ProductOptionTemplate::factory()->create()->id,
        'signature' => $state === 'signature' ? 'unmatched' : '', 'options' => [],
        'price' => 1000, 'is_active' => $state !== 'inactive',
    ]);
    $candidate->forceFill(['configuration_managed' => true])->save();
    $candidate->variants()->update(['catalog_configuration_id' => $configuration->id]);
    expect(relatedIds($source))->toBe($state === 'valid' ? [$candidate->id] : []);
})->with(['valid', 'signature', 'inactive']);

test('batch boundary does not lose a later purchasable managed product', function (): void {
    $source = relatedFixture('porog/standartnyi', $this->generation);
    $type = PartType::where('full_slug', 'usilitel')->firstOrFail();
    $configuration = CatalogConfiguration::create([
        'part_type_id' => $type->id,
        'product_option_template_id' => ProductOptionTemplate::factory()->create()->id,
        'signature' => 'unmatched', 'options' => [], 'price' => 1000, 'is_active' => true,
    ]);
    for ($i = 0; $i < 49; $i++) {
        $candidate = relatedFixture('usilitel', $this->generation, ['position' => $i]);
        $candidate->forceFill(['configuration_managed' => true])->save();
        $candidate->variants()->update(['catalog_configuration_id' => $configuration->id]);
    }
    $winner = relatedFixture('usilitel', $this->generation, ['position' => 50]);
    expect(relatedIds($source))->toBe([$winner->id]);
});

test('a candidate whose primary fitment differs can match through another fitment', function (): void {
    $source = relatedFixture('porog/standartnyi', $this->generation);
    $other = VehicleGeneration::factory()->create(['body' => 'wagon']);
    $match = relatedFixture('usilitel', $other);
    ProductFitment::factory()->forProduct($match)->forVehicleGeneration($this->generation)->create(['note' => null]);
    expect(relatedIds($source))->toBe([$match->id]);
});

function alfaRelatedScenario(): array
{
    return RelatedProductsFixture::alfaScenario();
}

test('Alfa Romeo 156 front arch only recommends the selected cars front inner and rear arches', function (): void {
    $scenario = alfaRelatedScenario();
    extract($scenario);
    $response = $this->get(route('products.show', ['productSlug' => $source->slug, 'generation' => $alfa->id]))->assertOk();
    expect($response->viewData('related')->pluck('id')->all())->toBe([$alfaInner->id, $alfaRear->id]);
    preg_match('/<section class="part-related">.*?<\/section>/s', $response->getContent(), $section);
    expect($section[0])->toContain('Передняя внутренняя арка Alfa Romeo 156', 'Задняя арка Alfa Romeo 156')
        ->not->toContain('Acura');

    $response = $this->get(route('products.show', ['productSlug' => $source->slug, 'generation' => $acura->id]))->assertOk();
    expect($response->viewData('related')->pluck('id')->all())->toBe([$acuraInner->id, $acuraRear->id]);
});

test('selected Alfa generation never falls back to recommendations from another source fitment', function (): void {
    $scenario = alfaRelatedScenario();
    extract($scenario);
    $alfaInner->update(['status' => 'archived']);
    $alfaRear->update(['status' => 'archived']);
    $this->get(route('products.show', ['productSlug' => $source->slug, 'generation' => $alfa->id]))->assertOk()
        ->assertViewHas('related', fn ($related) => $related->isEmpty())
        ->assertDontSee('С этим товаром покупают')->assertDontSee('class="part-related"', false);
});

test('selected generation must be a real fitment of the source', function (): void {
    $scenario = alfaRelatedScenario();
    $other = VehicleGeneration::factory()->create(['body' => 'sedan']);
    foreach ([$other->id, 'invalid', '-1'] as $generation) {
        $this->get(route('products.show', ['productSlug' => $scenario['source']->slug, 'generation' => $generation]))->assertNotFound();
    }
});

test('selected fitment restrictions cannot be bypassed through another generation', function (): void {
    $scenario = alfaRelatedScenario();
    $scenario['source']->fitments()->where('vehicle_generation_id', $scenario['alfa']->id)->update(['note' => 'Только 3 двери']);
    $this->get(route('products.show', ['productSlug' => $scenario['source']->slug, 'generation' => $scenario['alfa']->id]))->assertOk()
        ->assertViewHas('related', fn ($related) => $related->isEmpty());
});

test('default primary Acura fitment does not recommend parts from additional Alfa fitment', function (): void {
    $scenario = alfaRelatedScenario();
    $scenario['acuraInner']->update(['status' => 'archived']);
    $scenario['acuraRear']->update(['status' => 'archived']);
    $this->get(route('products.show', $scenario['source']->slug))->assertOk()
        ->assertViewHas('related', fn ($related) => $related->isEmpty())
        ->assertDontSee('С этим товаром покупают')->assertDontSee('class="part-related"', false);
});

test('default primary Acura fitment recommends only its own parts without generation parameter', function (): void {
    $scenario = alfaRelatedScenario();
    $response = $this->get(route('products.show', $scenario['source']->slug))->assertOk();
    expect($response->viewData('related')->pluck('id')->all())
        ->toBe([$scenario['acuraInner']->id, $scenario['acuraRear']->id]);
});

test('missing profile fitment hides the related block', function (): void {
    $scenario = alfaRelatedScenario();
    $scenario['source']->fitments()->delete();
    $this->get(route('products.show', $scenario['source']->slug))->assertOk()
        ->assertViewHas('related', fn ($related) => $related->isEmpty())
        ->assertDontSee('С этим товаром покупают')->assertDontSee('class="part-related"', false);
});
