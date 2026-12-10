<?php

namespace App\Services\Costing;

use App\Models\Material;

/**
 * The MVP strategy (addendum №1 §2.6): the current price of the reference.
 * The only place in the write-off and the fact paths allowed to read
 * `materials.price`.
 */
class CurrentPriceStrategy implements CostingStrategy
{
    public function unitPrice(Material $material): int
    {
        return (int) $material->price;
    }
}
