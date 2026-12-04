<?php

use App\Enums\ImportRunStatus;
use App\Filament\Pages\CatalogImportPage;
use App\Jobs\CatalogImportChunkJob;
use App\Jobs\CatalogImportStartJob;
use App\Models\ImportRun;
use App\Models\PartType;
use App\Models\Product;
use App\Models\User;
use App\Models\VehicleGeneration;
use App\Models\VehicleMake;
use App\Models\VehicleModel;
use App\Services\Catalog\CatalogConfigurationInstallation;
use App\Services\Catalog\CatalogConfigurations;
use App\Services\Catalog\CatalogPublicationPolicy;
use App\Services\Import\CatalogImportApprovedIdentities;
use App\Services\Import\CatalogImportConfigurationPlan;
use App\Services\Import\CatalogImportProductPlan;
use App\Services\Import\CatalogImportTypeSchema;
use App\Services\Import\CatalogImportVariantPlan;
use App\Services\Import\ImportProductFactory;
use App\Services\SpreadsheetReader;
use Database\Seeders\PartTypeSeeder;
use Database\Seeders\ProductCatalogSeeder;
use Database\Seeders\ProductOptionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Support\PreparedCatalogPreview;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    Queue::fake();
    Http::preventStrayRequests();
    $this->seed([ProductCatalogSeeder::class, ProductOptionSeeder::class, PartTypeSeeder::class]);
});

function universalFixture(string $extension = 'xlsx', bool $merged = false): array
{
    $parent = PartType::factory()->create(['title' => 'Module', 'parent_id' => null]);
    $upper = PartType::factory()->create(['title' => 'Upper', 'parent_id' => $parent->id]);
    $lower = PartType::factory()->create(['title' => 'Lower', 'parent_id' => $parent->id]);
    $make = VehicleMake::factory()->create();
    $model = VehicleModel::factory()->forMake($make)->create();
    $generation = VehicleGeneration::factory()->forVehicleModel($model)->create([
        'title' => 'X17', 'years_label' => '2001-2008', 'body' => 'Body', 'platform' => null, 'restyling' => null,
    ]);
    $products = [];
    foreach ([$upper, $lower] as $type) {
        $p = Product::factory()->create(['part_type_id' => $type->id, 'import_source' => 'catalog',
            'import_key' => 'catalog:opaque:'.bin2hex(random_bytes(8)), 'price_mode' => 'unknown', 'status' => 'active']);
        $p->fitments()->create(['vehicle_generation_id' => $generation->id, 'is_primary' => true]);
        $products[] = $p;
    }
    $csv = Storage::disk('local')->path('matrix.csv');
    file_put_contents($csv, "Название,Профиль,Положение,Материал,Толщина металла,Цена\nModule / Upper,-,Левый,ХКС,1 мм,100\nModule / Lower,-,Левый,ХКС,1 мм,200\n");
    app(CatalogConfigurations::class)->install($csv);
    foreach ($products as $p) {
        app(CatalogConfigurations::class)->synchronize($p);
    }
    $source = Storage::disk('local')->path('source.'.$extension);
    $rows = [array_fill(0, 8, ''), ['Фото', 'Марка', 'Модель', 'Поколение', 'Годы', 'Кузов', 'Upper', 'Lower'],
        ['', $make->title, $model->title, 'X17', '2001-2008', 'Body', 1, 1]];
    $rows[0][6] = 'Module';
    universalWrite($source, $rows, $merged);

    return compact('parent', 'upper', 'lower', 'make', 'model', 'generation', 'products', 'csv', 'source', 'rows');
}

function universalWrite(string $path, array $rows, bool $merged = false): void
{
    if (str_ends_with($path, '.csv')) {
        $file = fopen($path, 'wb');
        foreach ($rows as $row) {
            fputcsv($file, $row, escape: '');
        }
        fclose($file);

        return;
    }
    $writer = new Writer;
    $writer->openToFile($path);
    foreach ($rows as $row) {
        $writer->addRow(Row::fromValues($row));
    }
    $writer->close();
    if ($merged) {
        $zip = new ZipArchive;
        $zip->open($path);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('</worksheet>', '<mergeCells count="1"><mergeCell ref="G1:H1"/></mergeCells></worksheet>', $sheet));
        $zip->close();
    }
}

function universalRun(array $f, ?callable $beforeChunks = null, ?array $decisions = null, string $mode = 'full'): ImportRun
{
    $run = ImportRun::factory()->create(['import_mode' => $mode, 'status' => ImportRunStatus::Ready,
        'stored_path' => basename($f['source']), 'file_hash' => hash_file('sha256', $f['source']),
        'configuration_path' => basename($f['csv']), 'configuration_hash' => hash_file('sha256', $f['csv']), 'chunk_size' => 1]);
    $installation = app(CatalogConfigurationInstallation::class);
    $review = $installation->previewImport($run);
    $decisions ??= array_fill_keys(array_column($review['new_vehicle_identities'] ?? [], 'key'), 'approve');
    $review = $installation->previewImport($run, $decisions);
    $installation->confirmImport($run, User::factory()->superAdmin()->create(), $review['confirmation'], $decisions);
    app()->call([new CatalogImportStartJob($run->id), 'handle']);
    $beforeChunks?->__invoke($run);
    for ($i = 0; $i < 20 && $run->fresh()->status->isRowsRunning(); $i++) {
        app()->call([new CatalogImportChunkJob($run->id), 'handle']);
    }
    if ($run->fresh()->status === ImportRunStatus::Failed) {
        throw new RuntimeException($run->fresh()->last_error ?? $run->logs()->latest('id')->limit(3)->get()->toJson());
    }
    expect($run->fresh()->status)->toBe(ImportRunStatus::Done);

    return $run->fresh();
}

