<?php

namespace Tests\Feature\Catalog;

use App\Models\Material;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * Financial fields leave the server only with the matching rights (spec §6.3,
 * criterion 11.5): missing keys in JSON, not nulls.
 */
class FinanceFieldsTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    private const COST_KEYS = ['materials_cost', 'operations_cost', 'cost'];

    private const PROFIT_KEYS = ['profit', 'margin'];

    public function test_member_without_financial_rights_gets_only_the_price(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $member = $this->memberWithRole($tenant, ['products.view' => 'all']);
        $product = $this->productWithComposition($tenant);

        $item = $this->actAsMember($member, $tenant)->getJson('/products')->assertOk()->json('data.0');

        $this->assertSame(575000, $item['price']);
        foreach ([...self::COST_KEYS, ...self::PROFIT_KEYS] as $key) {
            $this->assertArrayNotHasKey($key, $item);
        }

        // Purchase prices are hidden in the composition as well.
        $this->assertArrayNotHasKey('price', $item['materials'][0]);
        $this->assertArrayNotHasKey('cost', $item['materials'][0]);
    }

    public function test_products_view_cost_reveals_costs_but_not_profit(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $member = $this->memberWithRole($tenant, ['products.view' => 'all', 'products.view_cost' => 'all']);
        $product = $this->productWithComposition($tenant);

        $item = $this->actAsMember($member, $tenant)->getJson('/products')->assertOk()->json('data.0');

        foreach (self::COST_KEYS as $key) {
            $this->assertArrayHasKey($key, $item);
        }
        foreach (self::PROFIT_KEYS as $key) {
            $this->assertArrayNotHasKey($key, $item);
        }

        $this->assertSame(200000, $item['materials_cost']);
        $this->assertSame(200000, $item['operations_cost']);
        $this->assertSame(440000, $item['cost']);
        $this->assertSame(100000, $item['materials'][0]['price']);
        $this->assertSame(200000, $item['materials'][0]['cost']);
    }

    public function test_finance_view_profit_reveals_profit_without_costs(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $member = $this->memberWithRole($tenant, ['products.view' => 'all', 'finance.view_profit' => 'all']);
        $product = $this->productWithComposition($tenant);

        $item = $this->actAsMember($member, $tenant)->getJson('/products')->assertOk()->json('data.0');

        foreach (self::PROFIT_KEYS as $key) {
            $this->assertArrayHasKey($key, $item);
        }
        foreach (self::COST_KEYS as $key) {
            $this->assertArrayNotHasKey($key, $item);
        }
    }

    public function test_owner_sees_all_financial_fields(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $product = $this->productWithComposition($tenant);

        $item = $this->actAsMember($owner, $tenant)->getJson('/products')->assertOk()->json('data.0');

        foreach ([...self::COST_KEYS, ...self::PROFIT_KEYS] as $key) {
            $this->assertArrayHasKey($key, $item);
        }
        $this->assertSame(135000, $item['profit']);
        $this->assertEqualsWithDelta(135000 / 575000, $item['margin'], 0.000001);
    }

    public function test_purchase_prices_of_materials_are_hidden_without_the_right(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $member = $this->memberWithRole($tenant, ['stock.view' => 'all', 'stock.edit' => 'all']);
        $material = Material::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Труба 40',
            'price' => 25000,
            'stock_qty' => 1,
            'min_stock_qty' => 5,
        ]);

        $item = $this->actAsMember($member, $tenant)->getJson('/materials')->assertOk()->json('data.0');

        $this->assertArrayNotHasKey('price', $item);
        $this->assertTrue($item['is_low']);

        $stock = $this->actAsMember($member, $tenant)->getJson('/stock')->assertOk();

        $this->assertArrayNotHasKey('price', $stock->json('data.0'));
        $this->assertArrayNotHasKey('price', $stock->json('low.0'));
        $this->assertSame([$material->id], array_column($stock->json('low'), 'id'));

        // The same list for the owner carries purchase prices.
        $stock = $this->actAsMember($owner, $tenant)->getJson('/stock')->assertOk();

        $this->assertSame(25000, $stock->json('data.0.price'));
    }

    public function test_products_view_cost_reveals_purchase_prices_on_materials(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $member = $this->memberWithRole($tenant, ['stock.view' => 'all', 'products.view_cost' => 'all']);
        Material::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Труба 40', 'price' => 25000]);

        $item = $this->actAsMember($member, $tenant)->getJson('/materials')->assertOk()->json('data.0');

        $this->assertSame(25000, $item['price']);
    }

    public function test_recalculation_for_a_member_without_financial_rights_returns_only_price(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $member = $this->memberWithRole($tenant, ['products.view' => 'all']);
        $product = $this->productWithComposition($tenant);

        $data = $this->actAsMember($member, $tenant)
            ->postJson('/products/calculate', ['product_id' => $product->id, 'markup' => 50])
            ->assertOk()
            ->json('data');

        $this->assertSame(660000, $data['price']);
        foreach ([...self::COST_KEYS, ...self::PROFIT_KEYS] as $key) {
            $this->assertArrayNotHasKey($key, $data);
        }

        // The same recalculation for the owner shows profit and margin.
        $data = $this->actAsMember($owner, $tenant)
            ->postJson('/products/calculate', ['product_id' => $product->id, 'markup' => 50])
            ->assertOk()
            ->json('data');

        $this->assertSame(660000, $data['price']);
        $this->assertSame(220000, $data['profit']);
        $this->assertEqualsWithDelta(220000 / 660000, $data['margin'], 0.000001);
    }

    /**
     * materials = 2 × 1000 ₽ = 2000 ₽, operations = «Работа» 2 ч × 1000 ₽,
     * cost = 4400 ₽, price with 30 % markup = 5750 ₽ (rounded up to 50 ₽).
     */
    private function productWithComposition(Tenant $tenant): Product
    {
        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'price' => 100000]);
        $product = Product::factory()->create([
            'tenant_id' => $tenant->id,
            'markup_percent' => 30,
        ]);
        $this->addMaterialLine($product, $material->id, 2);
        $this->addWorkLine($product, $tenant, 2);

        return $product;
    }

    /**
     * @param  array<string, string>  $permissions
     */
    private function memberWithRole(Tenant $tenant, array $permissions): User
    {
        $role = app(RoleService::class)->create($tenant, 'Роль '.fake()->unique()->word(), $permissions);

        return $this->addMember($tenant, $role);
    }
}
