<?php

use App\Enums\ImportRunStatus;
use App\Models\CatalogConfiguration;
use App\Models\ImportRun;
use App\Models\PartType;
use App\Models\User;
use App\Services\Catalog\CatalogConfigurationInstallation;
use App\Services\Catalog\CatalogConfigurations;
use App\Services\Import\CatalogImportIdentity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

function startPerformanceFixture(int $count, int $parts = 1): array
{
    $types = collect(range(1, $parts))->map(fn ($n) => PartType::factory()->create(['title' => $n === 1 ? 'Startup module' : 'Startup module '.$n, 'parent_id' => null]));
    $type = $types->first();
    $csv = Storage::disk('local')->path('startup.csv');
    $stream = fopen($csv, 'wb');
    fputcsv($stream, ['Название', 'Профиль', 'Положение', 'Материал', 'Толщина металла', 'Цена'], escape: '');
    foreach ($types as $csvType) {
        foreach (['Левый', 'Правый'] as $position) {
            foreach (['ХКС', 'Оцинковка'] as $material) {
                foreach (['1 мм', '1,5 мм'] as $thickness) {
                    fputcsv($stream, [$csvType->title, '-', $position, $material, $thickness, '125'], escape: '');
                }
            }
        }
    }
    fclose($stream);
    app(CatalogConfigurations::class)->install($csv);
    $configurations = CatalogConfiguration::whereIn('part_type_id', $types->pluck('id'))->get()->groupBy('part_type_id');
    DB::table('vehicle_makes')->insert(['id' => 1, 'title' => 'Startup make', 'norm_key' => 'startup-make', 'slug' => 'startup-make', 'is_active' => true]);
    $xlsx = Storage::disk('local')->path('startup.xlsx');
    $writer = new Writer;
    $writer->openToFile($xlsx);
    $writer->addRow(Row::fromValues(['', '', '', '', '', '', ...$types->pluck('title')->all()]));
    $writer->addRow(Row::fromValues(['Фото', 'Марка', 'Модель', 'Поколение', 'Годы', 'Кузов', ...$types->pluck('title')->all()]));
    $models = $generations = $products = $fitments = $variants = [];
    $norm = CatalogImportIdentity::structuralKey('First', '2000-2005', 'Body');
    for ($i = 1; $i <= $count; $i++) {
        $models[] = ['id' => $i, 'vehicle_make_id' => 1, 'title' => 'Model '.$i, 'norm_key' => 'model-'.$i, 'slug' => 'model-'.$i, 'is_active' => true];
        $generations[] = ['id' => $i, 'vehicle_model_id' => $i, 'title' => 'First', 'norm_key' => $norm, 'slug' => 'first', 'years_label' => '2000-2005', 'body' => 'Body', 'is_active' => true];
        foreach ($types as $type) {
            $productId = count($products) + 1;
            $configurationsForType = $configurations->get($type->id);
            $products[] = ['id' => $productId, 'title' => 'Startup '.$productId, 'slug' => 'startup-'.$productId, 'status' => 'active',
                'part_type_id' => $type->id, 'product_type' => 'auto_part', 'import_source' => 'catalog',
                'import_key' => CatalogImportIdentity::fromSegments('catalog', 'startup-make', 'model-'.$i, $norm, $type->full_slug),
                'price' => 125, 'price_mode' => 'inherited', 'configuration_managed' => true, 'product_option_template_id' => $configurationsForType->first()->product_option_template_id];
            $fitments[] = ['id' => $productId, 'product_id' => $productId, 'vehicle_generation_id' => $i, 'is_primary' => true];
            foreach ($configurationsForType as $index => $c) {
                $variants[] = ['id' => count($variants) + 1, 'product_id' => $productId, 'title' => 'Offer '.$index, 'price' => 125, 'price_mode' => 'inherited',
                    'catalog_configuration_id' => $c->id, 'options' => json_encode($c->snapshot()), 'is_active' => true, 'is_default' => $index === 0];
            }
        }
        $writer->addRow(Row::fromValues(['', 'Startup make', 'Model '.$i, 'First', '2000-2005', 'Body', ...array_fill(0, $parts, 1)]));
    }
    $writer->close();
    foreach (['vehicle_models' => $models, 'vehicle_generations' => $generations, 'products' => $products, 'product_fitments' => $fitments, 'product_variants' => $variants] as $table => $rows) {
        foreach (array_chunk($rows, 100) as $batch) {
            DB::table($table)->insert($batch);
        }
    }
    unset($models, $generations, $products, $fitments, $variants, $rows, $batch);
    $run = ImportRun::factory()->create(['type' => 'catalog', 'import_mode' => 'full', 'status' => ImportRunStatus::Ready,
        'stored_path' => basename($xlsx), 'file_hash' => hash_file('sha256', $xlsx),
        'configuration_path' => basename($csv), 'configuration_hash' => hash_file('sha256', $csv)]);
    $admin = User::factory()->superAdmin()->create();
    $installation = app(CatalogConfigurationInstallation::class);
    $review = $installation->previewImport($run);
    expect($review['execution_allowed'])->toBeTrue();
    $installation->confirmImport($run, $admin, $review['confirmation']);

    return compact('run', 'xlsx', 'csv', 'admin');
}
