<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PresentsOrders;
use App\Http\Controllers\Concerns\ResolvesWorkspace;
use App\Models\Order;
use App\Services\OrderService;
use App\Services\ReportService;
use App\Support\TenantContext;
use App\Support\TenantSettings;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The profit report of the workspace (spec §8.5, criterion 11.9): the summary
 * of the period, the orders with their margins and the breakdown of one order.
 * JSON for the API, HTML for the screen (?preset=&from=&to=&order=ID). The
 * route is gated by finance.reports (spec §6.3): the whole screen is
 * financial, a member without the right is rejected with 403.
 */
class ReportController extends Controller
{
    use PresentsOrders, ResolvesWorkspace;

    public function __construct(
        protected TenantContext $context,
        protected ReportService $reports,
        protected OrderService $orders,
        protected TenantSettings $settings,
    ) {}

    public function index(Request $request): JsonResponse|View
    {
        $tenant = $this->requireTenant();
        $user = $request->user();

        $data = $request->validate([
            'preset' => ['nullable', Rule::in(ReportService::PRESETS)],
            'from' => ['nullable', 'date', 'required_if:preset,'.ReportService::PRESET_CUSTOM],
            'to' => ['nullable', 'date', 'required_if:preset,'.ReportService::PRESET_CUSTOM, 'after_or_equal:from'],
        ]);

        $preset = $data['preset'] ?? ReportService::PRESET_LAST_WEEK;

        ['from' => $from, 'to' => $to] = $this->reports->resolve($preset, $data['from'] ?? null, $data['to'] ?? null);

        $period = [
            'preset' => $preset,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
        ];
        $summary = $this->presentSummary($this->reports->summary($tenant, $from, $to), $user);
        $rows = $this->reports->ordersWithMargins($tenant, $from, $to)
            ->map(fn (array $row) => $this->presentRow($row, $user))
            ->all();
        $breakdown = $this->presentBreakdown($request, $user);

        if (! $request->wantsJson()) {
            return view('reports.index', [
                'presets' => $this->reports->periods(),
                'preset' => $preset,
                'period' => $period,
                'summary' => $summary,
                'orders' => $rows,
                'breakdown' => $breakdown,
                // The financial blocks of the screen follow the rights: the
                // data is not put into the response at all without them
                // (criterion 11.5, see DECISIONS).
                'canCost' => (bool) $user?->fieldsCostVisible(),
                'canProfit' => (bool) $user?->profitVisible(),
                // The markup of the suggested price label (spec §5 rule 4)
                'defaultMarkup' => $this->settings->defaultMarkupPercent($tenant),
            ]);
        }

        return response()->json([
            'period' => $period,
            'summary' => $summary,
            'data' => $rows,
            'breakdown' => $breakdown,
        ]);
    }

    /**
     * Summary keys follow the finance rights (spec §6.3): the revenue is
     * always there — the route already requires finance.reports; the cost
     * comes with finance.view_cost or products.view_cost, the profit and the
     * margin — with finance.view_profit. The keys are omitted, not null.
     *
     * @param  array{revenue: int, cost: int, profit: int, margin: float|null, orders_count: int}  $summary
     * @return array<string, mixed>
     */
    protected function presentSummary(array $summary, ?Authenticatable $user): array
    {
        $data = [
            'orders_count' => $summary['orders_count'],
            'revenue' => $summary['revenue'],
        ];

        if ($user?->fieldsCostVisible()) {
            $data['cost'] = $summary['cost'];
        }

        if ($user?->profitVisible()) {
            $data += [
                'profit' => $summary['profit'],
                'margin' => $summary['margin'],
            ];
        }

        return $data;
    }

    /**
     * One row of the list (spec §8.5): the order and the money of the order —
     * the total follows the 'all' scope of orders.view, the cost and the
     * profit follow the finance rights (the same rules as the order screens).
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function presentRow(array $row, ?Authenticatable $user): array
    {
        $data = [
            'id' => $row['id'],
            'number' => $row['number'],
            'created_at' => $row['created_at']?->toDateString(),
            'client' => $row['client'],
            'status' => $row['status'],
        ];

        if ($this->seesOrderPrices($user)) {
            $data['total'] = $row['total'];
        }

        if ($user?->fieldsCostVisible()) {
            $data['cost'] = $row['cost'];
        }

        if ($user?->profitVisible()) {
            $data += [
                'profit' => $row['profit'],
                'margin' => $row['margin'],
                'is_low_margin' => $row['is_low_margin'],
            ];

            // Rule 4 (spec §5): the suggested price is seen by those who see
            // the profit at all.
            if ($row['suggested_price'] !== null) {
                $data['suggested_price'] = $row['suggested_price'];
            }
        }

        return $data;
    }

    /**
     * The breakdown of the expanded order (spec §8.5) — only with ?order=ID
     * of the workspace: a foreign one is not found (the tenant scope, 404).
     *
     * @return array<string, mixed>|null
     */
    protected function presentBreakdown(Request $request, ?Authenticatable $user): ?array
    {
        $id = (int) $request->input('order');

        if ($id <= 0) {
            return null;
        }

        $order = Order::query()->findOrFail($id);

        $breakdown = $this->reports->breakdown($order);

        $items = array_map(fn (array $item) => $this->presentBreakdownItem($item, $user), $breakdown['items']);

        $data = [
            'order_id' => $breakdown['order_id'],
            'number' => $breakdown['number'],
            'created_at' => $breakdown['created_at']?->toDateString(),
            'client' => $breakdown['client'],
            'status' => $breakdown['status'],
            'items' => $items,
        ];

        if ($this->seesOrderPrices($user)) {
            $data['total'] = $breakdown['total'];
        }

        if ($user?->fieldsCostVisible()) {
            // The plan, the fact rows and the material write-offs — all of it
            // is the cost data (spec §6.3, addendum №1 §2.3).
            $data += [
                'plan_cost' => $breakdown['plan_cost'],
                'cost_basis' => $breakdown['cost_basis'],
                'facts' => $breakdown['facts'],
                'materials' => $breakdown['materials'],
                'cost' => $breakdown['cost'],
            ];

            // The fact is not there yet — the keys are omitted, not null.
            if (array_key_exists('fact_cost', $breakdown)) {
                $data += [
                    'fact_cost' => $breakdown['fact_cost'],
                    'deviation' => $breakdown['deviation'],
                ];
            }
        }

        if ($user?->profitVisible()) {
            $data += [
                'profit' => $breakdown['profit'],
                'margin' => $breakdown['margin'],
            ];
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    protected function presentBreakdownItem(array $item, ?Authenticatable $user): array
    {
        $data = [
            'product_name' => $item['product_name'],
            'qty' => $item['qty'],
        ];

        if ($this->seesOrderPrices($user)) {
            $data += [
                'unit_price' => $item['unit_price'],
                'line_total' => $item['line_total'],
            ];
        }

        if ($user?->fieldsCostVisible()) {
            $data += [
                'plan_cost' => $item['plan_cost'],
                'line_cost' => $item['line_cost'],
                // The plan lines with their amounts (addendum №1 §2.3).
                'plan_lines' => $item['plan_lines'],
            ];
        }

        if ($user?->profitVisible()) {
            $data['line_profit'] = $item['line_profit'];
        }

        return $data;
    }
}
