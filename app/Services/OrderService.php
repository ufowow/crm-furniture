<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentTemplate;
use App\Models\Material;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\TenantSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Orders of the workspace (spec §4.3): creation with frozen costs,
 * status changes with the write-off trigger, totals and margin.
 */
class OrderService
{
    public function __construct(
        protected CostCalculator $calculator,
        protected StockService $stock,
        protected OrderStatusService $statuses,
        protected TenantSettings $settings,
        protected AuditLogger $audit,
        protected DocumentTemplateService $documentTemplates,
    ) {}

    /**
     * Create an order with positions priced by the tech card (spec §8.1).
     *
     * @param  array{client_id?: int|null, items: list<array{product_id: int, qty: float|int|string}>, prepayment?: int|null, due_date?: string|null, note?: string|null, assignee_id?: int|null}  $data
     */
    public function create(Tenant $tenant, User $user, array $data): Order
    {
        return DB::transaction(function () use ($tenant, $user, $data): Order {
            $status = $this->statuses->initial($tenant);

            if ($status === null) {
                throw ValidationException::withMessages([
                    'status_id' => __('В мастерской нет статусов заказов.'),
                ]);
            }

            $order = $tenant->orders()->create([
                'number' => $this->nextNumber($tenant),
                'client_id' => $data['client_id'] ?? null,
                'created_by' => $user->id,
                'status_id' => $status->id,
                'due_date' => $data['due_date'] ?? null,
                'prepayment' => (int) ($data['prepayment'] ?? 0),
                'assignee_id' => $data['assignee_id'] ?? null,
                'note' => $data['note'] ?? null,
            ]);

            foreach ($data['items'] as $item) {
                $product = Product::query()->findOrFail((int) $item['product_id']);
                $calculation = $this->calculator->calculate($product);

                // Rule 1: the cost is frozen at the moment of creation, so later
                // price changes of materials never rewrite old reports.
                $order->items()->create([
                    'product_id' => $product->id,
                    'qty' => (float) $item['qty'],
                    'unit_price' => $calculation['price'],
                    'cost_snapshot' => $calculation['cost'],
                ]);
            }

            $this->audit->log('order.created', 'order', $order->id, [
                'number' => $order->number,
                'items' => $order->items()->count(),
                'total' => $this->total($order),
            ]);

            return $order;
        });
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
     * Cost of the order by the frozen cost of its positions.
     */
    public function cost(Order $order): int
    {
        return $this->lineSum($order, fn (OrderItem $item) => $item->cost_snapshot);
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
     * rule 2): item qty × composition qty, summed by material. A shortage is
     * written off down to zero and reported as a warning without blocking the
     * order. The write-off happens once per order: a repeated transition into
     * a status with the trigger does not write off again (see DECISIONS).
     *
     * @return list<string>
     */
    protected function writeoffMaterials(Order $order, OrderStatus $status, User $user): array
    {
        if (! $status->hasTrigger(OrderStatus::TRIGGER_WRITEOFF_MATERIALS)) {
            return [];
        }

        $alreadyWrittenOff = StockMovement::query()
            ->where('reason', StockMovement::REASON_ORDER_WRITEOFF)
            ->where('order_id', $order->id)
            ->exists();

        if ($alreadyWrittenOff) {
            return [];
        }

        $warnings = [];

        foreach ($this->requiredMaterials($order) as [$material, $qty]) {
            $writtenOff = $this->stock->writeoff($material, $qty, $user->id, $order->id);

            if ($writtenOff < $qty) {
                $warnings[] = __('Материал «:name»: не хватило :qty :unit', [
                    'name' => $material->name,
                    'qty' => $this->formatQty($qty - $writtenOff),
                    'unit' => $material->unit,
                ]);
            }
        }

        return $warnings;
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

        foreach ($order->items()->with('product.materials')->get() as $item) {
            foreach ($item->product->materials as $material) {
                $qtyByMaterial[$material->id] = ($qtyByMaterial[$material->id] ?? 0)
                    + (float) $item->qty * (float) $material->pivot->qty;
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
}
