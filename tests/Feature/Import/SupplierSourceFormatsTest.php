<?php

use App\Models\CatalogConfiguration;
use App\Models\PartType;
use App\Models\Product;
use App\Services\Catalog\CatalogConfigurations;
use App\Services\Catalog\CatalogConfigurationSource;
use App\Services\Import\CatalogImportHeaderParser;
use Database\Seeders\ProductCatalogSeeder;
use Database\Seeders\ProductOptionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([ProductCatalogSeeder::class, ProductOptionSeeder::class]);
    Storage::fake('local');
    Queue::fake();
    Http::preventStrayRequests();
});

test('five column supplier CSV retains six column signatures configurations and variant IDs', function (string $profile) {
    $type = PartType::factory()->create(['title' => 'Synthetic panel стандартный']);
    $six = Storage::disk('local')->path('six.csv');
    $five = Storage::disk('local')->path('five.csv');
    file_put_contents($six, "Название,Профиль,Положение,Материал,Толщина металла,Цена\nSynthetic panel стандартный,$profile,Левый,ХКС,1 мм,125.50\n");
    file_put_contents($five, "\xEF\xBB\xBF\"Название \" ,Положение,Материал,\"Толщина\n металла\",Цена\nSynthetic panel стандартный,Левый,ХКС,1 мм,\"125,50\"\n");
    $source = app(CatalogConfigurationSource::class);
    app(CatalogConfigurations::class)->install($six);
    expect($source->read($five)[0]['signature'])->toBe($source->read($six)[0]['signature']);
    $product = Product::factory()->create(['part_type_id' => $type->id, 'import_source' => 'catalog']);
    app(CatalogConfigurations::class)->synchronize($product);
    $before = $product->variants()->pluck('id')->all();
    $configuration = $product->variants()->first()->catalog_configuration_id;
    app(CatalogConfigurations::class)->install($five);
    app(CatalogConfigurations::class)->synchronize($product);
    expect($product->variants()->pluck('id')->all())->toBe($before)
        ->and($product->variants()->first()->catalog_configuration_id)->toBe($configuration)
        ->and((float) $product->variants()->first()->price)->toBe(125.5);
    Http::assertNothingSent();
})->with(['Стандартный', '-']);

test('reference photo heading is ignored at any position in either header row', function () {
    PartType::factory()->create(['title' => 'Synthetic panel']);
    foreach ([0, 9, 26, 29] as $column) {
        $upper = array_fill(0, 31, '');
        $lower = $upper;
        $upper[30] = 'Synthetic panel';
        $lower[$column] = " Ссылка на фото\nдетали автомобиля ";
        $headers = app(CatalogImportHeaderParser::class)->parse('unused', 6, [1 => $upper, 2 => $lower], 'synthetic');
        expect(array_keys($headers))->toBe([30]);
    }
});

test('missing profile uses only unique matching persisted options and ambiguous history is blocked', function () {
    $type = PartType::factory()->create(['title' => 'Synthetic generic panel']);
    $path = Storage::disk('local')->path('history.csv');
    file_put_contents($path, "Название,Профиль,Положение,Материал,Толщина металла,Цена\nSynthetic generic panel,Стандартный,Левый,ХКС,1 мм,125\n");
    app(CatalogConfigurations::class)->install($path);
    $first = app(CatalogConfigurationSource::class)->read($path)[0];
    file_put_contents($path, "Название,Положение,Материал,Толщина металла,Цена\nSynthetic generic panel,Левый,ХКС,1 мм,125\n");
    expect(app(CatalogConfigurationSource::class)->read($path)[0]['signature'])->toBe($first['signature']);
    $configuration = CatalogConfiguration::firstOrFail();
    $copy = $configuration->replicate();
    $copy->options = [...$copy->options, 'profile' => 'increased'];
    $copy->signature = CatalogConfigurationSource::signature($copy->options);
    $copy->save();
    $result = app(CatalogConfigurationSource::class)->inspect($path);
    expect($result['rows'])->toBe([])->and($result['blocked_types'])->toContain($type->full_slug)
        ->and($result['errors'][0]['field'])->toBe('Профиль');
});
