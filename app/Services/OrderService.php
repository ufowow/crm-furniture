<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentTemplate;
use App\Models\Material;
use App\Models\Order;
use App\Models\OrderCostFact;
use App\Models\OrderItem;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductLine;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\NotificationEvents;
use App\Support\TenantSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Orders of the workspace (spec §4.3, addendum №1 §2.3): creation with a
 * frozen plan, the status changes with the write-off trigger that records the
 * fact, the plan/fact indicators of the order.
 */
class OrderService
{
    public const BASIS_PLAN = 'plan';

    public const BASIS_FACT = 'fact';

    public function __construct(
        protected CostCalculator $calculator,
        protected StockService $stock,
        protected OrderStatusService $statuses,
        protected TenantSettings $settings,
        protected AuditLogger $audit,
        protected DocumentTemplateService $documentTemplates,
        protected NotificationService $notifications,
        protected LimitService $limits,
    ) {}

    /**
     * Create an order with positions priced by the tech card (spec §8.1).
     *
     * @param  array{client_id?: int|null, asset_id?: int|null, items: list<array{product_id: int, qty: float|int|string}>, prepayment?: int|null, due_date?: string|null, note?: string|null, assignee_id?: int|null, custom_fields?: array<string, mixed>|null}  $data
     */
    public function create(Tenant $tenant, User $user, array $data): Order
    {
        // The limit of the tariff (spec §10): 422 with the message when the
        // workspace has used up the orders of the month.
        $this->limits->assertAllowed($tenant, LimitService::ORDERS_PER_MONTH);

        $order = DB::transaction(function () use ($tenant, $user, $data): Order {
            $status = $this->statuses->initial($tenant);

            if ($status === null) {
                throw ValidationException::withMessages([
                    'status_id' => __('В мастерской нет статусов заказов.'),
                ]);
            }

            $order = $tenant->orders()->create([
                'number' => $this->nextNumber($tenant),
                'client_id' => $data['client_id'] ?? null,
                // The asset of service (spec §4.3): the car of an auto repair shop.
                'asset_id' => $data['asset_id'] ?? null,
                'created_by' => $user->id,
                'status_id' => $status->id,
                'due_date' => $data['due_date'] ?? null,
                'prepayment' => (int) ($data['prepayment'] ?? 0),
                'assignee_id' => $data['assignee_id'] ?? null,
                'note' => $data['note'] ?? null,
                'custom_fields' => $data['custom_fields'] ?? [],
            ]);

            foreach ($data['items'] as $item) {
                $product = Product::query()->findOrFail((int) $item['product_id']);
                $calculation = $this->calculator->calculate($product);

                // Rule 1: the plan is frozen at the moment of creation, so later
                // price changes of materials never rewrite old reports (the sale
                // price is frozen with it).
                $order->items()->create([
                    'product_id' => $product->id,
                    'qty' => (float) $item['qty'],
                    'unit_price' => $calculation['price'],
                    'plan_lines' => $this->planLines($product),
                    'plan_cost' => $calculation['cost'],
                    'plan_materials_cost' => $calculation['materials'],
                    'plan_operations_cost' => $calculation['operations'],
                ]);
            }

            $this->audit->log('order.created', 'order', $order->id, [
                'number' => $order->number,
                'items' => $order->items()->count(),
                'total' => $this->total($order),
            ]);

            return $order;
        });

        // The notifications go after the transaction of the creation
        // (spec §15.7.1): the shortage is computed on the saved order.
        $this->notifyCreated($tenant, $order);

        return $order;
    }

    /**
     * The notifications of the creation (spec §15.2): `order.created` to the
     * managers, `stock.shortage_for_order` by the algorithm §15.3 (the soft
     * reserve of the other open orders) and `order.margin_low` to the
     * financial ones.
     */
    protected function notifyCreated(Tenant $tenant, Order $order): void
    {
        $this->notifications->notify(
            $tenant,
            NotificationEvents::ORDER_CREATED,
            [
                'number' => $order->number,
                'client' => (string) ($order->client?->name ?? '—'),
            ],
            url: $this->orderUrl($order),
        );

        foreach ($this->shortagesFor($order) as [$material, $missing]) {
            $this->notifications->notify(
                $tenant,
                NotificationEvents::STOCK_SHORTAGE_FOR_ORDER,
                $this->shortagePayload($order->number, $material->name, $missing, $material->unit),
                dedupKey: 'stock.shortage:'.$order->id.':'.$material->id.':'.$this->today($tenant),
                url: $this->orderUrl($order),
            );
        }

        $this->notifyLowMargin($tenant, $order);
    }