test('hierarchical headers and execution agree for merged unmerged and CSV sources without registries', function (string $extension, bool $merged): void {
    $f = universalFixture($extension, $merged);
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['execution_counts'])->toMatchArray(['new' => 0, 'updates' => 2, 'archive' => 0]);
    $before = array_map(fn ($p) => [$p->id, $p->import_key, $p->slug], $f['products']);
    $variantIds = array_map(fn ($p) => $p->variants()->pluck('id')->all(), $f['products']);
    universalRun($f);
    expect(array_map(fn ($p) => [$p->fresh()->id, $p->fresh()->import_key, $p->fresh()->slug], $f['products']))->toBe($before)
        ->and(array_map(fn ($p) => $p->variants()->pluck('id')->all(), $f['products']))->toBe($variantIds)
        ->and(Product::count())->toBe(2);
    Http::assertNothingSent();
})->with([['xlsx', false], ['xlsx', true], ['csv', false]]);

test('uploaded matrix prices are forecast and applied while variant IDs and manual publication survive', function (): void {
    $f = universalFixture();
    $p = $f['products'][0];
    $p->forceFill(['publication_override' => 'draft', 'status' => 'draft'])->save();
    $variant = $p->variants()->firstOrFail();
    file_put_contents($f['csv'], str_replace(',100', ',175', file_get_contents($f['csv'])));
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    $diff = app(CatalogImportVariantPlan::class)->plan($f['csv'], 'full', $plan);
    expect($diff['valid'])->toBeTrue()->and($diff['counts']['variant_prices_change'])->toBe(1)
        ->and($variant->fresh()->price)->toBe('100.00');
    universalRun($f);
    expect($variant->fresh()->price)->toBe('175.00')->and($p->fresh()->status->value)->toBe('draft');
});

test('explicit negative cells archive only proved missing parts and unknown or removed vehicles are retained', function (): void {
    $f = universalFixture();
    $f['rows'][2][7] = 0;
    universalWrite($f['source'], $f['rows']);
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect(array_keys($plan['full_scope']['archives']))->toBe([$f['products'][1]->id]);
    universalRun($f);
    expect($f['products'][1]->fresh()->status->value)->toBe('archived')
        ->and($f['products'][0]->fresh()->status->value)->toBe('active');
});

test('row reordering and duplicates preserve decisions and an unknown model designation becomes an exception', function (): void {
    $f = universalFixture();
    $f['rows'][] = $f['rows'][2];
    $f['rows'][] = array_replace($f['rows'][2], [2 => 'Renamed model']);
    universalWrite($f['source'], $f['rows']);
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    universalWrite($f['source'], [...array_slice($f['rows'], 0, 2), ...array_reverse(array_slice($f['rows'], 2))]);
    $reverse = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($reverse['execution_counts'])->toBe($plan['execution_counts']);
    // A second spelling alone is not evidence of a distinct vehicle, even if both names coexist.
    universalWrite($f['source'], [...array_slice($f['rows'], 0, 2), $f['rows'][4]]);
    $rename = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($rename['execution_counts']['new'])->toBe(0)->and($rename['full_scope']['archives'])->toBe([])
        ->and($rename['diagnostics']['counts_by_code'])->toHaveKey('unproven_vehicle_change');
});

test('a new declared type and new model need no PHP registry entry and preview matches execution', function (): void {
    $f = universalFixture();
    $f['rows'][0][] = '';
    $f['rows'][1][] = 'New module / Insert';
    $f['rows'][2][] = 1;
    $f['rows'][] = array_replace($f['rows'][2], [2 => 'Additional model', 3 => 'Z99', 4 => '2020-2025']);
    file_put_contents($f['csv'], "New module / Insert,-,Левый,ХКС,1 мм,300\n", FILE_APPEND);
    universalWrite($f['source'], $f['rows']);
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['execution_counts']['new'])->toBe(4);
    $diff = app(CatalogImportVariantPlan::class)->plan($f['csv'], 'full', $plan);
    expect($diff['valid'])->toBeTrue()->and($diff['counts']['variants_create'])->toBe(4);
    $run = universalRun($f);
    expect($run->created_products)->toBe(4)->and(Product::count())->toBe(6)
        ->and(PartType::where('full_slug', 'new-module/insert')->exists())->toBeTrue();
});

test('current renamed database labels retain their IDs and ambiguous header ownership fails closed', function (): void {
    $f = universalFixture();
    $f['model']->update(['title' => 'Current model title']);
    $f['rows'][2][2] = 'Current model title';
    universalWrite($f['source'], $f['rows']);
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['execution_counts'])->toMatchArray(['new' => 0, 'updates' => 2]);
    PartType::factory()->create(['title' => 'Lower', 'parent_id' => null]);
    app(CatalogImportTypeSchema::class)->refresh();
    expect(fn () => app(SpreadsheetReader::class)->readMergedDetailHeaders($f['source']))
        ->toThrow(InvalidArgumentException::class, 'Неоднозначная');
});

test('the complete preview command is read only and includes uploaded variant prices', function (): void {
    $f = universalFixture();
    $tables = ['products', 'product_variants', 'part_types', 'product_fitments', 'catalog_configurations', 'import_runs'];
    $state = fn () => collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->toJson()])->all();
    $before = $state();
    $this->artisan('catalog-import:preview-full', ['excel' => $f['source'], 'csv' => $f['csv']])->assertSuccessful();
    expect($state())->toBe($before);
    ImportRun::factory()->create(['status' => ImportRunStatus::ProcessingImages]);
    $this->artisan('catalog-import:preview-full', ['excel' => $f['source'], 'csv' => $f['csv']])->assertFailed();
});

test('recorded source labels survive a type rename without changing product variant or template IDs', function (): void {
    $f = universalFixture();
    universalRun($f);
    $p = $f['products'][0]->fresh();
    $variantIds = $p->variants()->pluck('id')->all();
    $template = $p->product_option_template_id;
    $f['upper']->update(['title' => 'Top']);
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['execution_counts'])->toMatchArray(['new' => 0, 'updates' => 2]);
    universalRun($f);
    expect($p->fresh()->product_option_template_id)->toBe($template)
        ->and($p->variants()->pluck('id')->all())->toBe($variantIds)
        ->and(Product::count())->toBe(2);
});

