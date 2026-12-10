<?php

namespace Tests\Feature\Reports;

use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * The report screen as JSON (spec §8.5): the preset of the period, the
 * breakdown of the expanded order and the financial keys that leave the
 * server only with the matching rights (spec §6.3, criterion 11.5).
 */
class ReportsApiTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    /**
     * Two orders of one period: a profitable one and a zero-margin one with
     * the suggested price of rule 4 (spec §5).
     *
     * @return array{0: User, 1: Tenant, 2: Order, 3: Order}
     */
    protected function defineFixture(): array
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $cheap = $this->cheapProduct($tenant);

        // Thursday of the previous week: the default report period («прошлая
        // неделя») covers the orders when the report is requested on 2026-12-09.
        $this->travelTo(Carbon::parse('2026-12-03 12:00:00'));
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $lowOrder = $this->createOrder($owner, $tenant, [['product_id' => $cheap->id, 'qty' => 1]]);
        $this->travelTo(Carbon::parse('2026-12-09 12:00:00'));

        return [$owner, $tenant, $order, $lowOrder];
    }

    public function test_owner_sees_the_summary_the_orders_and_the_breakdown(): void
    {
        [$owner, $tenant, $order, $lowOrder] = $this->defineFixture();

        $response = $this->actAsMember($owner, $tenant)->getJson('/reports')->assertOk();

        $response->assertJsonPath('period.preset', 'last_week')
            ->assertJsonPath('summary.orders_count', 2)
            ->assertJsonPath('summary.revenue', 1015000)
            ->assertJsonPath('summary.cost', 880000)
            ->assertJsonPath('summary.profit', 135000)
            ->assertJsonCount(2, 'data');

        $data = collect($response->json('data'))->keyBy('number');

        $this->assertSame(575000, $data[$order->number]['total']);
        $this->assertSame(440000, $data[$order->number]['cost']);
        $this->assertSame(135000, $data[$order->number]['profit']);
        $this->assertFalse((bool) $data[$order->number]['is_low_margin']);
        $this->assertArrayNotHasKey('suggested_price', $data[$order->number]);

        // Rule 4: the suggested price comes only for the low-margin order.
        $this->assertTrue((bool) $data[$lowOrder->number]['is_low_margin']);
        $this->assertSame(575000, $data[$lowOrder->number]['suggested_price']);
    }

    public function test_custom_period_of_the_request_filters_the_orders(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        // An order outside the custom period.
        $this->travelTo(now()->addWeeks(2));
        $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $this->travelBack();

        $response = $this->actAsMember($owner, $tenant)
            ->getJson('/reports?preset=custom&from='.now()->toDateString().'&to='.now()->toDateString())
            ->assertOk();

        $response->assertJsonPath('period.preset', 'custom')
            ->assertJsonPath('period.from', now()->toDateString())
            ->assertJsonPath('period.to', now()->toDateString())
            ->assertJsonPath('summary.orders_count', 1)
            ->assertJsonPath('data.0.number', $order->number);
    }

    public function test_custom_period_without_dates_is_rejected(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)->getJson('/reports?preset=custom')->assertStatus(422);

        $this->actAsMember($owner, $tenant)->getJson('/reports?preset=nonsense')->assertStatus(422);

        $this->actAsMember($owner, $tenant)
            ->getJson('/reports?preset=custom&from=2026-11-01&to=2026-10-01')
            ->assertStatus(422);
    }

    public function test_breakdown_of_the_expanded_order(): void
    {
        [$owner, $tenant, $order] = $this->defineFixture();

        $this->actAsMember($owner, $tenant)
            ->getJson('/reports?order='.$order->id)
            ->assertOk()
            ->assertJsonPath('breakdown.order_id', $order->id)
            ->assertJsonPath('breakdown.number', $order->number)
            ->assertJsonPath('breakdown.items.0.product_name', 'Стол')
            ->assertJsonPath('breakdown.items.0.line_total', 575000)
            ->assertJsonPath('breakdown.items.0.plan_cost', 440000)
            ->assertJsonPath('breakdown.items.0.line_cost', 440000)
            ->assertJsonPath('breakdown.items.0.line_profit', 135000)
            ->assertJsonPath('breakdown.total', 575000)
            ->assertJsonPath('breakdown.plan_cost', 440000)
            ->assertJsonPath('breakdown.cost', 440000)
            ->assertJsonPath('breakdown.profit', 135000);

        // Without ?order= the breakdown is not in the payload at all.
        $response = $this->actAsMember($owner, $tenant)->getJson('/reports')->assertOk();

        $this->assertNull($response->json('breakdown'));
    }

    public function test_the_accountant_sees_the_financial_fields(): void
    {
        [$owner, $tenant, $order, $lowOrder] = $this->defineFixture();
        $accountant = $this->addMember($tenant, $this->roleByName($tenant, 'Бухгалтер'));

        $response = $this->actAsMember($accountant, $tenant)->getJson('/reports')->assertOk();

        foreach (['revenue', 'cost', 'profit', 'margin', 'orders_count'] as $key) {
            $this->assertArrayHasKey($key, $response->json('summary'));
        }

        $row = collect($response->json('data'))->keyBy('number')[$lowOrder->number];

        foreach (['total', 'cost', 'profit', 'margin', 'is_low_margin', 'suggested_price'] as $key) {
            $this->assertArrayHasKey($key, $row);
        }
    }

    public function test_the_report_is_closed_without_finance_reports(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        // The executor of the preset: own orders, no finance rights at all.
        $executor = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));
        $this->actAsMember($executor, $tenant)->getJson('/reports')->assertForbidden();

        // Any role without finance.reports — the screen is financial (spec §6.3).
        $manager = $this->addMember($tenant, $this->roleByName($tenant, 'Менеджер'));
        $this->actAsMember($manager, $tenant)->getJson('/reports')->assertForbidden();

        $stockkeeper = $this->addMember($tenant, $this->roleByName($tenant, 'Кладовщик'));
        $this->actAsMember($stockkeeper, $tenant)->getJson('/reports')->assertForbidden();
    }

    public function test_cost_keys_are_omitted_without_view_cost(): void
    {
        [$owner, $tenant, $order] = $this->defineFixture();
        $member = $this->memberWithRole($tenant, [
            'orders.view' => 'all',
            'finance.reports' => 'all',
            'finance.view_profit' => 'all',
        ]);

        $response = $this->actAsMember($member, $tenant)
            ->getJson('/reports?order='.$order->id)
            ->assertOk();

        $summary = $response->json('summary');

        $this->assertArrayHasKey('revenue', $summary);
        $this->assertArrayHasKey('profit', $summary);
        $this->assertArrayNotHasKey('cost', $summary);

        $row = $response->json('data.0');
        $breakdown = $response->json('breakdown');

        // Profit is visible, cost is not (spec §6.3: separate rights).
        $this->assertArrayHasKey('profit', $row);
        foreach ([$summary, $row, $breakdown, $breakdown['items'][0]] as $payload) {
            $this->assertArrayNotHasKey('cost', $payload);
        }

        $this->assertArrayNotHasKey('plan_cost', $breakdown['items'][0]);
        $this->assertArrayNotHasKey('line_cost', $breakdown['items'][0]);
        $this->assertArrayHasKey('line_profit', $breakdown['items'][0]);
    }

    public function test_profit_keys_are_omitted_without_view_profit(): void
    {
        [$owner, $tenant, $order, $lowOrder] = $this->defineFixture();
        $member = $this->memberWithRole($tenant, [
            'orders.view' => 'all',
            'finance.reports' => 'all',
            'finance.view_cost' => 'all',
        ]);

        $response = $this->actAsMember($member, $tenant)
            ->getJson('/reports?order='.$order->id)
            ->assertOk();

        $summary = $response->json('summary');

        $this->assertArrayHasKey('revenue', $summary);
        $this->assertArrayHasKey('cost', $summary);
        $this->assertArrayNotHasKey('profit', $summary);
        $this->assertArrayNotHasKey('margin', $summary);

        $row = collect($response->json('data'))->keyBy('number')[$lowOrder->number];

        $this->assertArrayHasKey('total', $row);
        $this->assertArrayHasKey('cost', $row);
        foreach (['profit', 'margin', 'is_low_margin', 'suggested_price'] as $key) {
            $this->assertArrayNotHasKey($key, $row);
        }

        $breakdown = $response->json('breakdown');
        $this->assertArrayNotHasKey('profit', $breakdown);
        $this->assertArrayNotHasKey('margin', $breakdown);
        $this->assertArrayHasKey('plan_cost', $breakdown['items'][0]);
        $this->assertArrayHasKey('facts', $breakdown);
        $this->assertArrayNotHasKey('line_profit', $breakdown['items'][0]);
    }

    public function test_a_report_of_a_foreign_workspace_is_empty_and_its_orders_are_not_found(): void
    {
        [$ownerA, $tenantA] = $this->createWorkspace();
        [$ownerB, $tenantB] = $this->createWorkspace();
        [$productB] = $this->createPricedProduct($tenantB);
        $foreignOrder = $this->createOrder($ownerB, $tenantB, [['product_id' => $productB->id, 'qty' => 1]]);

        $response = $this->actAsMember($ownerA, $tenantA)->getJson('/reports')->assertOk();

        $response->assertJsonPath('summary.orders_count', 0)
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('summary.revenue', 0);

        // Criterion 11.7: the breakdown of the order of another workspace is 404.
        $this->actAsMember($ownerA, $tenantA)->getJson('/reports?order='.$foreignOrder->id)->assertNotFound();
    }
}
