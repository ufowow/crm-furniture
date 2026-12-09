<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Material;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Presentation of a material for the materials and stock screens. The purchase
 * price is financial data (spec §6.3): without finance.view_cost or
 * products.view_cost the key is omitted from the payload, not set to null.
 */
trait PresentsMaterials
{
    /**
     * @return array<string, mixed>
     */
    protected function presentMaterial(Material $material, ?Authenticatable $user): array
    {
        $data = [
            'id' => $material->id,
            'name' => $material->name,
            'unit' => $material->unit,
            'stock_qty' => (float) $material->stock_qty,
            'min_stock_qty' => (float) $material->min_stock_qty,
            'lot_size' => $material->lot_size === null ? null : (float) $material->lot_size,
            'is_low' => $this->stock->isLow($material),
        ];

        if ($user?->fieldsCostVisible()) {
            $data['price'] = $material->price;
        }

        return $data;
    }
}