test('ordinary FULL never reads a missing historical registry', function (): void {
    app()->instance(CatalogImportApprovedIdentities::class,
        new CatalogImportApprovedIdentities('/does-not-exist.json'));
    $f = universalFixture();
    expect(app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv'])['execution_counts'])
        ->toMatchArray(['new' => 0, 'updates' => 2]);
});

test('a concurrent manual owner of a planned new key cannot be adopted or overwritten', function (): void {
    $f = universalFixture();
    $f['rows'][] = array_replace($f['rows'][2], [2 => 'Additional model', 3 => 'Z99', 4 => '2020-2025']);
    universalWrite($f['source'], $f['rows']);
    $foreign = null;
    $before = null;
    expect(function () use ($f, &$foreign, &$before): void {
        universalRun($f, function ($run) use (&$foreign, &$before): void {
            $key = DB::table('catalog_import_snapshot_items')->where('import_run_id', $run->id)->whereNull('product_id')->whereNotIn('import_key', Product::whereNotNull('import_key')->select('import_key'))->value('import_key');
            $foreign = Product::factory()->create(['import_key' => $key, 'import_source' => 'manual']);
            $before = $foreign->fresh()->getRawOriginal();
        });
    })->toThrow(RuntimeException::class);
    expect($foreign)->not->toBeNull()->and($foreign->fresh()->getRawOriginal())->toBe($before);
});

test('configuration removal is previewed and retires an offer without deleting its history', function (): void {
    $f = universalFixture();
    $old = $f['products'][0]->variants()->firstOrFail();
    file_put_contents($f['csv'], str_replace('Upper,-,Левый,ХКС', 'Upper,-,Правый,Оцинковка', file_get_contents($f['csv'])));
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    $diff = app(CatalogImportVariantPlan::class)->plan($f['csv'], 'full', $plan);
    expect($diff['valid'])->toBeTrue()->and($diff['counts'])->toMatchArray(['variants_create' => 1, 'variants_retire' => 1]);
    universalRun($f);
    expect($old->fresh())->not->toBeNull()->and($old->fresh()->is_active)->toBeFalse()
        ->and($f['products'][0]->variants()->count())->toBe(2);
});

test('configuration column and row order do not change semantic decisions', function (): void {
    $f = universalFixture();
    $before = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    $file = fopen($f['csv'], 'rb');
    $rows = [];
    while (($row = fgetcsv($file, escape: '')) !== false) {
        $rows[] = array_reverse($row);
    }
    fclose($file);
    $file = fopen($f['csv'], 'wb');
    fputcsv($file, $rows[0], escape: '');
    foreach (array_reverse(array_slice($rows, 1)) as $row) {
        fputcsv($file, $row, escape: '');
    }
    fclose($file);
    $after = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($after['execution_counts'])->toBe($before['execution_counts']);
    $diff = app(CatalogImportVariantPlan::class)->plan($f['csv'], 'full', $after);
    expect($diff['valid'])->toBeTrue()->and($diff['counts']['variant_prices_change'])->toBe(0);
    universalRun($f);
});

test('actual paired sources have identical decisions after row permutation in an isolated database', function (): void {
    $excel = getenv('DVASHOP_TEST_EXCEL');
    $csv = getenv('DVASHOP_TEST_MATRIX');
    $bindings = getenv('DVASHOP_TEST_BINDINGS');
    if (! $excel || ! $csv || ! $bindings) {
        $this->markTestSkipped('Supply current sources and read-only observed header bindings for this integration test.');
    }
    $hashes = [hash_file('sha256', $excel), hash_file('sha256', $csv)];
    foreach (json_decode(file_get_contents($bindings), true, flags: JSON_THROW_ON_ERROR) as $columns) {
        $translated = [];
        foreach ($columns as $index => $header) {
            $type = PartType::where('full_slug', $header['part_type_full_slug'] ?? '')->first();
            if ($type) {
                $header['part_type_id'] = $type->id;
                $translated[$index] = $header;
            }
        }
        ImportRun::factory()->create(['type' => 'catalog', 'status' => ImportRunStatus::Done,
            'initialized_at' => now(), 'detail_columns' => $translated]);
    }
    $before = [Product::count(), PartType::count(), ImportRun::count()];
    $first = app(CatalogImportProductPlan::class)->full($excel, csvPath: $csv);
    $matrix = app(CatalogImportConfigurationPlan::class)->plan($first, $csv);
    foreach ($matrix['diagnostics']['errors'] as $error) {
        if (($error['code'] ?? null) === 'missing_type') {
            expect($first['blocked_types'])->toContain($error['part_type_full_slug']);
        }
    }
    expect(array_intersect(array_column($first['execution_products'], 'part_type_full_slug'), $first['blocked_types']))->toBe([]);
    $raw = app(SpreadsheetReader::class)->readHeaderRows($excel, 100000);
    $path = Storage::disk('local')->path('reordered-current.xlsx');
    universalWrite($path, [$raw[1], $raw[2], ...array_reverse(array_values(array_slice($raw, 2)))]);
    $second = app(CatalogImportProductPlan::class)->full($path, csvPath: $csv);
    $secondMatrix = app(CatalogImportConfigurationPlan::class)->plan($second, $csv);
    expect($secondMatrix['valid'])->toBe($matrix['valid'])
        ->and($secondMatrix['diagnostics'])->toBe($matrix['diagnostics']);
    expect($second['execution_counts'])->toBe($first['execution_counts'])
        ->and(collect($second['execution_products'])->pluck('import_key')->sort()->values()->all())
        ->toBe(collect($first['execution_products'])->pluck('import_key')->sort()->values()->all())
        ->and([Product::count(), PartType::count(), ImportRun::count()])->toBe($before)
        ->and([hash_file('sha256', $excel), hash_file('sha256', $csv)])->toBe($hashes);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

test('namespaced XLSX merges define new groups without relying on catalog names or positions', function (): void {
    $f = universalFixture();
    $f['rows'][0][6] = 'Fresh assembly';
    $f['rows'][1][6] = 'Alpha';
    $f['rows'][1][7] = 'Beta';
    universalWrite($f['source'], $f['rows'], true);
    $zip = new ZipArchive;
    $zip->open($f['source']);
    $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
    $sheet = preg_replace('/(<\/?)([A-Za-z][A-Za-z0-9]*)(?=[\s>\/])/', '$1x:$2', $sheet);
    $sheet = str_replace('xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"', 'xmlns:x="http://schemas.openxmlformats.org/spreadsheetml/2006/main"', $sheet);
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
    $zip->close();
    $headers = app(SpreadsheetReader::class)->readMergedDetailHeaders($f['source']);
    expect(array_column($headers, 'structural_path'))->toBe(['fresh-assembly/alpha', 'fresh-assembly/beta']);
});

test('reordered metadata columns preserve the same identities and execution', function (): void {
    $f = universalFixture();
    $before = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    $rows = array_map(fn ($row) => [...array_reverse(array_slice($row, 0, 6)), ...array_slice($row, 6)], $f['rows']);
    universalWrite($f['source'], $rows);
    $after = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($after['execution_counts'])->toBe($before['execution_counts']);
    universalRun($f);
    expect(Product::count())->toBe(2);
});

test('held diagnostics include arbitrary missing root and nested types without changing execution', function (bool $nested): void {
    $f = universalFixture();
    $type = PartType::factory()->create(['parent_id' => $nested ? $f['parent']->id : null]);
    $product = Product::factory()->create(['part_type_id' => $type->id, 'import_source' => 'catalog',
        'import_key' => 'catalog:opaque:'.bin2hex(random_bytes(8)), 'status' => 'active']);
    $product->fitments()->create(['vehicle_generation_id' => $f['generation']->id, 'is_primary' => true]);

    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);

    expect($plan['structural_counts'])->toBe(['archive' => 0, 'held' => 1,
        'held_by_reason' => ['unmapped_historical_type' => 1]])
        ->and($plan['full_scope']['preserve'])->toBe([$product->id => 'unmapped_historical_type'])
        ->and($plan['full_scope']['archives'])->toBe([])
        ->and($plan['execution_counts']['updates'])->toBe(2)
        ->and($plan['execution_counts']['new'])->toBe(0)
        ->and($product->fresh()->status->value)->toBe('active');
})->with(['root' => false, 'nested' => true]);

test('a conflicting automobile does not block independent updates or proven part archives', function (): void {
    $f = universalFixture();
    $other = VehicleGeneration::factory()->create(['title' => 'Q52', 'years_label' => '2010-2014', 'body' => 'Coupe']);
    $product = Product::factory()->create(['part_type_id' => $f['upper']->id, 'import_source' => 'catalog',
        'import_key' => 'catalog:opaque:'.bin2hex(random_bytes(8)), 'status' => 'active']);
    $product->fitments()->create(['vehicle_generation_id' => $other->id, 'is_primary' => true]);
    $original = $product->fresh()->getRawOriginal();
    $f['rows'][2][7] = 0;
    $f['rows'][] = ['', $other->model->make->title, $other->model->title, 'Wrong generation', '2010-2014', 'Coupe', 1, 0];
    universalWrite($f['source'], $f['rows']);
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['execution_counts'])->toMatchArray(['updates' => 1, 'archive' => 1, 'new' => 0])
        ->and($plan['excel_complete'])->toBeFalse();
    universalRun($f);
    expect($product->fresh()->getRawOriginal())->toBe($original)
        ->and($f['products'][1]->fresh()->status->value)->toBe('archived')
        ->and($f['products'][0]->fresh()->status->value)->toBe('active');
});

test('a proven absent vehicle is reversibly archived while an unrelated incomplete automobile is preserved', function (): void {
    $f = universalFixture();
    $other = VehicleGeneration::factory()->create(['title' => 'Z71', 'years_label' => '1990-1995', 'body' => 'Van']);
    $p = Product::factory()->create(['part_type_id' => $f['upper']->id, 'import_source' => 'catalog',
        'import_key' => 'catalog:opaque:'.bin2hex(random_bytes(8)), 'status' => 'active']);
    $p->fitments()->create(['vehicle_generation_id' => $other->id, 'is_primary' => true]);
    $p->images()->create(['disk' => 'public', 'path' => 'history.jpg', 'position' => 0]);
    $ids = [$p->id, $p->fitments()->pluck('id')->all(), $p->images()->pluck('id')->all()];
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['full_scope']['archives'][$p->id]['evidence']['code'])->toBe('absent_vehicle_in_valid_scope');
    universalRun($f);
    expect($p->fresh()->status->value)->toBe('archived')->and($other->fresh()->is_active)->toBeFalse()
        ->and([$p->id, $p->fitments()->pluck('id')->all(), $p->images()->pluck('id')->all()])->toBe($ids);
});

