<?php

namespace App\Services;

use App\Models\Material;
use App\Models\StockMovement;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock movements (spec §4.2, §5 rule 3): a movement is written together
 * with the resulting material stock, in one transaction.
 */
class StockService
{
    /**
     * Incoming delivery of a material (reason `purchase`).
     */
    public function receive(Material $material, float $qty, ?int $userId = null): StockMovement
    {
        if ($qty <= 0) {
            throw ValidationException::withMessages([
                'qty' => __('Количество прихода должно быть больше нуля.'),
            ]);
        }

        return $this->move($material, $qty, StockMovement::REASON_PURCHASE, $userId);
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

        return $this->move($material, $qty, StockMovement::REASON_MANUAL, $userId, $comment);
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
     * caller reports it as a warning and does not block the order.
     *
     * @return float the quantity actually written off
     */
    public function writeoff(Material $material, float $qty, ?int $userId = null, ?int $orderId = null): float
    {
        $writtenOff = min(max($qty, 0.0), (float) $material->stock_qty);

        if ($writtenOff === 0.0) {
            return 0.0;
        }

        $this->move($material, -$writtenOff, StockMovement::REASON_ORDER_WRITEOFF, $userId, orderId: $orderId);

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

    protected function move(Material $material, float $qty, string $reason, ?int $userId, ?string $comment = null, ?int $orderId = null): StockMovement
    {
        return DB::transaction(function () use ($material, $qty, $reason, $userId, $comment, $orderId): StockMovement {
            $material->increment('stock_qty', $qty);

            return $material->movements()->create([
                'qty' => $qty,
                'reason' => $reason,
                'order_id' => $orderId,
                'created_by' => $userId,
                'comment' => $comment,
            ]);
        });
    }
}
