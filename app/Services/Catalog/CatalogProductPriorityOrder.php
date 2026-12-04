<?php

namespace App\Services\Catalog;

use Illuminate\Database\Eloquent\Builder;

final class CatalogProductPriorityOrder
{
    public static function apply(Builder $products): Builder
    {
        return $products
            ->orderByRaw("
                CASE
                    WHEN products.part_type_id IN (
                        SELECT part_types.id
                        FROM part_types
                        WHERE part_types.full_slug IN ('porog', 'arka')
                           OR part_types.full_slug LIKE 'porog/%'
                           OR part_types.full_slug LIKE 'arka/%'
                    ) THEN 0
                    ELSE 1
                END
            ")
            ->orderBy('position')
            ->orderBy('title')
            ->orderBy('id');
    }
}