test('explicit title overrides survive and unmarked historical titles are refreshed without replacing IDs', function (): void {
    $f = universalFixture();
    $f['products'][0]->forceFill(['import_title_override' => 'Explicit manual title'])->save();
    $ids = array_column($f['products'], 'id');
    universalRun($f);
    expect($f['products'][0]->fresh()->title)->toBe('Explicit manual title')
        ->and($f['products'][1]->fresh()->title)->toBe(app(ImportProductFactory::class)->productTitle($f['lower'], $f['generation']))
        ->and(Product::orderBy('id')->pluck('id')->all())->toBe($ids);
});

test('new automobiles require explicit consent separate from the matrix review token', function (): void {
    $f = universalFixture();
    $f['rows'][] = array_replace($f['rows'][2], [2 => 'Fresh model', 3 => 'W83', 4 => '2021-2025']);
    universalWrite($f['source'], $f['rows']);
    $run = ImportRun::factory()->create(['import_mode' => 'full', 'status' => ImportRunStatus::Ready,
        'stored_path' => basename($f['source']), 'file_hash' => hash_file('sha256', $f['source']),
        'configuration_path' => basename($f['csv']), 'configuration_hash' => hash_file('sha256', $f['csv'])]);
    $service = app(CatalogConfigurationInstallation::class);
    $review = $service->previewImport($run);
    expect($review['new_vehicle_identities'])->toHaveCount(1);
    expect(fn () => $service->confirmImport($run, User::factory()->superAdmin()->create(), $review['confirmation']))
        ->toThrow(ValidationException::class, 'Для каждого нового автомобиля');
    expect($run->fresh()->configuration_confirmed_at)->toBeNull();
});

