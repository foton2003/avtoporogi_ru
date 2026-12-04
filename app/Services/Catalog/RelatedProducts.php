<?php

namespace App\Services\Catalog;

use App\Enums\StockStatus;
use App\Models\Product;
use App\Models\ProductFitment;
use App\Models\ProductVariant;
use App\Services\PublicProductCategoryVisibility;
use App\Services\StorefrontProductAvailability;
use App\ViewModels\ProductCardViewModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;

final class RelatedProducts
{
    private const RULES = [
        'porog/standartnyi' => ['usilitel', 'soedinitel', 'tortsevaia-zaglushka'],
        'porog/uvelichennyi' => ['usilitel', 'soedinitel', 'tortsevaia-zaglushka'],
        'arka/zadniaia' => ['arka/vnutrenniaia-zadniaia', 'arka/peredniaia', 'baraban'],
        'arka/peredniaia' => ['arka/vnutrenniaia-peredniaia', 'arka/zadniaia'],
    ];

    public function __construct(private readonly StorefrontProductAvailability $availability) {}

    /** @return Collection<int, ProductCardViewModel> */
    public function forProduct(Product $source, ?ProductFitment $selectedFitment = null): Collection
    {
        $paths = self::RULES[$source->partType?->full_slug] ?? [];
        if ($paths === [] || ! $source->isAutoPart()) {
            return collect();
        }

        // A generation FK identifies one model/make, body, years, platform and restyling.
        // Free-text notes cannot prove compatibility, even when their text matches.
        $generations = $source->fitments->filter(fn (ProductFitment $fitment): bool => ($selectedFitment === null || ($selectedFitment->product_id === $source->getKey()
                && $fitment->vehicle_generation_id === $selectedFitment->vehicle_generation_id))
            && blank($fitment->note) && filled($fitment->generation?->body)
            && $fitment->generation->is_active && $fitment->generation->model?->is_active
            && $fitment->generation->model->make?->is_active
        )->pluck('vehicle_generation_id')->unique()->all();
        if ($generations === []) {
            return collect();
        }

        $found = collect();
        $query = $this->availability->products(Product::query())
            ->whereKeyNot($source->getKey())
            ->where('product_type', $source->product_type->value)
            ->whereHas('partType', fn (Builder $q) => $q->whereIn('full_slug', $paths))
            ->whereHas('fitments', fn (Builder $q) => $q->whereIn('vehicle_generation_id', $generations)
                ->where(fn (Builder $q) => $q->whereNull('note')->orWhere('note', '')))
            ->whereHas('variants', fn (Builder $q) => $this->purchasableVariants($q))
            ->with([
                'variants' => fn ($q) => $this->purchasableVariants($q)->orderByDesc('is_default')->orderBy('id'),
                'variants.optionValues.group', 'variants.configuration',
                'mainImage', 'visibleImages', 'partType',
            ])
            ->orderBy('position')->orderBy('title')->orderBy('id');

        // Bounded batches also handle managed variants whose signatures fail the existing guard.
        // No per-type queries and no unbounded collection of catalogue products.
        $cursor = null;
        $categories = null;
        while (true) {
            $batch = (clone $query)
                ->whereHas('partType', fn (Builder $q) => $q->whereNotIn('full_slug', $found->keys()))
                ->when($cursor !== null, fn (Builder $q) => $q->whereRaw(
                    '(products.position, products.title, products.id) > (?, ?, ?)',
                    [$cursor->position, $cursor->title, $cursor->id],
                ))
                ->limit(48)->get();
            if ($batch->isNotEmpty()) {
                // Reuse the existing public tree with parent relations attached at every depth.
                $categories ??= app(PublicProductCategoryVisibility::class)->categories();
            }
            foreach ($batch as $product) {
                $product->setRelation('category', $categories->get($product->product_category_id));
                $product->variants->each(fn (ProductVariant $v) => $v->setRelation('product', $product));
                $product->setRelation('variants', $product->variants->filter(
                    fn (ProductVariant $v): bool => $this->availability->isPurchasable($v)
                )->values());
                $path = $product->partType->full_slug;
                if ($product->variants->isNotEmpty() && ! $found->has($path)) {
                    $found->put($path, ProductCardViewModel::fromProduct($product));
                }
            }
            $cursor = $batch->last();
            if ($batch->count() < 48 || $found->count() === count($paths)) {
                break;
            }
        }

        return collect($paths)->map(fn (string $path) => $found->get($path))->filter()->unique('id')->values();
    }

    private function purchasableVariants(Builder|Relation $query): Builder|Relation
    {
        return $this->availability->variants($query)
            ->whereRaw('coalesce(product_variants.price, (select price from products where products.id = product_variants.product_id), 0) > 0')
            ->where('stock_status', '!=', StockStatus::OutOfStock->value)
            ->where(fn ($q) => $q->where('stock_status', '!=', StockStatus::InStock->value)
                ->orWhereNull('stock_quantity')->orWhere('stock_quantity', '>=', 1));
    }
}
