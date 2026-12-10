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
 * The HTML screen of the profit report (spec §8.5, criterion 11.9): the period
 * presets, the summary, the orders with their margins and the breakdown of the
 * expanded order. The money is rendered from the keys the server put into the
 * response — without the right a key is absent at all (spec §6.3, criterion
 * 11.5, see DECISIONS 37/45).
 */
class ReportScreensTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    /**
     * Two orders of the previous week: a profitable one and a zero-margin one
     * with the suggested price of rule 4 (spec §5). Today is 2026-12-09, so
     * the default period «прошлая неделя» is 2026-11-30…2026-12-06.
     *
     * @return array{0: User, 1: Tenant, 2: Order, 3: Order}
     */
    protected function periodFixture(): array
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $cheap = $this->cheapProduct($tenant);

        $this->travelTo(Carbon::parse('2026-12-03 12:00:00'));
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $lowOrder = $this->createOrder($owner, $tenant, [['product_id' => $cheap->id, 'qty' => 1]]);
        $this->travelTo(Carbon::parse('2026-12-09 12:00:00'));

        return [$owner, $tenant, $order, $lowOrder];
    }

    public function test_the_owner_sees_the_period_the_summary_and_the_orders(): void
    {
        [$owner, $tenant, $order, $lowOrder] = $this->periodFixture();

        $this->actAsMember($owner, $tenant)
            ->get('/reports')
            ->assertOk()
            ->assertSee('Прибыль')
            ->assertSee('Отчёт за период')
            // The last week is the default of the screen: Nov, 30 — Dec, 6.
            ->assertSee('30.11.2026')
            ->assertSee('06.12.2026')
            ->assertSee('Заказов')
            ->assertSee('Выручка')
            ->assertSee('10 150,00') // revenue of the period
            ->assertSee('8 800,00') // cost of the period
            ->assertSee('1 350,00') // profit of the period
            ->assertSee('13,3 %') // margin of the period
            ->assertSee($order->number)
            ->assertSee($lowOrder->number)
            ->assertSee('5 750,00'); // total of the order
    }

    public function test_presets_switch_the_period(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 12:00:00'));
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        // The order of today: of this month, but neither the last week nor the last month.
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $response = $this->actAsMember($owner, $tenant)->get('/reports?preset=this_month')->assertOk();

        $response->assertSee('01.12.2026')
            ->assertSee('31.12.2026')
            ->assertSee($order->number)
            ->assertSee('5 750,00');
        $this->assertMatchesRegularExpression('#preset=this_month"[^>]*bg-indigo-600#', $response->getContent());

        $response = $this->actAsMember($owner, $tenant)->get('/reports?preset=last_month')->assertOk();

        $response->assertSee('01.11.2026')
            ->assertSee('30.11.2026')
            ->assertSee('Заказов в периоде нет');
        $this->assertMatchesRegularExpression('#preset=last_month"[^>]*bg-indigo-600#', $response->getContent());
    }

    public function test_the_custom_period_takes_dates_from_the_form(): void
    {
        [$owner, $tenant, $order] = $this->periodFixture();

        $response = $this->actAsMember($owner, $tenant)
            ->get('/reports?preset=custom&from=2026-12-03&to=2026-12-03')
            ->assertOk();

        $response->assertSee('Свой период')
            ->assertSee('03.12.2026')
            ->assertSee('Применить')
            ->assertSee('value="2026-12-03"', false)
            ->assertSee($order->number)
            ->assertSee('5 750,00');
        $this->assertMatchesRegularExpression('#preset=custom"[^>]*bg-indigo-600#', $response->getContent());

        // The dates are required: back with the error (the form of the screen).
        $this->actAsMember($owner, $tenant)
            ->get('/reports?preset=custom', ['referer' => route('reports.index')])
            ->assertRedirect(route('reports.index'))
            ->assertSessionHasErrors('from');
    }

    public function test_the_low_margin_order_is_highlighted_with_the_suggested_price(): void
    {
        [$owner, $tenant] = $this->periodFixture();

        $this->actAsMember($owner, $tenant)
            ->get('/reports')
            ->assertOk()
            ->assertSee('Предложение: цена с наценкой 30 %: 5 750,00 ₽')
            ->assertSee('text-red-600', false); // the margin of the order is highlighted
    }

    public function test_a_member_without_finance_rights_sees_no_cost_and_no_profit(): void
    {
        [$owner, $tenant] = $this->periodFixture();
        // finance.reports without the financial rights: the screen is open, the money is not.
        $member = $this->memberWithRole($tenant, ['orders.view' => 'all', 'finance.reports' => 'all']);

        $this->actAsMember($member, $tenant)
            ->get('/reports')
            ->assertOk()
            ->assertSee('10 150,00') // revenue
            ->assertSee('5 750,00') // total of the order (orders.view «all»)
            ->assertDontSee('8 800,00') // cost of the period
            ->assertDontSee('1 350,00') // profit
            ->assertDontSee('13,3 %')
            ->assertDontSee('Себестоимость')
            ->assertDontSee('Маржа')
            ->assertDontSee('Предложение');
    }

    public function test_a_member_with_view_cost_but_without_view_profit_sees_no_profit(): void
    {
        [$owner, $tenant] = $this->periodFixture();
        // The manager of the preset (§6.4) has no finance rights at all and gets
        // 403 — the report with the cost but without finance.view_profit is the
        // closest role the screen can render.
        $member = $this->memberWithRole($tenant, [
            'orders.view' => 'all',
            'finance.reports' => 'all',
            'finance.view_cost' => 'all',
        ]);

        $this->actAsMember($member, $tenant)
            ->get('/reports')
            ->assertOk()
            ->assertSee('Себестоимость')
            ->assertSee('8 800,00') // cost of the period
            ->assertDontSee('1 350,00') // profit
            ->assertDontSee('13,3 %')
            ->assertDontSee('Маржа')
            ->assertDontSee('Предложение');
    }

    public function test_the_screen_is_closed_without_finance_reports(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        // The presets of the spec without finance.reports (§6.3, §6.4).
        foreach (['Исполнитель', 'Менеджер', 'Кладовщик'] as $presetName) {
            $member = $this->addMember($tenant, $this->roleByName($tenant, $presetName));
            $this->actAsMember($member, $tenant)->get('/reports')->assertForbidden();
        }
    }

    public function test_the_breakdown_of_the_expanded_order(): void
    {
        [$owner, $tenant, $order] = $this->periodFixture();

        $this->actAsMember($owner, $tenant)
            ->get('/reports?order='.$order->id)
            ->assertOk()
            ->assertSee('Разбивка заказа')
            ->assertSee($order->number)
            ->assertSee('Стол')
            ->assertSee('5 750,00') // line total and the total of the order
            ->assertSee('4 400,00') // line cost and the cost of the order
            ->assertSee('1 350,00') // line profit and the profit of the order
            ->assertSee('23,5 %') // margin of the order
            ->assertSee(route('orders.show', $order->id))
            ->assertSee('Скрыть разбивку');

        // Without ?order= the breakdown is not rendered at all.
        $this->actAsMember($owner, $tenant)
            ->get('/reports')
            ->assertOk()
            ->assertDontSee('Разбивка заказа')
            ->assertDontSee('Скрыть разбивку');
    }

    public function test_the_reports_navigation_is_active(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $response = $this->actAsMember($owner, $tenant)->get('/reports')->assertOk();

        $response->assertSee(route('reports.index'));

        // The item of the mobile menu «Прибыль» is marked as the current one.
        $this->assertMatchesRegularExpression('#href="[^"]*reports"[^>]*text-indigo-600#', $response->getContent());
    }
}
