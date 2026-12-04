<?php

use App\Services\Catalog\CatalogConfigurationSource;

// CSV parsing uses Laravel validation/facades; run with a bootstrapped application.
uses(\Tests\TestCase::class, \Illuminate\Foundation\Testing\RefreshDatabase::class);

it('accepts current and legacy source labels for the one universal inner arch without generating extra combinations', function (): void {
    $parent = \App\Models\PartType::factory()->create(['title' => 'Арка']);
    $type = \App\Models\PartType::factory()->create(['title' => 'Внутренняя универсальная', 'parent_id' => $parent->id]);
    $schema = app(\App\Services\Import\CatalogImportTypeSchema::class);
    expect($schema->resolve('Барабан'))->not->toBe($type->full_slug);
    $admin = \App\Models\User::factory()->superAdmin()->create();
    \Illuminate\Support\Facades\DB::table('catalog_import_type_bindings')->insert([
        'source' => 'catalog', 'label' => 'Барабан', 'label_key' => $schema::bindingKey('Барабан'),
        'part_type_id' => $type->id, 'approved_by' => $admin->id, 'approved_at' => now(),
    ]);
    $schema->refresh();
    expect($schema->resolve('Барабан'))->toBe($type->full_slug);

    $csv = tempnam(sys_get_temp_dir(), 'catalog-config-');
    try {
        // The thickness contains a comma and must be quoted in CSV.
        file_put_contents($csv, "Название,Профиль,Положение,Материал,Толщина металла,Цена\n".
            "Арка внутренняя универсальная,-,Левый,ХКС,\"0,8 мм\",2100\n");
        $rows = app(CatalogConfigurationSource::class)->read($csv);
        expect($rows)->toHaveCount(1)
            ->and($rows[0]['type'])->toBe('arka/vnutrenniaia-universalnaia')
            ->and($rows[0]['price'])->toBe('2100.00');
    } finally {
        @unlink($csv);
    }
});