test('an invalid applicability cell preserves the entire automobile atomically', function (): void {
    $f = universalFixture();
    $before = Product::orderBy('id')->get()->map->getRawOriginal()->all();
    $f['rows'][2][7] = 'truue';
    universalWrite($f['source'], $f['rows']);
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['execution_counts'])->toMatchArray(['updates' => 0, 'archive' => 0, 'new' => 0])
        ->and(collect($plan['exceptions'])->firstWhere('code', 'invalid_applicability'))->toMatchArray(['code' => 'invalid_applicability', 'row' => 3, 'field' => 'H',
            'reason' => 'Ожидается отметка 1/0, true/false или корректный список HTTP(S) URL изображений.', 'action' => 'Автомобиль и зависимые товары сохранены без изменений.'])
        ->and(Product::orderBy('id')->get()->map->getRawOriginal()->all())->toBe($before);
});

test('type normalization never reorders words or substitutes grammatical endings', function (): void {
    expect(CatalogImportTypeSchema::label('  Upper   Module '))->toBe('upper module')
        ->and(CatalogImportTypeSchema::label('Module Upper'))->not->toBe(CatalogImportTypeSchema::label('Upper Module'))
        ->and(CatalogImportTypeSchema::label('Внутренняя арка'))->not->toBe(CatalogImportTypeSchema::label('Внутренней арки'));
});

test('a bad CSV price preserves all data of that type while another type executes', function (): void {
    $f = universalFixture();
    $before = $f['products'][0]->fresh()->getRawOriginal();
    $variants = $f['products'][0]->variants()->get()->map->getRawOriginal()->all();
    file_put_contents($f['csv'], str_replace(',100', ',invalid-price', file_get_contents($f['csv'])));
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['blocked_types'])->toContain($f['upper']->full_slug)
        ->and($plan['execution_counts'])->toMatchArray(['updates' => 1, 'new' => 0, 'archive' => 0]);
    universalRun($f);
    expect($f['products'][0]->fresh()->getRawOriginal())->toBe($before)
        ->and($f['products'][0]->variants()->get()->map->getRawOriginal()->all())->toBe($variants)
        ->and($f['products'][1]->fresh()->last_import_run_id)->not->toBeNull();
});

test('a missing CSV type cannot retire its products or configurations and does not block another type', function (): void {
    $f = universalFixture();
    $original = $f['products'][0]->fresh()->getRawOriginal();
    $matrix = DB::table('catalog_configurations')->where('part_type_id', $f['upper']->id)->get()->toJson();
    $lines = file($f['csv']);
    file_put_contents($f['csv'], $lines[0].$lines[2]);
    $f['rows'][2][6] = 0;
    universalWrite($f['source'], $f['rows']);
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['execution_counts'])->toMatchArray(['updates' => 1, 'archive' => 0]);
    universalRun($f);
    expect($f['products'][0]->fresh()->getRawOriginal())->toBe($original)
        ->and(DB::table('catalog_configurations')->where('part_type_id', $f['upper']->id)->get()->toJson())->toBe($matrix);
});

test('explicit manual price overrides survive CSV changes and preview agrees with execution', function (): void {
    $f = universalFixture();
    $p = $f['products'][0];
    $v = $p->variants()->firstOrFail();
    DB::table('product_variants')->where('id', $v->id)->update(['import_price_override' => '321.00', 'price' => '321.00', 'price_mode' => 'individual']);
    DB::table('products')->where('id', $p->id)->update(['import_price_override' => '654.00', 'price' => '654.00', 'price_mode' => 'individual']);
    file_put_contents($f['csv'], str_replace(',100', ',150', file_get_contents($f['csv'])));
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    $diff = app(CatalogImportVariantPlan::class)->plan($f['csv'], 'full', $plan);
    expect($diff['counts']['variant_prices_change'])->toBe(0)->and($diff['counts']['product_prices_change'])->toBe(0);
    universalRun($f);
    expect($v->fresh()->price)->toBe('321.00')->and($p->fresh()->price)->toBe('654.00')
        ->and($v->fresh()->import_price_override)->toBe('321.00');
});

test('an ambiguous variant preserves its entire product while an independent product executes', function (): void {
    $f = universalFixture();
    $p = $f['products'][0];
    $v = $p->variants()->with('optionValues')->firstOrFail();
    $duplicate = $v->replicate(['sku', 'catalog_configuration_id']);
    $duplicate->sku = 'duplicate-'.bin2hex(random_bytes(5));
    $duplicate->catalog_configuration_id = null;
    $duplicate->is_default = false;
    $attributes = $duplicate->getAttributes();
    unset($attributes['id']);
    $duplicate->id = DB::table('product_variants')->insertGetId($attributes);
    foreach ($v->optionValues as $value) {
        $duplicate->optionValues()->attach($value->id, ['product_option_group_id' => $value->product_option_group_id]);
    }
    $before = $p->fresh()->getRawOriginal();
    $variants = $p->variants()->get()->map->getRawOriginal()->all();
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['execution_counts']['updates'])->toBe(1)->and($plan['full_scope']['preserve'])->toHaveKey($p->id);
    universalRun($f);
    expect($p->fresh()->getRawOriginal())->toBe($before)->and($p->variants()->get()->map->getRawOriginal()->all())->toBe($variants);
});

test('PARTIAL never archives an absent product or publishes its absence', function (): void {
    $f = universalFixture();
    $p = $f['products'][0];
    $before = $p->fresh()->getRawOriginal();
    $run = ImportRun::factory()->create(['import_mode' => 'excel', 'status' => ImportRunStatus::RunningRows, 'total_rows' => 1]);
    expect(app(ImportProductFactory::class)->archiveMissingProducts($run))->toBe(0);
    app(CatalogPublicationPolicy::class)->publishSnapshot($run->id, 'catalog');
    expect($p->fresh()->getRawOriginal())->toBe($before);
});

