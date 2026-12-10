<?php

namespace App\Services;

use App\Models\Material;
use App\Models\Tenant;

/**
 * Creation of a material (spec §4.2): one path for the screen, the industry
 * preset samples and the nomenclature import.
 */
class MaterialService
{
    public function __construct(protected StockService $stock) {}

    /**
     * A new material with an optional initial balance recorded as a purchase
     * movement (DECISIONS 20): the balance starts at zero and is filled by
     * the movement below, so an initial quantity is not counted twice.
     *
     * @param  array<string, mixed>  $attributes  name, unit, price (kopecks), min_stock_qty, lot_size, stock_qty
     */
    public function create(Tenant $tenant, array $attributes, ?int $userId = null): Material
    {
        $material = $tenant->materials()->create(['stock_qty' => 0] + $attributes);

        $initialQty = (float) ($attributes['stock_qty'] ?? 0);

        if ($initialQty > 0) {
            $this->stock->receive($material, $initialQty, $userId);
        }

        return $material;
    }
}
