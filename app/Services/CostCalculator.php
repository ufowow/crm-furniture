<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductLine;
use App\Models\Tenant;
use App\Support\TenantSettings;

/**
 * Cost and price calculation by the tech card (spec §5, v0.2):
 *
 *   line_cost       = qty × price of the material or operation
 *   materials_cost  = Σ line_cost over the material lines
 *   operations_cost = Σ line_cost over the operation lines (including «Работа»)
 *   cost            = (materials_cost + operations_cost) × (1 + overhead_percent / 100)
 *   price           = round_to_step(cost × (1 + markup_percent / 100), rounding_step)
 *                     or products.fixed_price when price_mode = fixed
 *   profit          = price − cost
 *   margin          = profit / price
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
     *                                      or the workspace default when the product has none.
     *                                      Ignored for a fixed price (spec §4.2): the slider
     *                                      is not shown for such products
     * @return array{materials: int, operations: int, cost: int, price: int, profit: int, margin: float|null}
     */
    public function calculate(Product $product, ?float $markupOverride = null): array
    {
        $tenant = $product->tenant;

        $materials = $this->materialsCost($product);
        $operations = $this->operationsCost($product);
        $cost = $this->cost($materials, $operations, $tenant);

        // A fixed price does not follow the cost: no markup, no rounding.
        if ($product->price_mode === Product::PRICE_MODE_FIXED) {
            return $this->result($materials, $operations, $cost, (int) ($product->fixed_price ?? 0));
        }

        $markup = $markupOverride
            ?? ($product->markup_percent === null ? null : (float) $product->markup_percent)
            ?? $this->settings->defaultMarkupPercent($tenant);

        return $this->result($materials, $operations, $cost, $this->price($cost, $markup, $tenant));
    }

    /**
     * Sum of qty × price over the material lines of the composition (spec §5).
     */
    public function materialsCost(Product $product): int
    {
        return $this->linesCost($product, ProductLine::TYPE_MATERIAL);
    }

    /**
     * Sum of qty × price over the operation lines, the «Работа» hours included.
     */
    public function operationsCost(Product $product): int
    {
        return $this->linesCost($product, ProductLine::TYPE_OPERATION);
    }

    /**
     * Cost of one composition line: qty × price, rounded to a kopeck.
     */
    public function lineCost(float $qty, int $price): int
    {
        $thousandths = (int) round($qty * self::QTY_SCALE);

        return (int) round($thousandths * $price / self::QTY_SCALE);
    }

    /**
     * Price rounded UP to the workspace rounding step (assumption: always up,
     * so that the recommended price never falls below the markup). Public:
     * the profit report reuses it for the suggested price of a low-margin
     * order (spec §5 rule 4).
     */
    public function price(int $cost, float $markupPercent, ?Tenant $tenant): int
    {
        $raw = (int) round($cost * (1 + $markupPercent / 100));
        $step = $this->settings->roundingStep($tenant);

        if ($step <= 1) {
            return $raw;
        }

        return (int) (ceil($raw / $step) * $step);
    }

    /**
     * @return array<int, array{0: ProductLine, 1: Material|Operation|null}>
     */
    protected function lines(Product $product, string $type): array
    {
        return $product->lines
            ->filter(fn (ProductLine $line) => $line->line_type === $type)
            ->map(fn (ProductLine $line) => [$line, $type === ProductLine::TYPE_MATERIAL ? $line->material : $line->operation])
            ->values()
            ->all();
    }

    protected function linesCost(Product $product, string $type): int
    {
        $total = 0;

        foreach ($this->lines($product, $type) as [$line, $reference]) {
            $total += $reference === null ? 0 : $this->lineCost((float) $line->qty, $reference->price);
        }

        return $total;
    }

    protected function cost(int $materials, int $operations, ?Tenant $tenant): int
    {
        $overhead = $this->settings->overheadPercent($tenant);

        return (int) round(($materials + $operations) * (1 + $overhead / 100));
    }

    /**
     * @return array{materials: int, operations: int, cost: int, price: int, profit: int, margin: float|null}
     */
    protected function result(int $materials, int $operations, int $cost, int $price): array
    {
        $profit = $price - $cost;

        return [
            'materials' => $materials,
            'operations' => $operations,
            'cost' => $cost,
            'price' => $price,
            'profit' => $profit,
            'margin' => $price > 0 ? (float) $profit / $price : null,
        ];
    }
}