    /**
     * The planned margin below the threshold of the workspace (spec §15.2):
     * the event goes only to the users with a financial right (§15.1.4).
     */
    protected function notifyLowMargin(Tenant $tenant, Order $order): void
    {
        $revenue = $this->total($order);

        if ($revenue <= 0) {
            return;
        }

        $marginPercent = (($revenue - $this->planCost($order)) / $revenue) * 100;

        if ($marginPercent >= $this->settings->lowMarginThresholdPercent($tenant)) {
            return;
        }

        $this->notifications->notify(
            $tenant,
            NotificationEvents::ORDER_MARGIN_LOW,
            [
                'number' => $order->number,
                'margin_percent' => $this->formatQty(round($marginPercent, 1)),
            ],
            dedupKey: 'order.margin_low:'.$order->id.':'.$this->today($tenant),
            url: $this->orderUrl($order),
        );
    }

    /**
     * The shortage of the materials under the order (spec §15.3): the need
     * is the composition × the qty of the positions, the available stock is
     * minus the need of the other open orders with an earlier term (the soft
     * reserve — nothing is blocked physically). The orders without a term do
     * not reserve anything.
     *
     * @return Collection<int, array{0: Material, 1: float}> the material and the missing quantity
     */
    public function shortagesFor(Order $order): Collection
    {
        $reserved = $this->reservedByOthers($order);

        return $this->requiredMaterials($order)
            ->map(function (array $entry) use ($reserved): array {
                /** @var Material $material */
                [$material, $need] = $entry;

                $available = max((float) $material->stock_qty - ($reserved[$material->id] ?? 0.0), 0.0);
                $missing = $need - $available;

                return [$material, max($missing, 0.0)];
            })
            ->filter(fn (array $entry) => $entry[1] > 0)
            ->values();
    }

    /**
     * The need by material of the other open orders (the materials are not
     * written off, the status is not final) with an earlier term.
     *
     * @return array<int, float>
     */
    protected function reservedByOthers(Order $order): array
    {
        if ($order->due_date === null) {
            return [];
        }

        $reserved = [];

        $others = Order::query()
            ->where('tenant_id', $order->tenant_id)
            ->whereKeyNot($order->getKey())
            ->whereDate('due_date', '<', $order->due_date)
            ->whereHas('status', fn ($query) => $query->where('is_final', false))
            ->whereDoesntHave('costFacts')
            ->whereDoesntHave('writeoffMovements')
            ->with('items.product.lines')
            ->get();

        foreach ($others as $other) {
            foreach ($other->items as $item) {
                foreach ($item->product?->lines ?? [] as $line) {
                    if ($line->line_type === ProductLine::TYPE_MATERIAL && $line->material_id !== null) {
                        $reserved[$line->material_id] = ($reserved[$line->material_id] ?? 0.0)
                            + (float) $item->qty * (float) $line->qty;
                    }
                }
            }
        }

        return $reserved;
    }

    /**
     * Rebuild the plan of the positions by the current prices (spec §5 rule 1,
     * addendum №1 §2.3). Allowed only until the materials are written off —
     * after that the plan is locked.
     */
    public function recalcPlan(Order $order, User $user): Order
    {
        if ($this->hasFact($order)) {
            throw ValidationException::withMessages([
                'plan' => __('План заблокирован: материалы заказа списаны.'),
            ]);
        }

        $items = $order->items()->with('product.lines.material', 'product.lines.operation')->get();
        $count = 0;

        foreach ($items as $item) {
            if ($item->product === null) {
                continue;
            }

            $this->applyPlan($item, $item->product);
            $count++;
        }

        $this->audit->log('order.plan_recalculated', 'order', $order->id, [
            'number' => $order->number,
            'items' => $count,
        ]);

        // The plan is edited — the margin is checked once more (spec §15.2).
        $this->notifyLowMargin($order->tenant, $order);

        return $order->refresh();
    }

