<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderCostFact;
use App\Models\OrderItem;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Support\TenantSettings;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The profit report of the workspace (spec §8.5, criterion 11.9): the summary
 * of the period, the orders of the period with their margins and the breakdown
 * of one order. Only the orders created within the period are counted and the
 * costs come from the frozen snapshots of the positions (spec §5 rule 1) —
 * later price changes never rewrite the report.
 */
class ReportService
{
    public const PRESET_LAST_WEEK = 'last_week';

    public const PRESET_THIS_MONTH = 'this_month';

    public const PRESET_LAST_MONTH = 'last_month';

    public const PRESET_CUSTOM = 'custom';

    /** Presets of the period selector, the default one first (spec §8.5). */
    public const PRESETS = [
        self::PRESET_LAST_WEEK,
        self::PRESET_THIS_MONTH,
        self::PRESET_LAST_MONTH,
        self::PRESET_CUSTOM,
    ];

    public function __construct(
        protected OrderService $orders,
        protected CostCalculator $calculator,
        protected TenantSettings $settings,
    ) {}

    /**
     * Presets of the «Отчёт за период» block with the labels for the screen
     * (spec §8.5): the last week is the default, then this month, the last
     * month and the custom period.
     *
     * @return array<string, string>
     */
    public function periods(): array
    {
        return [
            self::PRESET_LAST_WEEK => 'Прошлая неделя',
            self::PRESET_THIS_MONTH => 'Этот месяц',
            self::PRESET_LAST_MONTH => 'Прошлый месяц',
            self::PRESET_CUSTOM => 'Свой период',
        ];
    }

    /**
     * Borders of the period: `from` — 00:00:00, `to` — the end of the day,
     * both borders inclusive (criterion 11.9). The last week is the
     * Monday…Sunday of the previous calendar week; the custom preset takes
     * the dates from the request.
     *
     * @param  string|null  $from  Y-m-d, only for the custom preset
     * @param  string|null  $to  Y-m-d, only for the custom preset
     * @return array{from: Carbon, to: Carbon}
     */
    public function resolve(string $preset, ?string $from = null, ?string $to = null): array
    {
        $now = Carbon::now();

        return match ($preset) {
            self::PRESET_THIS_MONTH => ['from' => $now->copy()->startOfMonth(), 'to' => $now->copy()->endOfMonth()],
            self::PRESET_LAST_MONTH => ['from' => $now->copy()->subMonthNoOverflow()->startOfMonth(), 'to' => $now->copy()->subMonthNoOverflow()->endOfMonth()],
            self::PRESET_CUSTOM => $this->customPeriod($from, $to),
            // The last week (and any unknown preset) — the default of the screen.
            default => $this->lastWeek($now),
        };
    }

    /**
     * Summary of the period (spec §8.5, criterion 11.9): revenue, cost, profit
     * and margin by the orders created within the borders — the period is the
     * creation date of the order (see DECISIONS). The cost of every order is
     * the fact when it is recorded, otherwise the plan (addendum №1 §2.3) —
     * later price changes never rewrite it. Margin is null when there was no
     * revenue.
     *
     * @return array{revenue: int, cost: int, profit: int, margin: float|null, orders_count: int}
     */
    public function summary(Tenant $tenant, Carbon $from, Carbon $to): array
    {
        $orders = Order::query()
            ->with(['items', 'costFacts', 'writeoffMovements'])
            ->where('orders.tenant_id', $tenant->id)
            ->whereBetween('orders.created_at', [$from, $to])
            ->get();

        $revenue = 0;
        $cost = 0;

        foreach ($orders as $order) {
            $revenue += $this->orders->total($order);
            $cost += $this->orders->cost($order);
        }

        return [
            'revenue' => $revenue,
            'cost' => $cost,
            'profit' => $revenue - $cost,
            'margin' => $revenue > 0 ? ($revenue - $cost) / $revenue : null,
            'orders_count' => $orders->count(),
        ];
    }

    /**
     * Orders of the period with their margins (spec §8.5): the list under the
     * summary. The items are eager loaded, the sums go through the existing
     * methods of OrderService — dozens of orders, but a single query for the
     * orders and their positions. The suggested price of rule 4 (spec §5)
     * comes only for the low-margin ones.
     *
     * @param  Carbon  $from  see resolve()
     * @param  Carbon  $to  see resolve()
     * @return Collection<int, array<string, mixed>>
     */
    public function ordersWithMargins(Tenant $tenant, Carbon $from, Carbon $to): Collection
    {
        return Order::query()
            ->with(['status', 'client', 'items', 'tenant', 'costFacts', 'writeoffMovements'])
            ->where('orders.tenant_id', $tenant->id)
            ->whereBetween('orders.created_at', [$from, $to])
            ->orderBy('number')
            ->get()
            ->map(fn (Order $order) => $this->orderRow($order))
            ->values();
    }

