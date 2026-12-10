<?php

namespace Tests\Feature\Reports;

use App\Models\Order;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * The profit report (spec §8.5, criterion 11.9): the borders of the period,
 * the summary by the orders of the period only, the frozen costs (spec §5
 * rule 1) and the suggested price of the rule 4.
 */
class ReportServiceTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    private ReportService $reports;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reports = app(ReportService::class);
    }

    public function test_presets_of_the_screen_with_the_default_first(): void
    {
        $this->assertSame(
            ['last_week', 'this_month', 'last_month', 'custom'],
            array_keys($this->reports->periods()),
        );
        $this->assertSame('Прошлая неделя', $this->reports->periods()['last_week']);
        $this->assertSame('last_week', ReportService::PRESETS[0]);
    }

    public function test_last_week_is_the_monday_sunday_of_the_previous_week(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 15:30:00')); // Wednesday

        ['from' => $from, 'to' => $to] = $this->reports->resolve(ReportService::PRESET_LAST_WEEK);

        $this->assertSame('2026-11-30', $from->toDateString()); // Monday
        $this->assertSame('00:00:00', $from->format('H:i:s'));
        $this->assertSame('2026-12-06', $to->toDateString()); // Sunday
        $this->assertSame('23:59:59', $to->format('H:i:s'));
    }

    public function test_month_presets_border_the_months(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 15:30:00'));

        $period = $this->reports->resolve(ReportService::PRESET_THIS_MONTH);

        $this->assertSame('2026-12-01 00:00:00', $period['from']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-31 23:59:59', $period['to']->format('Y-m-d H:i:s'));

        $period = $this->reports->resolve(ReportService::PRESET_LAST_MONTH);

        $this->assertSame('2026-11-01 00:00:00', $period['from']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-30 23:59:59', $period['to']->format('Y-m-d H:i:s'));
    }

    public function test_last_month_survives_a_short_previous_month(): void
    {
        // The 31st: a blind subMonth would slide into March.
        $this->travelTo(Carbon::parse('2026-03-31 15:30:00'));

        $period = $this->reports->resolve(ReportService::PRESET_LAST_MONTH);

        $this->assertSame('2026-02-01', $period['from']->toDateString());
        $this->assertSame('2026-02-28', $period['to']->toDateString());
    }

    public function test_custom_period_takes_the_dates_of_the_request(): void
    {
        ['from' => $from, 'to' => $to] = $this->reports->resolve(ReportService::PRESET_CUSTOM, '2026-11-01', '2026-11-15');

        $this->assertSame('2026-11-01 00:00:00', $from->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-15 23:59:59', $to->format('Y-m-d H:i:s'));
    }

    public function test_custom_period_without_dates_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->reports->resolve(ReportService::PRESET_CUSTOM);
    }

    public function test_an_unknown_preset_falls_back_to_the_last_week(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 15:30:00'));

        ['from' => $from] = $this->reports->resolve('nonsense');

        $this->assertSame('2026-11-30', $from->toDateString());
    }

    public function test_summary_counts_only_the_orders_of_the_period(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);

        $this->travelTo(Carbon::parse('2026-11-10 12:00:00'));
        $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $this->travelTo(Carbon::parse('2026-12-03 12:00:00'));
        $inside = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $this->travelTo(Carbon::parse('2027-01-15 12:00:00'));
        $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $this->travelTo(Carbon::parse('2026-12-09 12:00:00'));
        ['from' => $from, 'to' => $to] = $this->reports->resolve(ReportService::PRESET_LAST_WEEK);

        $summary = $this->reports->summary($tenant, $from, $to);

        // Criterion 11.9: the orders before and after the period do not count.
        $this->assertSame(1, $summary['orders_count']);
        $this->assertSame(575000, $summary['revenue']);

        $numbers = $this->reports->ordersWithMargins($tenant, $from, $to)->pluck('number')->all();

        $this->assertSame([$inside->number], $numbers);
    }

    public function test_the_borders_of_the_period_are_inclusive(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);

        $this->travelTo(Carbon::parse('2026-11-30 00:00:00'));
        $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $this->travelTo(Carbon::parse('2026-12-06 23:59:59'));
        $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $this->travelTo(Carbon::parse('2026-12-09 12:00:00'));
        ['from' => $from, 'to' => $to] = $this->reports->resolve(ReportService::PRESET_LAST_WEEK);

        $this->assertSame(2, $this->reports->summary($tenant, $from, $to)['orders_count']);
    }

    public function test_summary_sums_two_orders_by_their_positions(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $cheap = $this->cheapProduct($tenant);

        $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 2]]);
        $this->createOrder($owner, $tenant, [['product_id' => $cheap->id, 'qty' => 1]]);

        ['from' => $from, 'to' => $to] = $this->reports->resolve(ReportService::PRESET_THIS_MONTH);

        // revenue = 2 × 5750 ₽ + 4400 ₽ = 15 900 ₽, cost = 2 × 4400 ₽ + 4400 ₽ = 13 200 ₽.
        $summary = $this->reports->summary($tenant, $from, $to);

        $this->assertSame(2, $summary['orders_count']);
        $this->assertSame(1590000, $summary['revenue']);
        $this->assertSame(1320000, $summary['cost']);
        $this->assertSame(270000, $summary['profit']);
        $this->assertEqualsWithDelta(270000 / 1590000, $summary['margin'], 0.000001);
    }

    public function test_margin_is_null_when_there_is_no_revenue(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $order = $this->createOrder($owner, $tenant, [['product_id' => $this->createPricedProduct($tenant)[0]->id, 'qty' => 1]]);
        $order->items()->delete();

        ['from' => $from, 'to' => $to] = $this->reports->resolve(ReportService::PRESET_THIS_MONTH);

        $summary = $this->reports->summary($tenant, $from, $to);

        $this->assertSame(0, $summary['revenue']);
        $this->assertSame(0, $summary['profit']);
        $this->assertNull($summary['margin']);
        $this->assertSame(1, $summary['orders_count']);
    }

    public function test_a_deleted_order_leaves_the_report(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $order->delete();

        ['from' => $from, 'to' => $to] = $this->reports->resolve(ReportService::PRESET_THIS_MONTH);

        $this->assertSame(0, $this->reports->summary($tenant, $from, $to)['orders_count']);
        $this->assertCount(0, $this->reports->ordersWithMargins($tenant, $from, $to));
    }

    public function test_summary_ignores_later_price_changes(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product, $material] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        ['from' => $from, 'to' => $to] = $this->reports->resolve(ReportService::PRESET_THIS_MONTH);
        $before = $this->reports->summary($tenant, $from, $to);

        // Everything the tech card was built from changes after the order.
        $material->update(['price' => 200000]);
        $product->update(['markup_percent' => 60]);
        $tenant->update(['settings' => ['hourly_rate' => 200000, 'overhead_percent' => 25]]);

        $after = $this->reports->summary($tenant, $from, $to);

        // Rule 1: the cost of the positions is frozen at creation.
        $this->assertSame($before, $after);
        $this->assertSame(575000, $after['revenue']);
        $this->assertSame(440000, $after['cost']);

        $row = $this->reports->ordersWithMargins($tenant, $from, $to)->first();

        $this->assertSame($order->number, $row['number']);
        $this->assertSame(575000, $row['total']);
        $this->assertSame(440000, $row['cost']);
        $this->assertSame(135000, $row['profit']);
        $this->assertFalse($row['is_low_margin']);
    }

    public function test_low_margin_order_carries_the_suggested_price(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $cheap = $this->cheapProduct($tenant);
        $this->createOrder($owner, $tenant, [['product_id' => $cheap->id, 'qty' => 1]]);

        ['from' => $from, 'to' => $to] = $this->reports->resolve(ReportService::PRESET_THIS_MONTH);

        $row = $this->reports->ordersWithMargins($tenant, $from, $to)->first();

        $this->assertTrue($row['is_low_margin']);
        $this->assertEqualsWithDelta(0.0, $row['margin'], 0.0001);
        // cost 4400 ₽ × 1.3 = 5720 ₽ → up to the 50 ₽ step = 5750 ₽.
        $this->assertSame(575000, $row['suggested_price']);
    }

    public function test_suggested_price_follows_the_workspace_markup_and_step(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $cheap = $this->cheapProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $cheap->id, 'qty' => 1]]);

        // The workspace changed the default markup and the step.
        $tenant->update(['settings' => ['default_markup_percent' => 50, 'rounding_step' => 7000]]);

        // 4400 ₽ × 1.5 = 6600 ₽ → up to the 70 ₽ step = 6650 ₽.
        $this->assertSame(665000, $this->reports->suggestedPrice($order->fresh()));
    }

    public function test_suggested_price_sums_the_positions_and_rounds_once(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $cheap = $this->cheapProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $cheap->id, 'qty' => 2]]);

        // cost 8800 ₽ × 1.3 = 11 440 ₽ → up to the 50 ₽ step = 11 450 ₽.
        $this->assertSame(1145000, $this->reports->suggestedPrice($order));
    }

    public function test_breakdown_lists_the_positions_and_the_totals(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product, $material] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 2]]);

        $breakdown = $this->reports->breakdown($order);

        $this->assertSame($order->number, $breakdown['number']);
        $this->assertSame('Труба 40×40', $material->name);
        $this->assertSame('Стол', $breakdown['items'][0]['product_name']);
        $this->assertSame(2.0, $breakdown['items'][0]['qty']);
        $this->assertSame(575000, $breakdown['items'][0]['unit_price']);
        $this->assertSame(1150000, $breakdown['items'][0]['line_total']);
        $this->assertSame(440000, $breakdown['items'][0]['plan_cost']);
        $this->assertSame(880000, $breakdown['items'][0]['line_cost']);
        $this->assertSame(270000, $breakdown['items'][0]['line_profit']);
        // The plan lines of the creation moment: the material and «Работа».
        $this->assertSame('Труба 40×40', $breakdown['items'][0]['plan_lines'][0]['name']);
        $this->assertEquals(2.0, $breakdown['items'][0]['plan_lines'][0]['qty']);
        $this->assertSame(100000, $breakdown['items'][0]['plan_lines'][0]['unit_price']);
        $this->assertSame(200000, $breakdown['items'][0]['plan_lines'][0]['amount']);
        $this->assertSame(1150000, $breakdown['total']);
        $this->assertSame(880000, $breakdown['plan_cost']);
        $this->assertSame('plan', $breakdown['cost_basis']);
        $this->assertSame([], $breakdown['facts']);
        $this->assertSame([], $breakdown['materials']);
        $this->assertArrayNotHasKey('fact_cost', $breakdown);
        $this->assertSame(880000, $breakdown['cost']);
        $this->assertSame(270000, $breakdown['profit']);
    }

    public function test_the_report_counts_only_the_orders_of_the_workspace(): void
    {
        [$ownerA, $tenantA] = $this->createWorkspace();
        [$ownerB, $tenantB] = $this->createWorkspace();
        [$productB] = $this->createPricedProduct($tenantB);
        $this->createOrder($ownerB, $tenantB, [['product_id' => $productB->id, 'qty' => 1]]);

        $this->setTenantContext($ownerA, $tenantA);

        ['from' => $from, 'to' => $to] = $this->reports->resolve(ReportService::PRESET_THIS_MONTH);

        $this->assertSame(0, $this->reports->summary($tenantA, $from, $to)['orders_count']);
        $this->assertCount(0, $this->reports->ordersWithMargins($tenantA, $from, $to));
    }
}