    /**
     * Change the status (spec §5 rule 7). Any transition is allowed (see
     * DECISIONS): statuses are configurable, the workflow is not fixed.
     * Materials of the `writeoff_materials` trigger are written off once per
     * order, the `issue_receipt` one generates the act once per order
     * (spec §5 rule 5); the shortages and the missing template come back as
     * warnings without blocking the transition.
     *
     * @return array{order: Order, warnings: list<string>}
     */
    public function changeStatus(Order $order, OrderStatus $status, User $user): array
    {
        $old = $order->status;

        $warnings = DB::transaction(function () use ($order, $status, $user): array {
            $order->update(['status_id' => $status->id]);

            return [
                ...$this->writeoffMaterials($order, $status, $user),
                ...$this->issueDocuments($order, $status, $user),
            ];
        });

        $this->audit->log('order.status_changed', 'order', $order->id, [
            'number' => $order->number,
            'status' => ['old' => $old?->name, 'new' => $status->name],
            'warnings' => $warnings,
        ]);

        // The notification of the transition (spec §15.2): only when the
        // status has the flag on; the assignee gets it about HIS order.
        if ($status->notify) {
            $this->notifications->notify(
                $order->tenant,
                NotificationEvents::ORDER_STATUS_CHANGED,
                [
                    'number' => $order->number,
                    'old_status' => (string) ($old?->name ?? '—'),
                    'new_status' => (string) $status->name,
                ],
                url: $this->orderUrl($order),
                recipient: $order->assignee_id === null ? null : User::find($order->assignee_id),
            );
        }

        // The message to the client at the issue (spec §5 rule 5): a stub in
        // the MVP — the clients are out of scope (§15.8, DECISIONS).
        if ($status->is_final) {
            Log::info('client-notify-stub', [
                'order' => $order->number,
                'status' => $status->name,
            ]);
        }

        return ['order' => $order, 'warnings' => $warnings];
    }

    /**
     * Editable fields of the order: prepayment, due date, note, assignee.
     * The positions are create-only for now (see DECISIONS).
     *
     * @param  array{prepayment?: int|null, due_date?: string|null, note?: string|null, assignee_id?: int|null}  $attributes
     */
    public function update(Order $order, array $attributes, User $user): Order
    {
        $old = $order->only(array_keys($attributes));

        $order->update($attributes);

        $changes = collect($attributes)
            ->filter(fn (mixed $new, string $key) => $old[$key] !== $new)
            ->map(fn (mixed $new, string $key) => ['old' => $old[$key], 'new' => $new])
            ->all();

        if ($changes !== []) {
            $this->audit->log('order.updated', 'order', $order->id, [
                'number' => $order->number,
                'changes' => $changes,
            ]);
        }

        return $order;
    }

    /**
     * A manual correction of a fact row (spec §4.3, addendum №1 §2.3, right
     * `orders.edit_fact`): the quantity or the unit price of any row, the
     * amount follows as qty × unit_price. The source of the row stays as it
     * was, every correction is audited (spec §5 rule 7).
     *
     * @param  array{qty?: float|int|string, unit_price?: int}  $attributes
     */
    public function updateFact(Order $order, OrderCostFact $fact, array $attributes, User $user): OrderCostFact
    {
        $qty = isset($attributes['qty']) ? (float) $attributes['qty'] : (float) $fact->qty;
        $unitPrice = isset($attributes['unit_price']) ? (int) $attributes['unit_price'] : (int) $fact->unit_price;

        $old = ['qty' => (float) $fact->qty, 'unit_price' => (int) $fact->unit_price, 'amount' => (int) $fact->amount];

        $fact->update([
            'qty' => $qty,
            'unit_price' => $unitPrice,
            'amount' => $this->calculator->lineCost($qty, $unitPrice),
        ]);

        $this->audit->log('order.fact_updated', 'order', $order->id, [
            'number' => $order->number,
            'fact' => [
                'id' => $fact->id,
                'name' => $fact->name,
                'qty' => ['old' => $old['qty'], 'new' => $qty],
                'unit_price' => ['old' => $old['unit_price'], 'new' => $unitPrice],
                'amount' => ['old' => $old['amount'], 'new' => (int) $fact->amount],
            ],
        ]);

        return $fact;
    }