    /**
     * Breakdown of one order for the expansion of the list row (spec §8.5:
     * «по изделиям и расходам»): the positions with the plan lines of the
     * creation moment, the fact rows and the material write-offs by their
     * unit costs, plus the plan/fact/deviation of the order (addendum №1
     * §2.3).
     *
     * @return array<string, mixed>
     */
    public function breakdown(Order $order): array
    {
        $order->loadMissing([
            'status', 'client',
            'items.product.lines.material', 'items.product.lines.operation',
            'costFacts', 'writeoffMovements.material',
        ]);

        $items = $order->items->map(function (OrderItem $item): array {
            $lineTotal = $this->calculator->lineCost((float) $item->qty, $item->unit_price);
            $lineCost = $this->calculator->lineCost((float) $item->qty, (int) $item->plan_cost);

            return [
                'product_name' => $item->product?->name,
                'qty' => (float) $item->qty,
                'unit_price' => $item->unit_price,
                'line_total' => $lineTotal,
                'plan_cost' => (int) $item->plan_cost,
                'line_cost' => $lineCost,
                'line_profit' => $lineTotal - $lineCost,
                // The plan of the position: the composition frozen at creation.
                'plan_lines' => collect($item->plan_lines ?? [])
                    ->map(fn (array $line) => $line + [
                        'amount' => $this->calculator->lineCost((float) $line['qty'], (int) $line['unit_price']),
                    ])
                    ->all(),
            ];
        })->all();

        $hasFact = $this->orders->hasFact($order);

        $data = [
            'order_id' => $order->id,
            'number' => $order->number,
            'created_at' => $order->created_at,
            'client' => $order->client?->name,
            'status' => $order->status === null ? null : ['name' => $order->status->name, 'color' => $order->status->color],
            'items' => $items,
            'total' => $this->orders->total($order),
            'plan_cost' => $this->orders->planCost($order),
            'cost_basis' => $this->orders->costBasis($order),
            // The fact rows (the operations) and the material write-offs by
            // their unit costs — empty lists while there is no fact.
            'facts' => $order->costFacts->map(fn (OrderCostFact $fact): array => [
                'order_item_id' => $fact->order_item_id,
                'line_type' => $fact->line_type,
                'ref_id' => $fact->ref_id,
                'name' => $fact->name,
                'unit' => $fact->unit,
                'qty' => (float) $fact->qty,
                'unit_price' => (int) $fact->unit_price,
                'amount' => (int) $fact->amount,
                'source' => $fact->source,
            ])->all(),
            'materials' => $order->writeoffMovements
                ->groupBy(fn (StockMovement $movement) => $movement->material_id)
                ->map(fn (Collection $movements, int $materialId): array => [
                    'material_id' => $materialId,
                    'name' => $movements->first()?->material?->name,
                    'unit' => $movements->first()?->material?->unit,
                    'qty' => (float) $movements->sum(fn (StockMovement $movement) => abs((float) $movement->qty)),
                    'unit_cost' => (int) ($movements->first()->unit_cost ?? 0),
                    'amount' => (int) round($movements->sum(
                        fn (StockMovement $movement) => abs((float) $movement->qty) * (int) ($movement->unit_cost ?? 0),
                    )),
                ])
                ->values()
                ->all(),
            'cost' => $this->orders->cost($order),
            'profit' => $this->orders->profit($order),
            'margin' => $this->orders->margin($order),
        ];

        // The fact is not there yet — the keys are omitted, not null.
        if ($hasFact) {
            $data += [
                'fact_cost' => $this->orders->factCost($order),
                'deviation' => $this->orders->deviation($order),
            ];
        }

        return $data;
    }

    /**
     * The price of the order with the workspace markup (spec §5 rule 4): the
     * recommendation shown next to a low-margin order. The base is the frozen
     * costs of the positions, the markup is the workspace default («наценка
     * 30 %» of the spec — 30 % by default), the price is rounded up to the
     * rounding step as in the tech card calculation.
     */
    public function suggestedPrice(Order $order): int
    {
        return $this->calculator->price(
            $this->orders->cost($order),
            $this->settings->defaultMarkupPercent($order->tenant),
            $order->tenant,
        );
    }

    /**
     * Monday…Sunday of the previous calendar week.
     *
     * @return array{from: Carbon, to: Carbon}
     */
    protected function lastWeek(Carbon $now): array
    {
        // The Monday of the current week minus a week — the previous Monday.
        $from = $now->copy()->startOfWeek(Carbon::MONDAY)->subWeek();
        $to = $from->copy()->addDays(6)->endOfDay();

        return ['from' => $from, 'to' => $to];
    }

    /**
     * The custom period of the request: both borders are required.
     *
     * @return array{from: Carbon, to: Carbon}
     */
    protected function customPeriod(?string $from, ?string $to): array
    {
        if ($from === null || $to === null) {
            throw ValidationException::withMessages([
                'from' => __('Укажите даты своего периода.'),
            ]);
        }

        try {
            $start = Carbon::parse($from)->startOfDay();
            $end = Carbon::parse($to)->endOfDay();
        } catch (InvalidFormatException) {
            throw ValidationException::withMessages([
                'from' => __('Укажите даты в формате ГГГГ-ММ-ДД.'),
            ]);
        }

        if ($start->gt($end)) {
            throw ValidationException::withMessages([
                'from' => __('Дата начала позже даты окончания.'),
            ]);
        }

        return ['from' => $start, 'to' => $end];
    }

    /**
     * One row of the list: the order and its money (the keys are filtered by
     * the rights in the controller).
     *
     * @return array<string, mixed>
     */
    protected function orderRow(Order $order): array
    {
        $low = $this->orders->isLowMargin($order);

        return [
            'order' => $order,
            'id' => $order->id,
            'number' => $order->number,
            'created_at' => $order->created_at,
            'client' => $order->client?->name,
            'status' => $order->status === null ? null : ['name' => $order->status->name, 'color' => $order->status->color],
            'total' => $this->orders->total($order),
            'cost' => $this->orders->cost($order),
            'profit' => $this->orders->profit($order),
            'margin' => $this->orders->margin($order),
            'is_low_margin' => $low,
            'suggested_price' => $low ? $this->suggestedPrice($order) : null,
        ];
    }
}