test('an explicit all negative automobile snapshot can archive every imported product', function (): void {
    $f = universalFixture();
    $f['rows'][2][6] = 0;
    $f['rows'][2][7] = false;
    universalWrite($f['source'], $f['rows']);
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['execution_allowed'])->toBeTrue()->and($plan['execution_counts'])->toMatchArray(['updates' => 0, 'new' => 0, 'archive' => 2]);
    universalRun($f);
    expect(Product::where('status', 'archived')->count())->toBe(2);
});

test('different exact type serializations use the existing tree without inflection or spelling guesses', function (): void {
    $f = universalFixture();
    file_put_contents($f['csv'], str_replace(['Module / Upper', 'Module / Lower'], ['Upper Module', 'Module Lower'], file_get_contents($f['csv'])));
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['blocked_types'])->toBe([])->and($plan['execution_counts'])->toMatchArray(['updates' => 2, 'new' => 0]);
    universalRun($f);
    file_put_contents($f['csv'], str_replace('Upper Module', 'Uppre Module', file_get_contents($f['csv'])));
    $invalid = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($invalid['blocked_types'])->toContain($f['upper']->full_slug)
        ->and($invalid['execution_counts']['updates'])->toBe(1);
});

test('an explicitly approved type binding is evidence and never creates a replacement type', function (): void {
    $f = universalFixture();
    file_put_contents($f['csv'], str_replace('Module / Upper', 'External designation', file_get_contents($f['csv'])));
    $before = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($before['execution_counts']['updates'])->toBe(1);
    $admin = User::factory()->superAdmin()->create();
    DB::table('catalog_import_type_bindings')->insert(['source' => 'catalog', 'label' => 'External designation',
        'label_key' => CatalogImportTypeSchema::bindingKey('External designation'), 'part_type_id' => $f['upper']->id,
        'approved_by' => $admin->id, 'approved_at' => now()]);
    $count = PartType::count();
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['blocked_types'])->toBe([])->and($plan['execution_counts']['updates'])->toBe(2);
    universalRun($f);
    expect(PartType::count())->toBe($count)->and(Product::count())->toBe(2);
});

test('conflicting exact type evidence is rejected rather than silently overriding an existing path', function (): void {
    $f = universalFixture();
    $admin = User::factory()->superAdmin()->create();
    DB::table('catalog_import_type_bindings')->insert(['source' => 'catalog', 'label' => 'Module / Upper',
        'label_key' => CatalogImportTypeSchema::bindingKey('Module / Upper'), 'part_type_id' => $f['lower']->id,
        'approved_by' => $admin->id, 'approved_at' => now()]);
    app(CatalogImportTypeSchema::class)->refresh();
    expect(fn () => app(CatalogImportTypeSchema::class)->resolve('Module / Upper'))->toThrow(InvalidArgumentException::class, 'Неоднозначный');
});

test('new automobile decisions are individual and skipped automobiles are never created', function (): void {
    $f = universalFixture();
    $f['rows'][] = array_replace($f['rows'][2], [2 => 'Approved new model', 3 => 'Z83', 4 => '2021-2025']);
    $f['rows'][] = array_replace($f['rows'][2], [2 => 'Declined new model', 3 => 'W91', 4 => '2015-2019']);
    universalWrite($f['source'], $f['rows']);
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['new_vehicle_identities'])->toHaveCount(2);
    $decisions = [];
    foreach ($plan['new_vehicle_identities'] as $vehicle) {
        $decisions[$vehicle['key']] = $vehicle['vehicle']['model'] === 'Approved new model' ? 'approve' : 'skip';
    }
    $selected = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv'], vehicleDecisions: $decisions);
    expect($selected['execution_counts']['new'])->toBe(2)
        ->and(array_column($selected['exceptions'], 'code'))->toContain('new_vehicle_declined');
    $run = universalRun($f, decisions: $decisions);
    expect($run->created_products)->toBe(2)->and(VehicleModel::where('title', 'Approved new model')->exists())->toBeTrue()
        ->and(VehicleModel::where('title', 'Declined new model')->exists())->toBeFalse()
        ->and($run->configuration_review['vehicle_decisions'])->toEqual($decisions);
});

test('changing approved type evidence after initialization prevents writes to every planned product', function (): void {
    $f = universalFixture();
    $before = array_map(fn ($p) => $p->fresh()->getRawOriginal(), $f['products']);
    $admin = User::factory()->superAdmin()->create();
    expect(fn () => universalRun($f, function () use ($f, $admin): void {
        DB::table('catalog_import_type_bindings')->insert(['source' => 'catalog', 'label' => 'Newly reviewed label',
            'label_key' => CatalogImportTypeSchema::bindingKey('Newly reviewed label'), 'part_type_id' => $f['upper']->id,
            'approved_by' => $admin->id, 'approved_at' => now()]);
    }))->toThrow(RuntimeException::class, 'соответствия типов');
    expect(array_map(fn ($p) => $p->fresh()->getRawOriginal(), $f['products']))->toBe($before);
});

test('a confirmed configuration group can serve an explicit set of types without inventing a new type', function (): void {
    $f = universalFixture();
    file_put_contents($f['csv'], "Название,Профиль,Положение,Материал,Толщина металла,Цена\nShared external group,-,Левый,ХКС,1 мм,175\n");
    $admin = User::factory()->superAdmin()->create();
    foreach ([$f['upper'], $f['lower']] as $type) {
        DB::table('catalog_import_configuration_targets')->insert(['source' => 'catalog', 'label' => 'Shared external group',
            'label_key' => CatalogImportTypeSchema::bindingKey('Shared external group'), 'part_type_id' => $type->id,
            'approved_by' => $admin->id, 'approved_at' => now()]);
    }
    $types = PartType::count();
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['blocked_types'])->toBe([])->and($plan['execution_counts']['updates'])->toBe(2);
    $diff = app(CatalogImportVariantPlan::class)->plan($f['csv'], 'full', $plan);
    expect($diff['counts']['variant_prices_change'])->toBe(2);
    universalRun($f);
    expect(PartType::count())->toBe($types)->and(Product::count())->toBe(2);
    foreach ($f['products'] as $p) {
        expect($p->variants()->firstOrFail()->price)->toBe('175.00');
    }
});

