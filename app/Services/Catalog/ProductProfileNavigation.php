<?php

namespace App\Services\Catalog;

use App\Models\PartType;
use App\Models\Product;
use App\Models\ProductFitment;
use App\Services\StorefrontProductAvailability;

final class ProductProfileNavigation
{
    private const GROUPS = [
        'Порог' => ['Стандартный', 'Увеличенный'],
        'Арка' => ['Задняя', 'Передняя', 'Внутренняя задняя', 'Внутренняя передняя'],
        'Пенка' => ['Задней двери', 'Передней двери', 'Багажника'],
    ];

    public function __construct(private readonly StorefrontProductAvailability $availability) {}

    /** @return array<int, array{label:string,url:string,active:bool}> */
    public function links(Product $product, ?ProductFitment $fitment): array
    {
        $type = $product->partType;
        if (! $type?->parent_id) {
            return [];
        }
        $tree = app(PartTypeTreeService::class);
        $definitions = app(PartTypeDefinitionRegistry::class)->flattened($tree);
        $paths = [];
        foreach (self::GROUPS as $root => $children) {
            $prefix = $tree->slugForTitle($root).'/';
            $group = [];
            foreach ($children as $child) {
                $path = $prefix.$tree->slugForTitle($child);
                if (isset($definitions[$path])) {
                    $group[$path] = $child;
                }
            }
            if (isset($group[$type->full_slug])) {
                $paths = $group;
                break;
            }
        }
        if ($paths === []) {
            return [];
        }
        $types = PartType::query()->where('parent_id', $type->parent_id)->where('is_active', true)
            ->whereIn('full_slug', array_keys($paths))->get(['id', 'full_slug'])->keyBy('full_slug');
        $products = collect();
        if ($fitment !== null) {
            // A generation ID includes make/model, body, platform and restyling.
            // Keep free-form applicability restrictions equal rather than guessing their meaning.
            $candidates = $this->availability->products(Product::query())
                ->whereIn('part_type_id', $types->pluck('id'))
                ->where('part_type_id', '!=', $type->id)
                ->whereHas('variants', fn ($query) => $this->availability->variants($query))
                ->whereHas('fitments', fn ($query) => $query
                    ->where('vehicle_generation_id', $fitment->vehicle_generation_id)
                    ->where('note', $fitment->note))
                ->selectRaw('MIN(products.id)')->groupBy('part_type_id');
            // One deterministic destination per type, bounded by the small group size.
            $products = Product::query()->whereIn('id', $candidates)
                ->get(['id', 'slug', 'part_type_id'])->keyBy('part_type_id');
        }
        $links = [];
        foreach ($paths as $path => $label) {
            $sibling = $types->get($path);
            $active = $path === $type->full_slug;
            $target = $active ? $product : ($sibling ? $products->get($sibling->id) : null);
            if ($target === null) {
                continue;
            }
            $params = ['productSlug' => $target->slug];
            if ($fitment !== null) {
                $params['generation'] = $fitment->vehicle_generation_id;
            }
            $links[] = ['label' => $label, 'url' => route('products.show', $params), 'active' => $active];
        }

        return $links;
    }
}