    /**
     * Soft delete of the order is logged (spec §5 rule 7).
     */
    public function delete(Order $order, User $user): void
    {
        $order->delete();

        $this->audit->log('order.deleted', 'order', $order->id, ['number' => $order->number]);
    }

    /**
     * Total of the order: Σ unit_price × qty (spec §5 rule 6).
     */
    public function total(Order $order): int
    {
        return $this->lineSum($order, fn (OrderItem $item) => $item->unit_price);
    }

    /**
     * Amount to pay: total minus the prepayment (spec §5 rule 6).
     */
    public function balanceDue(Order $order): int
    {
        return $this->total($order) - $order->prepayment;
    }

    /**
     * The plan of the cost: Σ plan_cost × qty of the positions — the frozen
     * calculation of the creation moment (spec §5 rule 1).
     */
    public function planCost(Order $order): int
    {
        return $this->lineSum($order, fn (OrderItem $item) => (int) $item->plan_cost);
    }

    /**
     * The fact of the cost (addendum №1 §2.3): the fact rows of the operations
     * plus the material write-offs by their `unit_cost`.
     */
    public function factCost(Order $order): int
    {
        $materials = $order->writeoffMovements->sum(
            fn (StockMovement $movement) => abs((float) $movement->qty) * (int) ($movement->unit_cost ?? 0),
        );

        return (int) $order->costFacts->sum('amount') + (int) round($materials);
    }

    /**
     * True when the fact is already recorded: the write-off trigger of the
     * order has fired (the movements of the materials or the fact rows of the
     * operations exist).
     */
    public function hasFact(Order $order): bool
    {
        return $order->writeoffMovements->isNotEmpty() || $order->costFacts->isNotEmpty();
    }

    /**
     * The basis of the cost: «fact» when the fact is recorded, «plan» before
     * it (addendum №1 §2.3).
     */
    public function costBasis(Order $order): string
    {
        return $this->hasFact($order) ? self::BASIS_FACT : self::BASIS_PLAN;
    }

    /**
     * The cost of the order: the fact when it exists, otherwise the plan —
     * every report and document gets «fact if any, plan otherwise»
     * (addendum №1 §2.3, criterion 11.9).
     */
    public function cost(Order $order): int
    {
        return $this->hasFact($order) ? $this->factCost($order) : $this->planCost($order);
    }

    /**
     * The deviation of the fact from the plan, null while there is no fact.
     */
    public function deviation(Order $order): ?int
    {
        return $this->hasFact($order) ? $this->factCost($order) - $this->planCost($order) : null;
    }

    public function profit(Order $order): int
    {
        return $this->total($order) - $this->cost($order);
    }

    /**
     * @return float|null margin as a fraction (0.25 = 25 %), null when the total is zero
     */
    public function margin(Order $order): ?float
    {
        $total = $this->total($order);

        return $total > 0 ? $this->profit($order) / $total : null;
    }

    /**
     * Margin below the workspace threshold is highlighted (spec §5 rule 4).
     */
    public function isLowMargin(Order $order): bool
    {
        $margin = $this->margin($order);

        return $margin !== null && $margin * 100 < $this->settings->lowMarginThresholdPercent($order->tenant);
    }

    /**
     * Margin by the CURRENT prices of the compositions (addendum №1 §2.5, rule
     * 3): the warning of the order card before the write-off — the plan is
     * frozen, but the materials have got more expensive. Nothing is saved.
     */
    public function currentMargin(Order $order): ?float
    {
        $total = $this->total($order);

        if ($total <= 0) {
            return null;
        }

        $cost = 0;

        foreach ($order->items()->with('product.lines.material', 'product.lines.operation')->get() as $item) {
            if ($item->product !== null) {
                $cost += $this->calculator->lineCost((float) $item->qty, $this->calculator->calculate($item->product)['cost']);
            }
        }

        return ($total - $cost) / $total;
    }

    /**
     * The current margin below the workspace threshold (spec §5 rule 4).
     */
    public function isCurrentMarginLow(Order $order): bool
    {
        $margin = $this->currentMargin($order);

        return $margin !== null && $margin * 100 < $this->settings->lowMarginThresholdPercent($order->tenant);
    }

