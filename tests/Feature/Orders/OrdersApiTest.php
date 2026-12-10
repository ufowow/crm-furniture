<?php

namespace Tests\Feature\Orders;

use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use App\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * Creation, numbering, frozen costs and totals of orders (spec §5 rules 1, 6,
 * criterion 11.4).
 */
class OrdersApiTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    public function test_order_is_created_with_a_number_and_frozen_costs(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product, $material] = $this->createPricedProduct($tenant);

        $response = $this->actAsMember($owner, $tenant)
            ->postJson('/orders', [
                'client_id' => Client::factory()->create(['tenant_id' => $tenant->id])->id,
                'items' => [['product_id' => $product->id, 'qty' => 2]],
                'prepayment' => 200000,
                'due_date' => '2026-12-20',
                'note' => 'срочно',
            ])
            ->assertCreated()
            ->assertJsonPath('data.number', '000001')
            ->assertJsonPath('data.status.name', 'Новый')
            ->assertJsonPath('data.items.0.unit_price', 575000)
            ->assertJsonPath('data.items.0.plan_cost', 440000)
            ->assertJsonPath('data.cost_basis', 'plan')
            ->assertJsonPath('data.plan_cost', 880000)
            ->assertJsonPath('data.total', 1150000)
            ->assertJsonPath('data.balance_due', 950000)
            ->assertJsonPath('data.prepayment', 200000);

        $order = Order::query()->where('tenant_id', $tenant->id)->sole();

        $this->assertSame($owner->id, $order->created_by);
        $this->assertSame('2026-12-20', $order->due_date->toDateString());

        // Rule 1: later price changes never rewrite an existing order.
        $material->update(['price' => 500000]);

        $this->actAsMember($owner, $tenant)
            ->getJson("/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.items.0.plan_cost', 440000)
            ->assertJsonPath('data.items.0.unit_price', 575000)
            ->assertJsonPath('data.total', 1150000);
    }

    public function test_numbers_are_sequential_within_the_workspace(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);

        $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $second = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $this->assertSame('000002', $second->number);
    }

    public function test_a_client_and_at_least_one_item_are_required(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->postJson('/orders', ['items' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['client_id', 'items']);
    }

    public function test_prepayment_due_date_note_and_assignee_are_updated(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $executor = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $this->actAsMember($owner, $tenant)
            ->patchJson("/orders/{$order->id}", [
                'prepayment' => 100000,
                'due_date' => '2026-12-25',
                'note' => 'вызов замерщика',
                'assignee_id' => $executor->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.prepayment', 100000)
            ->assertJsonPath('data.due_date', '2026-12-25')
            ->assertJsonPath('data.assignee_id', $executor->id)
            ->assertJsonPath('data.balance_due', 475000);

        $this->assertSame('вызов замерщика', $order->fresh()->note);

        $this->assertSame('order.updated', AuditLog::query()->where('entity', 'order')->latest('id')->first()->action);
    }

    public function test_deleting_an_order_is_soft_and_audited(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $this->actAsMember($owner, $tenant)->deleteJson("/orders/{$order->id}")->assertOk();

        $this->assertSoftDeleted($order);

        $audit = AuditLog::query()->where('action', 'order.deleted')->sole();
        $this->assertSame('order', $audit->entity);
        $this->assertSame($order->id, $audit->entity_id);
    }

    public function test_order_creation_is_audited(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $audit = AuditLog::query()->where('action', 'order.created')->sole();

        $this->assertSame('order', $audit->entity);
        $this->assertSame($order->id, $audit->entity_id);
        $this->assertSame($owner->id, $audit->user_id);
        $this->assertSame('000001', $audit->diff['number']);
    }

    public function test_member_without_orders_create_cannot_create_orders(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $executor = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));

        $this->actAsMember($executor, $tenant)
            ->postJson('/orders', [
                'client_id' => Client::factory()->create(['tenant_id' => $tenant->id])->id,
                'items' => [['product_id' => $product->id, 'qty' => 1]],
            ])
            ->assertForbidden();

        $this->assertSame(0, Order::query()->count());
    }

    public function test_orders_without_orders_view_are_rejected(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $storekeeper = $this->addMember($tenant, app(RoleService::class)->create($tenant, 'Настройщик', ['products.view' => 'all']));

        $this->actAsMember($storekeeper, $tenant)->getJson('/orders')->assertForbidden();
    }

    public function test_status_and_due_filters_work(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]], ['due_date' => '2026-12-01']);

        $inProgress = $tenant->orderStatuses()->where('key', 'in_progress')->firstOrFail();

        $this->actAsMember($owner, $tenant)
            ->getJson('/orders?status=in_progress')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actAsMember($owner, $tenant)->postJson("/orders/{$order->id}/status", ['status_id' => $inProgress->id])->assertOk();

        $this->actAsMember($owner, $tenant)
            ->getJson('/orders?status=in_progress')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // The due filter takes «overdue» or a date (inclusive).
        $this->actAsMember($owner, $tenant)
            ->getJson('/orders?due=overdue')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actAsMember($owner, $tenant)
            ->getJson('/orders?due=2026-11-30')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actAsMember($owner, $tenant)->getJson('/orders?due=неведомо')->assertStatus(422);
    }

    public function test_foreign_user_of_the_workspace_is_isolated(): void
    {
        [$ownerA, $tenantA] = $this->createWorkspace();
        [$ownerB, $tenantB] = $this->createWorkspace();

        [$productA] = $this->createPricedProduct($tenantA);
        $orderA = $this->createOrder($ownerA, $tenantA, [['product_id' => $productA->id, 'qty' => 1]]);
        $statusB = OrderStatus::query()->withoutGlobalScopes()
            ->where('tenant_id', $tenantB->id)->firstOrFail();

        $this->actAsMember($ownerB, $tenantB)->getJson('/orders')->assertOk()->assertJsonCount(0, 'data');
        $this->actAsMember($ownerB, $tenantB)->getJson("/orders/{$orderA->id}")->assertNotFound();
        $this->actAsMember($ownerB, $tenantB)
            ->patchJson("/orders/{$orderA->id}", ['prepayment' => 1])
            ->assertNotFound();
        $this->actAsMember($ownerB, $tenantB)
            ->postJson("/orders/{$orderA->id}/status", ['status_id' => $statusB->id])
            ->assertNotFound();
        $this->actAsMember($ownerB, $tenantB)->deleteJson("/orders/{$orderA->id}")->assertNotFound();

        // Back to the workspace A context: the order is untouched.
        $this->setTenantContext($ownerA, $tenantA);

        $this->assertSame('Новый', $orderA->fresh()->status->name);
    }

    public function test_users_are_not_a_valid_assignee_without_membership(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $stranger = User::factory()->create();

        $this->actAsMember($owner, $tenant)
            ->postJson('/orders', [
                'client_id' => Client::factory()->create(['tenant_id' => $tenant->id])->id,
                'items' => [['product_id' => $product->id, 'qty' => 1]],
                'assignee_id' => $stranger->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('assignee_id');
    }
}
