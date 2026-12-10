<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Permission;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Presentation of an order for the orders and reports screens. Prices of the
 * order (total, prepayment, balance, unit prices) are visible to users with
 * the 'all' scope of orders.view — executors with the 'own' scope do not get
 * them, the keys are omitted from the payload, not set to null (spec §6.3,
 * criterion 11.5). The plan and the fact of the cost follow
 * finance.view_cost or products.view_cost, the profit fields —
 * finance.view_profit (addendum №1 §2.3).
 *
 * Requires the OrderService in $this->orders.
 */
trait PresentsOrders
{
    /**
     * @return array<string, mixed>
     */
    protected function presentOrder(Order $order, ?Authenticatable $user): array
    {
        $data = [
            'id' => $order->id,
            'number' => $order->number,
            'status' => $order->status === null ? null : [
                'id' => $order->status->id,
                'key' => $order->status->key,
                'name' => $order->status->name,
                'color' => $order->status->color,
            ],
            'client_id' => $order->client_id,
            'assignee_id' => $order->assignee_id,
            'due_date' => $order->due_date?->toDateString(),
            'note' => $order->note,
            'items' => $order->items->map(fn (OrderItem $item) => $this->presentItem($item, $user))->all(),
        ];

        if ($this->seesOrderPrices($user)) {
            $data += [
                'prepayment' => $order->prepayment,
                'total' => $this->orders->total($order),
                'balance_due' => $this->orders->balanceDue($order),
            ];
        }

        $hasFact = $this->orders->hasFact($order);

        if ($user?->fieldsCostVisible()) {
            $data['cost_basis'] = $hasFact ? 'fact' : 'plan';
            $data['plan_cost'] = $this->orders->planCost($order);

            // The fact is not there yet — the keys are omitted, not null
            // (the pattern of the payload, see DECISIONS).
            if ($hasFact) {
                $data += [
                    'fact_cost' => $this->orders->factCost($order),
                    'deviation' => $this->orders->deviation($order),
                ];
            }
        }

        if ($user?->profitVisible()) {
            $data += [
                'profit' => $this->orders->profit($order),
                'margin' => $this->orders->margin($order),
                'is_low_margin' => $this->orders->isLowMargin($order),
            ];

            // The warning of the card (addendum №1 §2.5): the margin by the
            // current prices is shown only until the write-off — after it the
            // fact is the truth.
            if (! $hasFact) {
                $data['current_margin'] = $this->orders->currentMargin($order);
            }
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    protected function presentItem(OrderItem $item, ?Authenticatable $user): array
    {
        $row = [
            'id' => $item->id,
            'product_id' => $item->product_id,
            'product_name' => $item->product?->name,
            'qty' => (float) $item->qty,
        ];

        if ($this->seesOrderPrices($user)) {
            $row['unit_price'] = $item->unit_price;
        }

        if ($user?->fieldsCostVisible()) {
            $row['plan_cost'] = (int) $item->plan_cost;
        }

        return $row;
    }

    /**
     * True when the user sees the money of an order: the 'all' scope of
     * orders.view (managers, storekeepers, accountants, owner).
     */
    protected function seesOrderPrices(?Authenticatable $user): bool
    {
        return $user?->scopeFor('orders.view') === Permission::SCOPE_ALL;
    }
}
