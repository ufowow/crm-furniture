<?php

namespace Tests\Feature\Orders;

use App\Models\AuditLog;
use App\Models\OrderStatus;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * The write-off trigger and the audit of status changes (spec §5 rules 2, 7,
 * criterion 11.4).
 */
class OrderStatusFlowTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    private function statusOf(string $key, Tenant $tenant): OrderStatus
    {
        return $tenant->orderStatuses()->where('key', $key)->firstOrFail();
    }

    public function test_transition_to_in_progress_writes_off_materials_by_the_composition(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product, $material] = $this->createPricedProduct($tenant, stockQty: 5);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 2]]);

        $response = $this->actAsMember($owner, $tenant)
            ->postJson("/orders/{$order->id}/status", ['status_id' => $this->statusOf('in_progress', $tenant)->id])
            ->assertOk()
            ->assertJsonPath('data.status.key', 'in_progress')
            ->assertJsonPath('warnings', []);

        $this->assertSame(1.0, (float) $material->fresh()->stock_qty);

        $movement = $material->movements()->sole();

        $this->assertSame(StockMovement::REASON_ORDER_WRITEOFF, $movement->reason);
        $this->assertSame(-4.0, (float) $movement->qty);
        $this->assertSame($order->id, $movement->order_id);
        $this->assertSame($owner->id, $movement->created_by);
    }

    public function test_shortage_is_written_off_to_zero_with_a_warning_and_does_not_block(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product, $material] = $this->createPricedProduct($tenant, stockQty: 1);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 2]]);

        $response = $this->actAsMember($owner, $tenant)
            ->postJson("/orders/{$order->id}/status", ['status_id' => $this->statusOf('in_progress', $tenant)->id])
            ->assertOk();

        $this->assertSame(['Материал «Труба 40×40»: не хватило 3 м'], $response->json('warnings'));
        $this->assertSame(0.0, (float) $material->fresh()->stock_qty);
        $this->assertSame('in_progress', $order->fresh()->status->key);

        // The movement records the quantity actually written off.
        $this->assertSame(-1.0, (float) $material->movements()->sole()->qty);
    }

    public function test_the_writeoff_trigger_fires_once_per_order(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product, $material] = $this->createPricedProduct($tenant, stockQty: 5);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 2]]);

        $this->actAsMember($owner, $tenant)
            ->postJson("/orders/{$order->id}/status", ['status_id' => $this->statusOf('in_progress', $tenant)->id])
            ->assertOk();

        $this->actAsMember($owner, $tenant)
            ->postJson("/orders/{$order->id}/status", ['status_id' => $this->statusOf('ready', $tenant)->id])
            ->assertOk()
            ->assertJsonPath('warnings', []);

        // Back to the status with the trigger: no second write-off.
        $this->actAsMember($owner, $tenant)
            ->postJson("/orders/{$order->id}/status", ['status_id' => $this->statusOf('in_progress', $tenant)->id])
            ->assertOk()
            ->assertJsonPath('warnings', []);

        $this->assertSame(1.0, (float) $material->fresh()->stock_qty);
        $this->assertSame(1, $material->movements()->count());
    }

    public function test_transition_without_the_trigger_does_not_write_off(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product, $material] = $this->createPricedProduct($tenant, stockQty: 5);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 2]]);

        $this->actAsMember($owner, $tenant)
            ->postJson("/orders/{$order->id}/status", ['status_id' => $this->statusOf('ready', $tenant)->id])
            ->assertOk();

        $this->assertSame(5.0, (float) $material->fresh()->stock_qty);
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_status_changes_are_audited(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        $this->actAsMember($owner, $tenant)
            ->postJson("/orders/{$order->id}/status", ['status_id' => $this->statusOf('in_progress', $tenant)->id])
            ->assertOk();

        $audit = AuditLog::query()->where('action', 'order.status_changed')->sole();

        $this->assertSame('order', $audit->entity);
        $this->assertSame($order->id, $audit->entity_id);
        $this->assertSame('Новый', $audit->diff['status']['old']);
        $this->assertSame('В работе', $audit->diff['status']['new']);
    }

    public function test_status_of_a_transition_must_belong_to_the_workspace(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        [, $otherTenant] = $this->createWorkspace();

        $foreignStatus = OrderStatus::query()->withoutGlobalScopes()
            ->where('tenant_id', $otherTenant->id)->firstOrFail();

        $this->actAsMember($owner, $tenant)
            ->postJson("/orders/{$order->id}/status", ['status_id' => $foreignStatus->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status_id');

        $this->assertSame('Новый', $order->fresh()->status->name);
    }

    public function test_low_materials_summary_shows_the_shortage_after_the_writeoff(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product, $material] = $this->createPricedProduct($tenant, stockQty: 1);
        $material->update(['min_stock_qty' => 2]);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 2]]);

        $this->actAsMember($owner, $tenant)
            ->postJson("/orders/{$order->id}/status", ['status_id' => $this->statusOf('in_progress', $tenant)->id])
            ->assertOk();

        // The warning about the shortage appears in the stock summary (spec §5 rule 3).
        $low = app(StockService::class)->lowMaterials($tenant);

        $this->assertSame([$material->id], $low->pluck('id')->all());
        $this->assertSame(0.0, (float) $material->fresh()->stock_qty);
    }
}