    /**
     * Sequential human-readable number within the workspace: 000001, 000002…
     * A simple max(number) + 1 counter inside the creating transaction;
     * deleted orders keep their numbers (see DECISIONS).
     */
    protected function nextNumber(Tenant $tenant): string
    {
        $max = (int) Order::withTrashed()
            ->where('tenant_id', $tenant->id)
            ->max('number');

        return str_pad((string) ($max + 1), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Materials write-off for the `writeoff_materials` trigger (spec §5
     * rule 2, addendum №1 §2.3): item qty × composition qty, summed by
     * material, each movement keeps the write-off price. The fact of the
     * operations is recorded into `order_cost_facts`. A shortage is written
     * off down to zero and reported as a warning without blocking the order.
     * The write-off happens once per order: a repeated transition into a
     * status with the trigger does not record the fact twice (see DECISIONS).
     *
     * @return list<string>
     */
    protected function writeoffMaterials(Order $order, OrderStatus $status, User $user): array
    {
        if (! $status->hasTrigger(OrderStatus::TRIGGER_WRITEOFF_MATERIALS)) {
            return [];
        }

        if ($this->hasFact($order)) {
            return [];
        }

        $warnings = [];
        $shortages = [];

        foreach ($this->requiredMaterials($order) as [$material, $qty]) {
            $writtenOff = $this->stock->writeoff($material, $qty, $user->id, $order->id);

            if ($writtenOff < $qty) {
                $missing = $qty - $writtenOff;

                $warnings[] = __('Материал «:name»: не хватило :qty :unit', [
                    'name' => $material->name,
                    'qty' => $this->formatQty($missing),
                    'unit' => $material->unit,
                ]);

                $shortages[] = [$material, $missing];
            }
        }

        $this->recordOperationFacts($order, $user);

        // The shortage at the write-off is a message too (spec §15.2): the
        // gathered shortages become the notifications, without a second pass.
        foreach ($shortages as [$material, $missing]) {
            $this->notifications->notify(
                $order->tenant,
                NotificationEvents::STOCK_WRITEOFF_SHORTAGE,
                [
                    'number' => $order->number,
                    'name' => $material->name,
                    'qty' => $this->formatQty($missing),
                    'unit' => $material->unit,
                ],
                dedupKey: 'stock.writeoff_shortage:'.$order->id.':'.$material->id,
                url: $this->orderUrl($order),
            );
        }

        return $warnings;
    }

    /**
     * The fact rows of the operation lines (addendum №1 §2.3): the copies of
     * the name, the unit and the price of the moment, `amount` = qty × price.
     */
    protected function recordOperationFacts(Order $order, User $user): void
    {
        foreach ($order->items()->with('product.lines.operation')->get() as $item) {
            $product = $item->product;

            if ($product === null) {
                continue;
            }

            foreach ($product->lines as $line) {
                if ($line->line_type !== ProductLine::TYPE_OPERATION || $line->operation === null) {
                    continue;
                }

                $qty = (float) $item->qty * (float) $line->qty;
                $unitPrice = (int) $line->operation->price;

                $order->costFacts()->create([
                    'order_item_id' => $item->id,
                    'line_type' => ProductLine::TYPE_OPERATION,
                    'ref_id' => $line->operation_id,
                    'name' => $line->operation->name,
                    'unit' => $line->operation->unit,
                    'qty' => $qty,
                    'unit_price' => $unitPrice,
                    'amount' => $this->calculator->lineCost($qty, $unitPrice),
                    'source' => OrderCostFact::SOURCE_WRITEOFF,
                    'recorded_at' => now(),
                    'recorded_by' => $user->id,
                ]);
            }
        }
    }

    /**
     * Documents of the `issue_receipt` trigger (spec §5 rule 5, see
     * DECISIONS): the act by the default template of the workspace. Like the
     * write-off, it happens once per order — a document of the type already
     * generated is not duplicated. A missing template is a warning, not an
     * error: the transition still succeeds.
     *
     * @return list<string>
     */
    protected function issueDocuments(Order $order, OrderStatus $status, User $user): array
    {
        if (! $status->hasTrigger(OrderStatus::TRIGGER_ISSUE_RECEIPT)) {
            return [];
        }

        $issued = Document::query()
            ->where('order_id', $order->id)
            ->where('type', DocumentTemplate::TYPE_ACT)
            ->exists();

        if ($issued) {
            return [];
        }

        $template = $this->documentTemplates->defaultFor($order->tenant, DocumentTemplate::TYPE_ACT);

        if ($template === null) {
            return [__('В мастерской нет шаблона акта — документ не сформирован.')];
        }

        // Resolved lazily: DocumentService depends on this service for the
        // totals, so a constructor injection would be circular.
        app(DocumentService::class)->generate($order, $template, $user);

        return [];
    }

    /**
     * Total requirement of the order, sorted by material name so the warnings
     * stay stable.
     *
     * @return Collection<int, array{0: Material, 1: float}>
     */
    protected function requiredMaterials(Order $order): Collection
    {
        $qtyByMaterial = [];

        foreach ($order->items()->with('product.lines.material')->get() as $item) {
            foreach ($item->product->lines as $line) {
                if ($line->line_type === ProductLine::TYPE_MATERIAL && $line->material !== null) {
                    $qtyByMaterial[$line->material_id] = ($qtyByMaterial[$line->material_id] ?? 0)
                        + (float) $item->qty * (float) $line->qty;
                }
            }
        }

        return Material::query()
            ->whereIn('id', array_keys($qtyByMaterial))
            ->get()
            ->sortBy('name')
            ->values()
            ->map(fn (Material $material) => [$material, $qtyByMaterial[$material->id]]);
    }

    /**
     * The composition snapshot of the creation moment (addendum №1 §2.3):
     * the copies of the names, the units and the current prices of the lines.
     *
     * @return list<array{line_type: string, ref_id: int|null, name: string, unit: string, qty: float, unit_price: int}>
     */
    protected function planLines(Product $product): array
    {
        return $product->lines
            ->map(function (ProductLine $line): array {
                $reference = $line->line_type === ProductLine::TYPE_MATERIAL ? $line->material : $line->operation;

                return [
                    'line_type' => $line->line_type,
                    'ref_id' => $line->line_type === ProductLine::TYPE_MATERIAL ? $line->material_id : $line->operation_id,
                    'name' => $reference?->name ?? '',
                    'unit' => $reference?->unit ?? '',
                    'qty' => (float) $line->qty,
                    'unit_price' => (int) ($reference?->price ?? 0),
                ];
            })
            ->all();
    }

    /**
     * Rebuilds and saves the plan of one position by the current prices.
     */
    protected function applyPlan(OrderItem $item, Product $product): void
    {
        $calculation = $this->calculator->calculate($product);

        $item->forceFill([
            'plan_lines' => $this->planLines($product),
            'plan_cost' => $calculation['cost'],
            'plan_materials_cost' => $calculation['materials'],
            'plan_operations_cost' => $calculation['operations'],
        ])->save();
    }

    /**
     * @param  callable(OrderItem): int  $priceOf
     */
    protected function lineSum(Order $order, callable $priceOf): int
    {
        return (int) $order->items->sum(
            fn (OrderItem $item) => $this->calculator->lineCost((float) $item->qty, $priceOf($item)),
        );
    }

    /**
     * 2.500 → «2.5», 4.000 → «4».
     */
    protected function formatQty(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 3, '.', ''), '0'), '.');
    }

    /**
     * The payload of the shortage of one material (spec §15.3): «Под заказ
     * №N не хватает X ед {материал}».
     *
     * @return array{number: string, name: string, qty: string, unit: string}
     */
    protected function shortagePayload(string $orderNumber, string $name, float $qty, string $unit): array
    {
        return [
            'number' => $orderNumber,
            'name' => $name,
            'qty' => $this->formatQty($qty),
            'unit' => $unit,
        ];
    }

    protected function orderUrl(Order $order): string
    {
        return route('orders.show', $order);
    }

    /** The local date of the workspace — the part of the dedup keys. */
    protected function today(Tenant $tenant): string
    {
        return $this->settings->now($tenant)->toDateString();
    }
}
