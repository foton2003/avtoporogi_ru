<?php

namespace Tests\Support;

use App\Models\PartType;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductFitment;
use App\Models\VehicleGeneration;
use App\Models\VehicleMake;
use App\Models\VehicleModel;
use App\Services\Catalog\PartTypeDefinitionRegistry;

final class RelatedProductsFixture
{
    /** Real catalogue identities; no source aliases, bindings or invented numeric IDs. */
    public static function types(): void
    {
        $root = ProductCategory::factory()->create(['title' => 'Кузовные детали']);
        $branch = ProductCategory::factory()->create(['title' => 'Ремонтные элементы кузова', 'parent_id' => $root->id]);
        foreach (app(PartTypeDefinitionRegistry::class)->definitions() as $definition) {
            $category = ProductCategory::factory()->create(['parent_id' => $branch->id]);
            $parent = PartType::factory()->forCategory($category)->create(['title' => $definition['title'], 'is_active' => true]);
            foreach ($definition['children'] ?? [] as $child) {
                PartType::factory()->forCategory($category)->create(['title' => $child['title'], 'parent_id' => $parent->id, 'is_active' => true]);
            }
        }
        PartType::factory()->create(['title' => 'Барабан', 'is_active' => true]);
    }

    public static function product(string $path, VehicleGeneration $generation, array $attributes = [], ?string $note = null): Product
    {
        $type = PartType::where('full_slug', $path)->firstOrFail();
        $product = Product::factory()->forPartType($type)->withDefaultVariant()->create(array_replace([
            'product_category_id' => null, 'position' => 0,
            'title' => $type->full_title.' для '.$generation->model->make->title.' '.$generation->model->title.' '.$generation->title,
        ], $attributes));
        $product->variants()->update(['stock_quantity' => 10]);
        ProductFitment::factory()->forProduct($product)->forVehicleGeneration($generation)->primary()->create(['note' => $note]);

        return $product;
    }

    public static function alfaScenario(): array
    {
        $alfaMake = VehicleMake::factory()->create(['title' => 'Alfa Romeo']);
        $alfaModel = VehicleModel::factory()->forMake($alfaMake)->create(['title' => '156']);
        $alfa = VehicleGeneration::factory()->forVehicleModel($alfaModel)->create(['title' => '1', 'body' => 'Седан 4 дв.']);
        $acuraMake = VehicleMake::factory()->create(['title' => 'Acura']);
        $acuraModel = VehicleModel::factory()->forMake($acuraMake)->create(['title' => 'Integra']);
        $acura = VehicleGeneration::factory()->forVehicleModel($acuraModel)->create(['title' => '3', 'body' => 'Седан 4 дв.']);
        $source = self::product('arka/peredniaia', $acura, ['title' => 'Передняя арка с несколькими применяемостями']);
        ProductFitment::factory()->forProduct($source)->forVehicleGeneration($alfa)->create(['note' => null, 'is_primary' => false]);
        $alfaInner = self::product('arka/vnutrenniaia-peredniaia', $alfa, ['title' => 'Передняя внутренняя арка Alfa Romeo 156', 'position' => 20]);
        $alfaRear = self::product('arka/zadniaia', $alfa, ['title' => 'Задняя арка Alfa Romeo 156', 'position' => 20]);
        $acuraInner = self::product('arka/vnutrenniaia-peredniaia', $acura, ['title' => 'Передняя внутренняя арка Acura Integra', 'position' => 0]);
        $acuraRear = self::product('arka/zadniaia', $acura, ['title' => 'Задняя арка Acura Integra', 'position' => 0]);
        self::product('baraban', $alfa);
        self::product('arka/vnutrenniaia-zadniaia', $alfa);

        return compact('source', 'alfa', 'acura', 'alfaInner', 'alfaRear', 'acuraInner', 'acuraRear');
    }
}
