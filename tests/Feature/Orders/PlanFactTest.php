<?php

namespace Tests\Feature\Orders;

use App\Models\AuditLog;
use App\Models\OrderCostFact;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * The plan and the fact of the order (addendum №1 §2.3, criteria 11 and 12 of
 * the spec §5): the plan is frozen at creation and is recalculable by hand
 * until the write-off, the fact is recorded by the write-off trigger and never
 * changes after it.
 */
class PlanFactTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    /**
     * The plan of the order: 2 м × 1000 ₽ + 2 ч × 1000 ₽ = 4000 ₽ raw,
     * 4400 ₽ with the overhead; the sale price is 5750 ₽.
     */
    public function test_the_plan_is_frozen_and_the_current_margin_follows_the_prices(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product, $material] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $row = $this->actAsMember($owner, $tenant)->getJson("/orders/{$order->id}")->assertOk()->json('data');

        // Criterion 11: the plan is frozen, the fact is not there yet.
        $this->assertSame(440000, $row['plan_cost']);
        $this->assertSame('plan', $row['cost_basis']);
        $this->assertArrayNotHasKey('fact_cost', $row);
        $this->assertArrayNotHasKey('deviation', $row);
        $this->assertEqualsWithDelta(0.2348, $row['current_margin'], 0.0001);

        // The material got more expensive after the creation: the plan does not
        // move, the current margin does.
        $material->update(['price' => 150000]);

        $row = $this->actAsMember($owner, $tenant)->getJson("/orders/{$order->id}")->assertOk()->json('data');

        $this->assertSame(440000, $row['plan_cost']);
        $this->assertSame(135000, $row['profit']); // the profit is still by the plan
        // (2 × 1500 ₽ + 2 × 1000 ₽) × 1.1 = 5500 ₽ → margin (5750 − 5500) / 5750.
        $this->assertEqualsWithDelta(25000 / 575000, $row['current_margin'], 0.000001);
    }

    public function test_recalc_plan_rebuilds_the_plan_by_the_current_prices(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product, $material] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $material->update(['price' => 150000]);

        $this->actAsMember($owner, $tenant)
            ->postJson("/orders/{$order->id}/recalc-plan")
            ->assertOk()
            ->assertJsonPath('data.plan_cost', 550000)
            ->assertJsonPath('data.cost_basis', 'plan');

        $item = $order->items()->sole();

        $this->assertSame(550000, (int) $item->plan_cost);
        $this->assertSame(300000, (int) $item->plan_materials_cost);
        $this->assertSame(200000, (int) $item->plan_operations_cost);
        $this->assertSame(150000, (int) $item->plan_lines[0]['unit_price']);

        // Rule 1: the recalculation is written into the audit log.
        $audit = AuditLog::query()->where('action', 'order.plan_recalculated')->sole();

        $this->assertSame('order', $audit->entity);
        $this->assertSame($order->id, $audit->entity_id);
        $this->assertSame($owner->id, $audit->user_id);
    }

    public function test_recalc_plan_is_blocked_after_the_writeoff(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product, $material] = $this->createPricedProduct($tenant, stockQty: 5);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $this->writeoffOrder($owner, $tenant, $order);

        $this->actAsMember($owner, $tenant)
            ->postJson("/orders/{$order->id}/recalc-plan")
            ->assertStatus(422)
            ->assertJsonValidationErrors('plan');

        // The plan did not move.
        $this->assertSame(440000, (int) $order->items()->sole()->plan_cost);
    }

    public function test_recalc_plan_requires_orders_edit(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $executor = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));

        $this->actAsMember($executor, $tenant)
            ->postJson("/orders/{$order->id}/recalc-plan")
            ->assertForbidden();
    }

    /**
     * Criterion 12: the write-off records the fact — the materials by the
     * price of the moment (in the movements), the operations in
     * `order_cost_facts`; later price changes never rewrite it.
     */
    public function test_the_writeoff_records_the_fact_and_freezes_it(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product, $material] = $this->createPricedProduct($tenant, stockQty: 5);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        // The material got more expensive BEFORE the write-off: the fact goes
        // by the price of the moment of the write-off.
        $material->update(['price' => 150000]);

        $this->writeoffOrder($owner, $tenant, $order);

        $row = $this->actAsMember($owner, $tenant)->getJson("/orders/{$order->id}")->assertOk()->json('data');

        // The materials: 2 м × 1500 ₽ = 3000 ₽, the operations: 2 ч × 1000 ₽ = 2000 ₽.
        $this->assertSame('fact', $row['cost_basis']);
        $this->assertSame(500000, $row['fact_cost']);
        $this->assertSame(60000, $row['deviation']); // 5000 ₽ − 4400 ₽ of the frozen plan
        $this->assertSame(75000, $row['profit']);
        // The current margin is not shown after the write-off.
        $this->assertArrayNotHasKey('current_margin', $row);

        $fact = OrderCostFact::query()->sole();

        $this->assertSame('operation', $fact->line_type);
        $this->assertSame('Работа', $fact->name);
        $this->assertSame('ч', $fact->unit);
        $this->assertSame(2.0, (float) $fact->qty);
        $this->assertSame(100000, $fact->unit_price);
        $this->assertSame(200000, $fact->amount);
        $this->assertSame(OrderCostFact::SOURCE_WRITEOFF, $fact->source);
        $this->assertSame($owner->id, $fact->recorded_by);
        $this->assertSame($order->id, $fact->order_id);

        $movement = StockMovement::query()->where('reason', StockMovement::REASON_ORDER_WRITEOFF)->sole();

        $this->assertSame(150000, $movement->unit_cost); // the price of the moment

        // Criterion 12: the price changed after the write-off — the fact and
        // the profit do not move.
        $material->update(['price' => 300000]);

        $row = $this->actAsMember($owner, $tenant)->getJson("/orders/{$order->id}")->assertOk()->json('data');

        $this->assertSame(500000, $row['fact_cost']);
        $this->assertSame(75000, $row['profit']);
        $this->assertSame(1, OrderCostFact::query()->count());
    }

    public function test_the_writeoff_fires_once_even_without_materials(): void
    {
        // A product without material lines: no movements, only the fact rows.
        [$owner, $tenant] = $this->createWorkspace();
        $work = $this->workOperation($tenant);
        $product = Product::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Услуга', 'markup_percent' => 0]);
        $this->addOperationLine($product, $work->id, 3);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $this->writeoffOrder($owner, $tenant, $order);
        $this->writeoffOrder($owner, $tenant, $order); // the repeated transition

        $this->assertSame(1, OrderCostFact::query()->count());
        $this->assertSame(0, StockMovement::query()->count());
    }
}
