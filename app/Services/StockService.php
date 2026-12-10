<?php

namespace App\Services;

use App\Models\Material;
use App\Models\PriceChange;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Services\Costing\CostingStrategyFactory;
use App\Support\NotificationEvents;
use App\Support\TenantSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock movements (spec §4.2, §5 rules 3 and 9): a movement is written
 * together with the resulting material stock, in one transaction. Every
 * movement keeps its unit price (`unit_cost`), the write-off price comes from
 * the costing strategy (addendum №1 §2.6).
 */
class StockService
{
    public function __construct(
        protected CostingStrategyFactory $strategies,
        protected PriceChangeService $priceChanges,
        protected NotificationService $notifications,
        protected TenantSettings $settings,
    ) {}

    /**
     * Incoming delivery of a material (reason `purchase`, spec §5 rule 9).
     * The price of the movement is the price of the delivery; without it (the
     * old form) — the current reference price (an accepted assumption). With
     * the toggle on (the default) the reference price becomes the price of
     * the delivery — the last purchase price — with a `price_changes` entry.
     */
    public function receive(Material $material, float $qty, ?int $userId = null, ?int $unitPrice = null, bool $updatePrice = true): StockMovement
    {
        if ($qty <= 0) {
            throw ValidationException::withMessages([
                'qty' => __('Количество прихода должно быть больше нуля.'),
            ]);
        }

        $unitCost = $unitPrice ?? (int) $material->price;

        $movement = $this->move($material, $qty, StockMovement::REASON_PURCHASE, $userId, unitCost: $unitCost);

        if ($updatePrice) {
            $this->priceChanges->apply($material, $unitCost, PriceChange::SOURCE_RECEIPT, $userId);
        }

        $this->notifyIfLow($material);

        return $movement;
    }

    /**
     * Manual movement (reason `manual`), qty may be negative.
     *
     * @throws ValidationException when the stock would become negative
     */
    public function manual(Material $material, float $qty, ?int $userId = null, ?string $comment = null): StockMovement
    {
        // Checked before the movement so the stock never goes below zero.
        if ((float) $material->stock_qty + $qty < 0) {
            throw ValidationException::withMessages([
                'qty' => __('Остаток не может стать отрицательным.'),
            ]);
        }

        $movement = $this->move($material, $qty, StockMovement::REASON_MANUAL, $userId, $comment);

        $this->notifyIfLow($material);

        return $movement;
    }

    /**
     * True when the stock is below the minimum (spec §5 rule 3: strictly below).
     */
    public function isLow(Material $material): bool
    {
        return (float) $material->stock_qty < (float) $material->min_stock_qty;
    }

    /**
     * Order write-off (reason `order_writeoff`, spec §5 rule 2): the stock is
     * allowed to go down to zero only — a shortage is not written off, the
     * caller reports it as a warning and does not block the order. The price
     * of the write-off comes from the costing strategy (addendum №1 §2.6) and
     * is copied into the movement.
     *
     * @return float the quantity actually written off
     */
    public function writeoff(Material $material, float $qty, ?int $userId = null, ?int $orderId = null): float
    {
        $writtenOff = min(max($qty, 0.0), (float) $material->stock_qty);

        if ($writtenOff === 0.0) {
            return 0.0;
        }

        $unitCost = $this->strategies->for($material->tenant)->unitPrice($material);

        $this->move($material, -$writtenOff, StockMovement::REASON_ORDER_WRITEOFF, $userId, orderId: $orderId, unitCost: $unitCost);

        $this->notifyIfLow($material);

        return $writtenOff;
    }

    /**
     * Materials to highlight in the «Заканчивается» block.
     *
     * @return Collection<int, Material>
     */
    public function lowMaterials(Tenant $tenant): Collection
    {
        return $tenant->materials()
            ->whereColumn('stock_qty', '<', 'min_stock_qty')
            ->orderBy('name')
            ->get();
    }

    /**
     * The stock became lower than the minimum (spec §5 rule 3, §15.2): the
     * message goes into the digest of the morning (the default mode of the
     * event), once a day by the dedup key.
     */
    protected function notifyIfLow(Material $material): void
    {
        if (! $this->isLow($material->refresh())) {
            return;
        }

        $this->notifications->notify(
            $material->tenant,
            NotificationEvents::STOCK_LOW,
            [
                'name' => $material->name,
                'qty' => rtrim(rtrim(number_format((float) $material->stock_qty, 3, '.', ''), '0'), '.'),
                'min' => rtrim(rtrim(number_format((float) $material->min_stock_qty, 3, '.', ''), '0'), '.'),
                'unit' => $material->unit,
            ],
            dedupKey: 'stock.low:'.$material->id.':'.$this->settings->now($material->tenant)->toDateString(),
            url: route('stock.index'),
        );
    }

    protected function move(Material $material, float $qty, string $reason, ?int $userId, ?string $comment = null, ?int $orderId = null, ?int $unitCost = null): StockMovement
    {
        return DB::transaction(function () use ($material, $qty, $reason, $userId, $comment, $orderId, $unitCost): StockMovement {
            $material->increment('stock_qty', $qty);

            return $material->movements()->create([
                'qty' => $qty,
                'reason' => $reason,
                'order_id' => $orderId,
                'unit_cost' => $unitCost,
                'created_by' => $userId,
                'comment' => $comment,
            ]);
        });
    }
}
