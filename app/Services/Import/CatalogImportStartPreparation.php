<?php

namespace App\Services\Import;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Ephemeral reuse within ONE start, fenced by an exact catalogue snapshot before application. */
final class CatalogImportStartPreparation
{
    private ?array $plans = null;

    public function run(callable $work): mixed
    {
        $previous = $this->plans;
        $this->plans = [];
        try {
            return $work();
        } finally {
            $this->plans = $previous;
        }
    }

    public function remember(array $inputs, callable $work): array
    {
        if ($this->plans === null) {
            return $work();
        }
        $key = hash('sha256', json_encode($inputs, JSON_THROW_ON_ERROR));

        return $this->plans[$key] ??= $work();
    }

    /** Raw bounded batches, not 150k hydrated variants or an unbounded PDO result. */
    public function fingerprint(): string
    {
        $hash = hash_init('sha256');
        foreach (['products', 'product_variants', 'product_variant_option_values', 'product_fitments', 'product_images',
            'product_characteristics', 'vehicle_makes', 'vehicle_models', 'vehicle_generations', 'part_types', 'product_categories',
            'product_option_groups', 'product_option_values', 'product_option_templates', 'product_option_template_items',
            'catalog_configurations', 'catalog_import_protections', 'catalog_import_type_bindings', 'catalog_import_configuration_targets', 'catalog_matrix_sources'] as $table) {
            hash_update($hash, $table."\n");
            if (! Schema::hasTable($table)) {
                hash_update($hash, 'missing');

                continue;
            }
            $key = $table === 'catalog_import_protections' ? 'product_id' : 'id';
            DB::table($table)->chunkById(500, function ($rows) use ($hash, $table): void {
                foreach ($rows as $row) {
                    $attributes = (array) $row;
                    // Inventory changes belong to orders, are preserved by synchronization and do not alter this plan.
                    if ($table === 'product_variants') {
                        unset($attributes['stock_quantity'], $attributes['updated_at']);
                    }
                    hash_update($hash, json_encode($attributes, JSON_THROW_ON_ERROR)."\n");
                }
            }, $key);
        }

        return hash_final($hash);
    }

    public function assertFresh(string $expected): void
    {
        if (! hash_equals($expected, $this->fingerprint())) {
            throw new RuntimeException('Каталог изменился во время подготовки старта. Требуется новый предпросмотр.');
        }
    }
}
