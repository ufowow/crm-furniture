<?php

namespace Tests\Feature\Orders;

use App\Models\Order;
use App\Models\Product;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * Margin of an order by the frozen costs and the low margin highlight
 * (spec §5 rule 4, threshold 20 %).
 */
class OrderMarginTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    private OrderService $orders;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orders = app(OrderService::class);
    }

    public function test_margin_is_counted_by_cost_snapshots(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product, $material] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        // total 575000, cost 440000 → profit 135000, margin ≈ 23.5 %.
        $this->assertSame(135000, $this->orders->profit($order));
        $this->assertEqualsWithDelta(0.2348, $this->orders->margin($order), 0.0001);
        $this->assertFalse($this->orders->isLowMargin($order));
    }

    public function test_margin_below_the_threshold_is_low(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [, $material] = $this->createPricedProduct($tenant);
        $cheap = Product::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Стол по себестоимости',
            'labor_hours' => 2,
            'markup_percent' => 0, // price = cost → margin 0 %
        ]);
        $cheap->materials()->attach($material->id, ['qty' => 2]);

        $order = $this->createOrder($owner, $tenant, [['product_id' => $cheap->id, 'qty' => 1]]);

        $this->assertTrue($this->orders->isLowMargin($order));
        $this->assertEqualsWithDelta(0.0, $this->orders->margin($order), 0.0001);
    }

    public function test_low_margin_is_shown_in_the_json_for_the_owner(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product, $material] = $this->createPricedProduct($tenant);
        $cheap = Product::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Стол по себестоимости',
            'labor_hours' => 2,
            'markup_percent' => 0,
        ]);
        $cheap->materials()->attach($material->id, ['qty' => 2]);

        $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $lowOrder = $this->createOrder($owner, $tenant, [['product_id' => $cheap->id, 'qty' => 1]]);

        $data = $this->actAsMember($owner, $tenant)->getJson('/orders')->assertOk()->json('data');

        $byNumber = collect($data)->keyBy('number');

        $this->assertFalse((bool) $byNumber['000001']['is_low_margin']);
        $this->assertTrue((bool) $byNumber[$lowOrder->number]['is_low_margin']);
        $this->assertArrayHasKey('cost_snapshot', $byNumber[$lowOrder->number]['items'][0]);
    }

    public function test_order_without_items_has_no_margin(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $this->setTenantContext($owner, $tenant);

        $order = Order::create([
            'tenant_id' => $tenant->id,
            'number' => '000001',
            'status_id' => $tenant->orderStatuses()->firstOrFail()->id,
        ]);

        $this->assertSame(0, $this->orders->total($order));
        $this->assertNull($this->orders->margin($order));
        $this->assertFalse($this->orders->isLowMargin($order));
    }

    public function test_threshold_from_the_settings_is_respected(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product, $material] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);

        // Margin ≈ 23.5 % becomes low with a 30 % threshold.
        $tenant->update(['settings' => ['low_margin_threshold_percent' => 30]]);

        $this->assertTrue($this->orders->isLowMargin($order->fresh()));
    }
}
