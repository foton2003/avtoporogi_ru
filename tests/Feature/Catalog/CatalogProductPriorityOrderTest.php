<?php

use App\Models\PartType;
use App\Models\Product;
use App\Services\Catalog\CatalogProductPriorityOrder;
use App\Services\Search\DatabaseCatalogSearchProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('thresholds and arches including children precede other parts', function () {
    $threshold = PartType::factory()->create([
        'title' => 'Порог',
    ]);
    $thresholdChild = PartType::factory()
        ->childOf($threshold)->create(['title' => 'Стандартный']);

    $arch = PartType::factory()->create([
        'title' => 'Арка',
    ]);
    $archChild = PartType::factory()
        ->childOf($arch)->create(['title' => 'Задняя']);

    $reinforcement = PartType::factory()->create([
        'title' => 'Усилитель',
    ]);
    $connector = PartType::factory()
        ->childOf($reinforcement)
        ->create(['title' => 'соединитель порогов']);

    expect($threshold->fresh()->full_slug)->toBe('porog')
        ->and($arch->fresh()->full_slug)->toBe('arka')
        ->and($thresholdChild->fresh()->full_slug)->toStartWith('porog/')
        ->and($archChild->fresh()->full_slug)->toStartWith('arka/');

    $other = Product::factory()->generic()
        ->withDefaultVariant()->create(['position' => 0]);

    $connectorProduct = Product::factory()
        ->forPartType($connector)->withDefaultVariant()
        ->create(['position' => 1]);

    $thresholdProduct = Product::factory()
        ->forPartType($threshold)->withDefaultVariant()
        ->create(['position' => 70]);

    $thresholdChildProduct = Product::factory()
        ->forPartType($thresholdChild)->withDefaultVariant()
        ->create(['position' => 80]);

    $archProduct = Product::factory()
        ->forPartType($arch)->withDefaultVariant()
        ->create(['position' => 90]);

    $archChildProduct = Product::factory()
        ->forPartType($archChild)->withDefaultVariant()
        ->create(['position' => 60]);

    $ids = CatalogProductPriorityOrder::apply(
        app(DatabaseCatalogSearchProvider::class)
            ->activeProductCardQuery()
    )->pluck('products.id')->all();

    expect($ids)->toBe([
        $archChildProduct->id,
        $thresholdProduct->id,
        $thresholdChildProduct->id,
        $archProduct->id,
        $other->id,
        $connectorProduct->id,
    ]);
});

test('priority is applied before pagination', function () {
    $threshold = PartType::factory()->create([
        'title' => 'Порог',
    ]);

    $priorityIds = [];

    foreach (range(1, 13) as $number) {
        $product = Product::factory()
            ->forPartType($threshold)
            ->withDefaultVariant()
            ->create(['position' => $number + 100]);

        $priorityIds[] = $product->id;
    }

    $other = Product::factory()->generic()
        ->withDefaultVariant()->create(['position' => 0]);

    $query = fn () => CatalogProductPriorityOrder::apply(
        app(DatabaseCatalogSearchProvider::class)
            ->activeProductCardQuery()
    );

    $first = $query()->paginate(12, ['*'], 'page', 1);
    $second = $query()->paginate(12, ['*'], 'page', 2);

    expect($first->total())->toBe(14)
        ->and($first->getCollection()->pluck('id')->all())
        ->toBe(array_slice($priorityIds, 0, 12))
        ->and($second->getCollection()->pluck('id')->all())
        ->toBe([$priorityIds[12], $other->id]);
});

test('other models block and unused controller data are absent', function () {
    $template = file_get_contents(
        resource_path('views/model.blade.php')
    );

    $controller = file_get_contents(
        app_path('Http/Controllers/CatalogController.php')
    );

    expect($template)->not->toContain('Другие модели')
        ->and($template)->not->toContain('$otherModels')
        ->and($controller)->not->toContain('$otherModels')
        ->and($controller)->not->toContain('$otherModelImages');
});
