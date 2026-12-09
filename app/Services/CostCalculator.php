<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Tenant;
use App\Support\TenantSettings;

/**
 * Cost and price calculation by the tech card (spec §5):
 *
 *   materials = Σ(product_materials.qty × materials.price)
 *   labor     = product.labor_hours × tenant.hourly_rate
 *   cost      = (materials + labor) × (1 + overhead_percent / 100)
 *   price     = round_to_step(cost × (1 + markup_percent / 100), rounding_step)
 *   profit    = price − cost
 *   margin    = profit / price
 *
 * Money is returned in kopecks (integer), margin as a fraction (0.25 = 25 %).
 */
class CostCalculator
{
    /** Quantities are stored with three decimal places. */
    protected const QTY_SCALE = 1000;

    public function __construct(protected TenantSettings $settings) {}

    /**
     * @param  float|null  $markupOverride  markup in percent for recalculation without saving
     *                                      (the markup slider); null — product's own markup,
     *                                      or the workspace default when the product has none
     * @return array{materials: int, labor: int, cost: int, price: int, profit: int, margin: float|null}
     */
    public function calculate(Product $product, ?float $markupOverride = null): array
    {
        $tenant = $product->tenant;

        $materials = $this->materialsCost($product);
        $labor = $this->laborCost($product, $tenant);
        $cost = $this->cost($materials, $labor, $tenant);
        $markup = $markupOverride ?? $product->markup_percent ?? $this->settings->defaultMarkupPercent($tenant);
        $price = $this->price($cost, (float) $markup, $tenant);
        $profit = $price - $cost;

        return [
            'materials' => $materials,
            'labor' => $labor,
            'cost' => $cost,
            'price' => $price,
            'profit' => $profit,
            'margin' => $price > 0 ? (float) $profit / $price : null,
        ];
    }

    /**
     * Sum of qty × purchase price over the composition.
     */
    public function materialsCost(Product $product): int
    {
        $total = 0;

        foreach ($product->materials as $material) {
            $total += $this->lineCost((float) $material->pivot->qty, $material->price);
        }

        return $total;
    }

    /**
     * Cost of one composition line: qty × purchase price, rounded to a kopeck.
     */
    public function lineCost(float $qty, int $price): int
    {
        $thousandths = (int) round($qty * self::QTY_SCALE);

        return (int) round($thousandths * $price / self::QTY_SCALE);
    }

    protected function laborCost(Product $product, ?Tenant $tenant): int
    {
        return (int) round(((float) $product->labor_hours) * $this->settings->hourlyRate($tenant));
    }

    protected function cost(int $materials, int $labor, ?Tenant $tenant): int
    {
        $overhead = $this->settings->overheadPercent($tenant);

        return (int) round(($materials + $labor) * (1 + $overhead / 100));
    }

    /**
     * Price rounded UP to the workspace rounding step (assumption: always up,
     * so that the recommended price never falls below the markup).
     */
    protected function price(int $cost, float $markupPercent, ?Tenant $tenant): int
    {
        $raw = (int) round($cost * (1 + $markupPercent / 100));
        $step = $this->settings->roundingStep($tenant);

        if ($step <= 1) {
            return $raw;
        }

        return (int) (ceil($raw / $step) * $step);
    }
}