test('overlapping approved configuration groups preserve the affected type and execute an independent type', function (): void {
    $f = universalFixture();
    $admin = User::factory()->superAdmin()->create();
    DB::table('catalog_import_configuration_targets')->insert(['source' => 'catalog', 'label' => 'External overlap',
        'label_key' => CatalogImportTypeSchema::bindingKey('External overlap'), 'part_type_id' => $f['upper']->id,
        'approved_by' => $admin->id, 'approved_at' => now()]);
    file_put_contents($f['csv'], "External overlap,-,Левый,ХКС,1 мм,100\n", FILE_APPEND);
    $before = $f['products'][0]->fresh()->getRawOriginal();
    $variants = $f['products'][0]->variants()->get()->map->getRawOriginal()->all();
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['execution_counts']['updates'])->toBe(1)
        ->and(array_column($plan['exceptions'], 'code'))->toContain('conflicting_configuration');
    universalRun($f);
    expect($f['products'][0]->fresh()->getRawOriginal())->toBe($before)
        ->and($f['products'][0]->variants()->get()->map->getRawOriginal()->all())->toBe($variants);
});

test('paired PARTIAL uses the same confirmed evidence and ignores absence without archiving', function (): void {
    $f = universalFixture();
    $f['rows'][2][7] = 0;
    universalWrite($f['source'], $f['rows']);
    $before = $f['products'][1]->fresh()->getRawOriginal();
    $variants = $f['products'][1]->variants()->get()->map->getRawOriginal()->all();
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv'], archiveMissing: false);
    expect($plan['execution_counts'])->toMatchArray(['updates' => 1, 'archive' => 0]);
    $run = universalRun($f, mode: 'excel');
    expect($run->archived_products)->toBe(0)->and($run->prepared_rows['full_scope']['archives'])->toBe([])
        ->and($f['products'][1]->fresh()->getRawOriginal())->toBe($before)
        ->and($f['products'][1]->variants()->get()->map->getRawOriginal()->all())->toBe($variants);
});

test('paired PARTIAL also requires individual decisions for each new automobile', function (): void {
    $f = universalFixture();
    $f['rows'][] = array_replace($f['rows'][2], [2 => 'New partial model', 3 => 'N73', 4 => '2019-2023']);
    universalWrite($f['source'], $f['rows']);
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv'], archiveMissing: false);
    $decisions = [$plan['new_vehicle_identities'][0]['key'] => 'skip'];
    $run = universalRun($f, decisions: $decisions, mode: 'excel');
    expect($run->created_products)->toBe(0)->and(Product::count())->toBe(2)
        ->and(VehicleModel::where('title', 'New partial model')->exists())->toBeFalse();
});

test('the existing administrator page records only individually reviewed type identities', function (): void {
    $f = universalFixture();
    file_put_contents($f['csv'], str_replace('Module / Upper', 'Reviewed external label', file_get_contents($f['csv'])));
    $run = ImportRun::factory()->create(['import_mode' => 'full', 'status' => ImportRunStatus::Ready,
        'stored_path' => basename($f['source']), 'file_hash' => hash_file('sha256', $f['source']),
        'configuration_path' => basename($f['csv']), 'configuration_hash' => hash_file('sha256', $f['csv'])]);
    $admin = User::factory()->superAdmin()->create();
    $this->actingAs($admin);
    $key = CatalogImportTypeSchema::bindingKey('Reviewed external label');
    $page = Livewire::test(CatalogImportPage::class)
        ->call('previewConfigurationImport', $run->id)->assertHasNoErrors();
    PreparedCatalogPreview::finish($run);
    $page->call('refreshPreview')->assertSee('Предпросмотр готов')
        ->set('typeBindingSelections.'.$key, $f['upper']->id)
        ->call('approveTypeBinding', $key)->assertHasNoErrors();
    PreparedCatalogPreview::finish($run);
    $page->call('refreshPreview');
    expect(DB::table('catalog_import_type_bindings')->where('label_key', $key)->value('approved_by'))->toBe($admin->id)
        ->and($page->get('configurationReview')['assortment_counts']['updates'])->toBe(2);
    $page->call('approveTypeBinding', CatalogImportTypeSchema::bindingKey('Unseen label'))->assertStatus(422);
    expect(DB::table('catalog_import_type_bindings')->count())->toBe(1);
});

test('the administrator may explicitly approve a complete CSV configuration target set without editing either file', function (): void {
    $f = universalFixture();
    file_put_contents($f['csv'], "Название,Профиль,Положение,Материал,Толщина металла,Цена\nShared external group,-,Левый,ХКС,1 мм,175\n");
    $hashes = [hash_file('sha256', $f['source']), hash_file('sha256', $f['csv'])];
    $run = ImportRun::factory()->create(['import_mode' => 'full', 'status' => ImportRunStatus::Ready,
        'stored_path' => basename($f['source']), 'file_hash' => $hashes[0],
        'configuration_path' => basename($f['csv']), 'configuration_hash' => $hashes[1]]);
    $admin = User::factory()->superAdmin()->create();
    $this->actingAs($admin);
    $key = CatalogImportTypeSchema::bindingKey('Shared external group');
    $page = Livewire::test(CatalogImportPage::class)
        ->call('previewConfigurationImport', $run->id)->assertHasNoErrors();
    PreparedCatalogPreview::finish($run);
    $page->call('refreshPreview')->set('configurationTargetSelections.'.$key, [$f['upper']->id, $f['lower']->id])
        ->call('approveConfigurationTargets', $key)->assertHasNoErrors();
    PreparedCatalogPreview::finish($run);
    $page->call('refreshPreview');
    expect(DB::table('catalog_import_configuration_targets')->where('label_key', $key)->count())->toBe(2)
        ->and($page->get('configurationReview')['assortment_counts']['updates'])->toBe(2)
        ->and($page->get('configurationReview')['variant_counts']['variant_prices_change'])->toBe(2)
        ->and([hash_file('sha256', $f['source']), hash_file('sha256', $f['csv'])])->toBe($hashes);
});

