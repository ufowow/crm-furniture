<?php

namespace Tests\Feature\Orders;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderCostFact;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * The manual correction of the fact (addendum №1 §2.3, criterion 13 of the
 * spec §5): the quantity or the price of a fact row is corrected with
 * `orders.edit_fact`, the amount and the profit follow, the audit keeps the
 * author.
 */
class FactEditTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    /**
     * The workspace with a written-off order: the plan is 4400 ₽ (2 м × 1000 ₽
     * + 2 ч × 1000 ₽ with the overhead), the fact is 4000 ₽, the profit is
     * 1750 ₽.
     *
     * @return array{0: User, 1: Tenant, 2: Order, 3: OrderCostFact}
     */
    protected function writtenOff(): array
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant, stockQty: 5);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $this->writeoffOrder($owner, $tenant, $order);

        return [$owner, $tenant, $order, OrderCostFact::query()->sole()];
    }

    public function test_the_fact_correction_recalcs_the_profit_and_is_audited(): void
    {
        [$owner, $tenant, $order, $fact] = $this->writtenOff();

        // Really 6 hours instead of 2: the fact row follows, the order too.
        $this->actAsMember($owner, $tenant)
            ->patchJson("/orders/{$order->id}/facts/{$fact->id}", ['qty' => 6])
            ->assertOk()
            ->assertJsonPath('data.qty', 6)
            ->assertJsonPath('data.unit_price', 100000)
            ->assertJsonPath('data.amount', 600000);

        $this->assertSame(600000, (int) $fact->fresh()->amount);
        $this->assertSame(OrderCostFact::SOURCE_WRITEOFF, $fact->fresh()->source);

        $row = $this->actAsMember($owner, $tenant)->getJson("/orders/{$order->id}")->assertOk()->json('data');

        // The fact: 6000 ₽ of the operations + 2000 ₽ of the materials.
        $this->assertSame(800000, $row['fact_cost']);
        $this->assertSame(360000, $row['deviation']); // 8000 ₽ − 4400 ₽ of the plan
        $this->assertSame(-225000, $row['profit']); // 5750 ₽ − 8000 ₽

        // Criterion 13: the audit entry with the author and the diff.
        $audit = AuditLog::query()->where('action', 'order.fact_updated')->sole();

        $this->assertSame('order', $audit->entity);
        $this->assertSame($order->id, $audit->entity_id);
        $this->assertSame($owner->id, $audit->user_id);
        $this->assertEquals(2.0, $audit->diff['fact']['qty']['old']);
        $this->assertEquals(6.0, $audit->diff['fact']['qty']['new']);
        $this->assertSame(200000, $audit->diff['fact']['amount']['old']);
        $this->assertSame(600000, $audit->diff['fact']['amount']['new']);
    }

    public function test_the_unit_price_can_be_corrected_too(): void
    {
        [$owner, $tenant, $order, $fact] = $this->writtenOff();

        $this->actAsMember($owner, $tenant)
            ->patchJson("/orders/{$order->id}/facts/{$fact->id}", ['qty' => 2, 'unit_price' => 120000])
            ->assertOk()
            ->assertJsonPath('data.amount', 240000);

        $row = $this->actAsMember($owner, $tenant)->getJson("/orders/{$order->id}")->assertOk()->json('data');

        // The fact: 2400 ₽ of the operations + 2000 ₽ of the materials = 4400 ₽.
        $this->assertSame(440000, $row['fact_cost']);
        $this->assertSame(135000, $row['profit']);
    }

    public function test_the_correction_requires_orders_edit_fact(): void
    {
        [$owner, $tenant, $order, $fact] = $this->writtenOff();
        $executor = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));
        $manager = $this->addMember($tenant, $this->roleByName($tenant, 'Менеджер'));

        // The right is not granted to anybody of the presets — only to the
        // owner and the custom roles (the assumption of the stage).
        foreach ([$executor, $manager] as $member) {
            $this->actAsMember($member, $tenant)
                ->patchJson("/orders/{$order->id}/facts/{$fact->id}", ['qty' => 6])
                ->assertForbidden();
        }

        $this->assertSame(200000, (int) $fact->fresh()->amount);
    }

    public function test_a_custom_role_with_the_right_corrects_the_fact(): void
    {
        [$owner, $tenant, $order, $fact] = $this->writtenOff();
        $accountant = $this->memberWithRole($tenant, [
            'orders.view' => 'all',
            'orders.edit_fact' => 'all',
        ]);

        $this->actAsMember($accountant, $tenant)
            ->patchJson("/orders/{$order->id}/facts/{$fact->id}", ['qty' => 4])
            ->assertOk()
            ->assertJsonPath('data.amount', 400000);

        $audit = AuditLog::query()->where('action', 'order.fact_updated')->sole();

        $this->assertSame($accountant->id, $audit->user_id);
    }

    public function test_the_fact_of_another_order_is_not_reachable(): void
    {
        [$owner, $tenant, $order, $fact] = $this->writtenOff();
        [$otherOwner, $otherTenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($otherTenant, stockQty: 5);
        $otherOrder = $this->createOrder($otherOwner, $otherTenant, [['product_id' => $product->id, 'qty' => 1]]);

        // The fact of the order of another workspace through its own route.
        $this->actAsMember($otherOwner, $otherTenant)
            ->patchJson("/orders/{$otherOrder->id}/facts/{$fact->id}", ['qty' => 9])
            ->assertNotFound();

        // A foreign order in the own workspace.
        $this->actAsMember($owner, $tenant)
            ->patchJson("/orders/{$otherOrder->id}/facts/{$fact->id}", ['qty' => 9])
            ->assertNotFound();

        $this->assertSame(200000, (int) $fact->fresh()->amount);
    }

    public function test_the_quantities_are_validated(): void
    {
        [$owner, $tenant, $order, $fact] = $this->writtenOff();

        $this->actAsMember($owner, $tenant)
            ->patchJson("/orders/{$order->id}/facts/{$fact->id}", ['qty' => 0])
            ->assertStatus(422)
            ->assertJsonValidationErrors('qty');

        $this->actAsMember($owner, $tenant)
            ->patchJson("/orders/{$order->id}/facts/{$fact->id}", ['qty' => 2, 'unit_price' => -5])
            ->assertStatus(422)
            ->assertJsonValidationErrors('unit_price');
    }
}
