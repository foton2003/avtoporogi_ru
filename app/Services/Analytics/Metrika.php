<?php

namespace App\Services\Analytics;

use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Str;

/** Only catalog snapshots enter analytics; never serialize customer models or requests. */
class Metrika
{
    public function enabled(): bool
    {
        return (bool) config('metrika.enabled');
    }

    public function lead(): array
    {
        return $this->enabled() ? [['id' => (string) Str::uuid(), 'goal' => 'lead']] : [];
    }

    public function cart(CartItem $item, int $delta): array
    {
        if (! $this->enabled() || $delta === 0) {
            return [];
        }

        return $this->event($delta > 0 ? 'add' : 'remove', [$this->product(
            $item->product_id, $item->product_variant_id, $item->title_snapshot,
            $item->price_snapshot, abs($delta),
        )]);
    }

    public function detail(Product $product, ProductVariant $variant): array
    {
        return $this->enabled() ? $this->event('detail', [$this->product(
            $product->getKey(), $variant->getKey(), $product->title,
            $variant->price ?? $product->price, 1,
        )]) : [];
    }

    public function purchase(Order $order): array
    {
        if (! $this->enabled()) {
            return [];
        }

        $products = $order->items->map(function ($item): array {
            $product = $this->product($item->product_id, $item->product_variant_id,
                $item->title_snapshot, $item->price_snapshot, $item->quantity);
            $product['discount'] = round((float) $item->discount_snapshot / max(1, (int) $item->quantity), 2);

            return $product;
        })->all();

        return $this->event('purchase', $products, [
            'id' => (string) $order->number,
            'revenue' => (float) $order->total,
        ], 'purchase:'.$order->number);
    }

    private function product($productId, $variantId, $name, $price, int $quantity): array
    {
        return [
            ...($variantId || $productId ? ['id' => $variantId ? 'variant:'.$variantId : 'product:'.$productId] : []),
            'name' => (string) $name,
            'price' => (float) $price,
            'quantity' => $quantity,
        ];
    }

    private function event(string $action, array $products, ?array $actionField = null, ?string $id = null): array
    {
        $data = ['products' => $products];
        if ($actionField !== null) {
            $data['actionField'] = $actionField;
        }

        return [['id' => $id ?? (string) Str::uuid(), 'ecommerce' => [
            'currencyCode' => 'RUB', $action => $data,
        ]]];
    }
}