test('transliteration collisions diagnose vehicle spelling changes without adopting historical IDs', function (): void {
    $f = universalFixture();
    $f['model']->update(['title' => 'Alpha', 'norm_key' => 'alpha']);
    $f['rows'][2][2] = 'Аlpha'; // Cyrillic initial letter must not be silently substituted for Latin A.
    universalWrite($f['source'], $f['rows']);
    $before = array_map(fn ($p) => $p->fresh()->getRawOriginal(), $f['products']);
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['execution_counts'])->toMatchArray(['new' => 0, 'updates' => 0, 'archive' => 0])
        ->and($plan['diagnostics']['counts_by_code'])->toHaveKey('unproven_normalized_vehicle_collision')
        ->and(array_map(fn ($p) => $p->fresh()->getRawOriginal(), $f['products']))->toBe($before);
});

test('a type slug collision is not accepted as proof of a different source spelling', function (): void {
    $f = universalFixture();
    expect(fn () => app(CatalogImportTypeSchema::class)->resolve('Mоdule / Upper')) // Cyrillic о.
        ->toThrow(InvalidArgumentException::class, 'не подтверждено');
    expect(PartType::where('full_slug', $f['upper']->full_slug)->value('id'))->toBe($f['upper']->id);
});

test('removing a complete type from both FULL sources archives only its proven historical products', function (): void {
    $f = universalFixture();
    foreach ($f['rows'] as &$row) {
        array_pop($row);
    }
    unset($row);
    universalWrite($f['source'], $f['rows']);
    file_put_contents($f['csv'], str_replace("Module / Lower,-,Левый,ХКС,1 мм,200\n", '', file_get_contents($f['csv'])));
    $id = $f['products'][1]->id;
    $variantIds = $f['products'][1]->variants()->pluck('id')->all();
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['execution_counts'])->toMatchArray(['updates' => 1, 'archive' => 1]);
    universalRun($f);
    expect($f['products'][1]->fresh()->status->value)->toBe('archived')
        ->and($f['products'][1]->fresh()->id)->toBe($id)
        ->and($f['products'][1]->variants()->pluck('id')->all())->toBe($variantIds);
});

test('a new unbound type replacing a removed type on the same vehicle cannot replace its historical product', function (): void {
    $f = universalFixture();
    $f['rows'][1][7] = 'Replacement';
    universalWrite($f['source'], $f['rows']);
    file_put_contents($f['csv'], str_replace('Module / Lower', 'Module / Replacement', file_get_contents($f['csv'])));
    $before = $f['products'][1]->fresh()->getRawOriginal();
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['execution_counts'])->toMatchArray(['new' => 0, 'updates' => 1, 'archive' => 0])
        ->and(array_column($plan['exceptions'], 'code'))->toContain('unproven_part_type_change');
    universalRun($f);
    expect(Product::count())->toBe(2)->and($f['products'][1]->fresh()->getRawOriginal())->toBe($before)
        ->and(PartType::where('title', 'Replacement')->exists())->toBeFalse();
});

test('removing a whole type in paired PARTIAL preserves the omitted historical product', function (): void {
    $f = universalFixture();
    foreach ($f['rows'] as &$row) {
        array_pop($row);
    }
    unset($row);
    universalWrite($f['source'], $f['rows']);
    file_put_contents($f['csv'], str_replace("Module / Lower,-,Левый,ХКС,1 мм,200\n", '', file_get_contents($f['csv'])));
    $before = $f['products'][1]->fresh()->getRawOriginal();
    $run = universalRun($f, mode: 'excel');
    expect($run->archived_products)->toBe(0)->and($f['products'][1]->fresh()->getRawOriginal())->toBe($before);
});

test('supplier-shaped incomplete rows and maver preserve their cars while independent rows remain eligible', function () {
    $f = universalFixture();
    $other = VehicleGeneration::factory()->create(['title' => 'Q52', 'years_label' => '2010-2014', 'body' => 'Coupe']);
    $product = Product::factory()->create(['part_type_id' => $f['upper']->id, 'import_source' => 'catalog',
        'import_key' => 'catalog:opaque:'.bin2hex(random_bytes(8)), 'status' => 'active']);
    $product->fitments()->create(['vehicle_generation_id' => $other->id, 'is_primary' => true]);
    $before = $product->fresh()->getRawOriginal();
    $car = array_pad(['', $other->model->make->title, $other->model->title, $other->title, '2010-2014', 'Coupe', 1, 1], 16, '');
    $rows = array_fill(0, 2123, array_fill(0, 8, ''));
    $rows[0] = array_pad($f['rows'][0], 16, '');
    $rows[1] = array_pad($f['rows'][1], 16, '');
    $rows[2] = array_pad($f['rows'][2], 16, '');
    // Put the existing detail type at P; the same parser must report the physical column.
    $rows[0][15] = 'Module';
    $rows[1][15] = 'Lower';
    $rows[0][7] = '';
    $rows[1][7] = '';
    $rows[2][7] = '';
    $rows[2][15] = 1;
    $rows[1301] = $car;
    $rows[1301][7] = '';
    $rows[1301][15] = 'maver';
    $rows[2121] = $car;
    $rows[2121][3] = '';
    $rows[2121][4] = '';
    $rows[2121][7] = '';
    $rows[2121][15] = 1;
    $rows[2122] = $car;
    $rows[2122][3] = '';
    $rows[2122][7] = '';
    $rows[2122][15] = 1;
    universalWrite($f['source'], $rows);
    $plan = app(CatalogImportProductPlan::class)->full($f['source'], csvPath: $f['csv']);
    expect($plan['execution_counts']['updates'])->toBe(2)->and($plan['full_scope']['archives'])->toBe([])
        ->and($product->fresh()->getRawOriginal())->toBe($before);
    $errors = collect($plan['exceptions']);
    expect($errors->firstWhere('code', 'invalid_applicability'))->toMatchArray(['row' => 1302, 'field' => 'P']);
    expect($errors->where('row', 2122))->not->toBeEmpty();
    expect($errors->where('row', 2123))->not->toBeEmpty();
    Http::assertNothingSent();
});
