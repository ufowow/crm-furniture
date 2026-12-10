<?php

namespace Tests\Feature\Orders;

use App\Models\Task;
use App\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * Visibility of orders for the executor (spec criterion 11.5): only their own
 * orders and never the money of an order — the keys are absent from the JSON,
 * not null (spec §6.3).
 */
class OrderVisibilityTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    public function test_executor_sees_only_their_orders_without_prices(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $role = $this->roleByName($tenant, 'Исполнитель');
        $executor = $this->addMember($tenant, $role);
        $other = $this->addMember($tenant, $role);

        $ownOrder = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 2]], [
            'assignee_id' => $executor->id,
            'prepayment' => 100000,
        ]);
        $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]], ['assignee_id' => $other->id]);

        $row = $this->actAsMember($executor, $tenant)
            ->getJson('/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->json('data.0');

        $this->assertSame($ownOrder->id, $row['id']);
        $this->assertSame('Стол', $row['items'][0]['product_name']);
        $this->assertEquals(2.0, $row['items'][0]['qty']);

        foreach (['prepayment', 'total', 'balance_due', 'profit', 'margin', 'is_low_margin'] as $key) {
            $this->assertArrayNotHasKey($key, $row);
        }

        foreach (['unit_price', 'plan_cost'] as $key) {
            $this->assertArrayNotHasKey($key, $row['items'][0]);
        }
    }

    public function test_executor_sees_their_order_by_direct_link_but_not_a_foreign_one(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $role = $this->roleByName($tenant, 'Исполнитель');
        $executor = $this->addMember($tenant, $role);
        $other = $this->addMember($tenant, $role);

        $ownOrder = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]], ['assignee_id' => $executor->id]);
        $foreignOrder = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]], ['assignee_id' => $other->id]);

        $row = $this->actAsMember($executor, $tenant)
            ->getJson("/orders/{$ownOrder->id}")
            ->assertOk()
            ->json('data');

        $this->assertArrayNotHasKey('total', $row);
        $this->assertArrayNotHasKey('prepayment', $row);

        $this->actAsMember($executor, $tenant)->getJson("/orders/{$foreignOrder->id}")->assertForbidden();
    }

    public function test_executor_changes_the_status_of_their_own_order(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product, $material] = $this->createPricedProduct($tenant, stockQty: 5);
        $executor = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));
        $ownOrder = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]], ['assignee_id' => $executor->id]);
        $other = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));
        $foreignOrder = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]], ['assignee_id' => $other->id]);

        $inProgress = $tenant->orderStatuses()->where('key', 'in_progress')->firstOrFail();

        $this->actAsMember($executor, $tenant)
            ->postJson("/orders/{$ownOrder->id}/status", ['status_id' => $inProgress->id])
            ->assertOk();

        $this->assertSame(3.0, (float) $material->fresh()->stock_qty);

        $this->actAsMember($executor, $tenant)
            ->postJson("/orders/{$foreignOrder->id}/status", ['status_id' => $inProgress->id])
            ->assertForbidden();
    }

    public function test_manager_sees_every_order_with_prices_but_without_costs(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $manager = $this->addMember($tenant, $this->roleByName($tenant, 'Менеджер'));
        $executor = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));

        $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]], ['assignee_id' => $executor->id]);

        $data = $this->actAsMember($manager, $tenant)->getJson('/orders')->assertOk()->assertJsonCount(2, 'data')->json('data');

        foreach ($data as $row) {
            $this->assertSame(575000, $row['items'][0]['unit_price']);
            $this->assertSame(575000, $row['total']);
            $this->assertArrayHasKey('prepayment', $row);
            $this->assertArrayHasKey('balance_due', $row);
            $this->assertArrayNotHasKey('plan_cost', $row['items'][0]);
            $this->assertArrayNotHasKey('profit', $row);
            $this->assertArrayNotHasKey('margin', $row);
        }
    }

    public function test_owner_sees_costs_and_profit(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $row = $this->actAsMember($owner, $tenant)->getJson("/orders/{$order->id}")->assertOk()->json('data');

        $this->assertSame(440000, $row['items'][0]['plan_cost']);
        $this->assertSame(440000, $row['plan_cost']);
        $this->assertSame('plan', $row['cost_basis']);
        $this->assertArrayNotHasKey('fact_cost', $row);
        $this->assertArrayNotHasKey('deviation', $row);
        $this->assertSame(135000, $row['profit']);
        $this->assertFalse($row['is_low_margin']);
        $this->assertArrayHasKey('margin', $row);
        $this->assertArrayHasKey('current_margin', $row);
    }

    public function test_take_without_tasks_take_is_forbidden(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        // A role with the visibility but without the right to take.
        $role = app(RoleService::class)->create($tenant, 'Наблюдатель', ['tasks.view' => 'own', 'orders.view' => 'own']);
        $observer = $this->addMember($tenant, $role);

        $task = $this->actAsMember($owner, $tenant)
            ->postJson('/tasks', ['order_id' => $order->id, 'title' => 'Проверить'])
            ->assertCreated()
            ->json('data.id');

        $this->actAsMember($observer, $tenant)->postJson("/tasks/{$task}/take")->assertForbidden();

        $this->assertSame('todo', Task::query()->sole()->status);
    }
}
