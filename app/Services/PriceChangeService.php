<?php

namespace App\Services;

use App\Models\Material;
use App\Models\Operation;
use App\Models\PriceChange;
use App\Models\Product;
use App\Models\Tenant;
use App\Support\AuditLogger;
use App\Support\NotificationEvents;
use App\Support\TenantSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The journal of the price changes (spec §5 rule 7, addendum №1 §2.4): every
 * actual change of a material or an operation price writes a `price_changes`
 * row and an audit entry — with the source («manual» by hand, «receipt» by
 * the last purchase) and the author. A growth by `price_alert_percent` and
 * more checks the margins of the fixed-price products and raises
 * `price.margin_drop` (spec §5 rule 10, §15.2): the products with
 * `price_mode = auto` follow the cost and need no warning.
 */
class PriceChangeService
{
    public function __construct(
        protected AuditLogger $audit,
        protected TenantSettings $settings,
        protected CostCalculator $calculator,
        protected NotificationService $notifications,
    ) {}

    /**
     * Changes the price of the reference and records the change. Nothing is
     * written when the value does not change (the same price is not an
     * event).
     */
    public function apply(Model $entity, int $newPrice, string $source, ?int $userId): void
    {
        $oldPrice = (int) $entity->price;

        if ($newPrice === $oldPrice) {
            return;
        }

        $entity->update(['price' => $newPrice]);

        $this->record($entity, $oldPrice, $newPrice, $source, $userId);
    }

    /**
     * The journal row and the audit entry of an already made change.
     */
    public function record(Model $entity, int $oldPrice, int $newPrice, string $source, ?int $userId): void
    {
        if ($oldPrice === $newPrice) {
            return;
        }

        PriceChange::create([
            'entity_type' => $entity instanceof Material ? PriceChange::ENTITY_MATERIAL : PriceChange::ENTITY_OPERATION,
            'entity_id' => $entity->getKey(),
            'old_price' => $oldPrice,
            'new_price' => $newPrice,
            'source' => $source,
            'changed_at' => now(),
            'changed_by' => $userId,
        ]);

        $this->audit->log($this->actionOf($entity), $this->entityOf($entity), (int) $entity->getKey(), [
            'name' => $entity->name,
            'price' => ['old' => $oldPrice, 'new' => $newPrice],
            'source' => $source,
        ]);

        $this->notifyMarginDrop($entity, $oldPrice, $newPrice);
    }

    /**
     * Rule 10 (spec §5): a growth of the price by `price_alert_percent` and
     * more — the fixed-price products with this line get their cost
     * recalculated by the new price; the margin below the workspace
     * threshold raises the financial event. Without the setting in the
     * workspace — no alert at all.
     */
    protected function notifyMarginDrop(Model $entity, int $oldPrice, int $newPrice): void
    {
        $tenant = $entity->tenant;
        $alertPercent = $this->settings->priceAlertPercent($tenant);

        if ($alertPercent === null || $oldPrice <= 0 || $newPrice <= $oldPrice) {
            return;
        }

        $growth = (($newPrice - $oldPrice) / $oldPrice) * 100;

        if ($growth < $alertPercent) {
            return;
        }

        $lowMarginThreshold = $this->settings->lowMarginThresholdPercent($tenant);
        $today = $this->settings->now($tenant)->toDateString();

        foreach ($this->productsWith($tenant, $entity) as $product) {
            // auto: the sale price follows the cost — no warning (rule 10).
            if ($product->price_mode !== Product::PRICE_MODE_FIXED || (int) $product->fixed_price <= 0) {
                continue;
            }

            $cost = $this->calculator->calculate($product)['cost'];
            $marginPercent = ((int) $product->fixed_price - $cost) / (int) $product->fixed_price * 100;

            if ($marginPercent >= $lowMarginThreshold) {
                continue;
            }

            $this->notifications->notify(
                $tenant,
                NotificationEvents::PRICE_MARGIN_DROP,
                [
                    'name' => $entity->name,
                    'percent' => rtrim(rtrim(number_format($growth, 1, '.', ''), '0'), '.'),
                    'product_term' => $product->name,
                    'margin_percent' => rtrim(rtrim(number_format($marginPercent, 1, '.', ''), '0'), '.'),
                ],
                dedupKey: 'price.margin_drop:'.$product->id.':'.$today,
                financial: true,
            );
        }
    }

    /**
     * The products of the workspace with the changed line of the composition.
     *
     * @return Collection<int, Product>
     */
    protected function productsWith(Tenant $tenant, Model $entity): Collection
    {
        $column = $entity instanceof Operation ? 'operation_id' : 'material_id';

        return $tenant->products()
            ->whereHas('lines', fn ($query) => $query->where($column, $entity->getKey()))
            ->get();
    }

    protected function actionOf(Model $entity): string
    {
        return $this->entityOf($entity).'.price_changed';
    }

    protected function entityOf(Model $entity): string
    {
        return $entity instanceof Operation ? PriceChange::ENTITY_OPERATION : PriceChange::ENTITY_MATERIAL;
    }
}
