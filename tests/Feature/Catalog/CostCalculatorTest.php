<?php

namespace Tests\Feature\Catalog;

use App\Models\Material;
use App\Models\Operation;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CostCalculator;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

class CostCalculatorTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    private CostCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->calculator = app(CostCalculator::class);
    }

    public function test_formulas_of_spec_section_5_on_fixed_data(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $this->setContext($user, $tenant);

        // materials = 2 × 1000 ₽ + 1.5 × 250 ₽ = 2375 ₽; operations = «Работа» 2 ч × 1000 ₽ = 2000 ₽
        $product = $this->product($tenant, ['markup_percent' => 30], [
            [100000, 2.0],
            [25000, 1.5],
        ], [
            ['work' => 2.0],
        ]);

        $calculation = $this->calculator->calculate($product);

        // cost = (2375 + 2000) × 1.1 = 4812.50 ₽; price = 6256.25 ₽ → up to 6300 ₽
        $this->assertSame(237500, $calculation['materials']);
        $this->assertSame(200000, $calculation['operations']);
        $this->assertSame(481250, $calculation['cost']);
        $this->assertSame(630000, $calculation['price']);
        $this->assertSame(148750, $calculation['profit']);
        $this->assertEqualsWithDelta(148750 / 630000, $calculation['margin'], 0.000001);
    }

    public function test_operations_other_than_work_are_counted(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $this->setContext($user, $tenant);

        // Лазерная резка (подрядчик): 340 см × 150 ₽ = 51000 ₽; materials = 1000 ₽.
        $product = $this->product($tenant, ['markup_percent' => 30], [
            [100000, 1.0],
        ], [
            ['price' => 15000, 'qty' => 3.4],
        ]);

        $calculation = $this->calculator->calculate($product);

        // cost = (1000 + 510) ₽ × 1.1 = 1661 ₽; × 1.3 = 2159.30 ₽ → up to 2200 ₽
        $this->assertSame(100000, $calculation['materials']);
        $this->assertSame(51000, $calculation['operations']);
        $this->assertSame(166100, $calculation['cost']);
        $this->assertSame(220000, $calculation['price']);
    }

    public function test_price_rounds_up_to_the_rounding_step(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $this->setContext($user, $tenant);

        // cost = 1000 ₽ × 1.1 = 1100 ₽; × 1.3 = 1430 ₽ → rounded up to 1450 ₽
        $product = $this->product($tenant, ['markup_percent' => 30], [
            [100000, 1.0],
        ]);

        $calculation = $this->calculator->calculate($product);

        $this->assertSame(110000, $calculation['cost']);
        $this->assertSame(145000, $calculation['price']);
        $this->assertSame(35000, $calculation['profit']);
    }

    public function test_fixed_price_ignores_the_markup(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $this->setContext($user, $tenant);

        // The sale price is set by hand (spec §4.2): the cost is 1100 ₽,
        // the price stays 2000 ₽ no matter the markup.
        $product = $this->product($tenant, ['markup_percent' => 30], [
            [100000, 1.0],
        ], [], ['price_mode' => 'fixed', 'fixed_price' => 200000]);

        $calculation = $this->calculator->calculate($product, markupOverride: 80);

        $this->assertSame(110000, $calculation['cost']);
        $this->assertSame(200000, $calculation['price']);
        $this->assertSame(90000, $calculation['profit']);
    }

    public function test_default_markup_comes_from_workspace_settings(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $tenant->update(['settings' => ['default_markup_percent' => 25, 'rounding_step' => 10000]]);
        $this->setContext($user, $tenant);

        // A product without its own markup uses default_markup_percent.
        $product = $this->product($tenant, ['markup_percent' => null], [
            [100000, 1.0],
        ]);

        // cost = 1100 ₽; × 1.25 = 1375 ₽ → up to 1380 ₽
        $calculation = $this->calculator->calculate($product);

        $this->assertSame(110000, $calculation['cost']);
        $this->assertSame(140000, $calculation['price']);
    }

    public function test_markup_override_recalculates_without_saving(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $this->setContext($user, $tenant);

        $product = $this->product($tenant, ['markup_percent' => 30], [
            [100000, 1.0],
        ]);

        $calculation = $this->calculator->calculate($product, markupOverride: 0);

        $this->assertSame(110000, $calculation['price']);
        $this->assertSame(0, $calculation['profit']);
        $this->assertSame(0.0, $calculation['margin']);
        $this->assertSame(30.0, (float) $product->fresh()->markup_percent);
    }

    public function test_margin_is_null_when_price_is_zero(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $this->setContext($user, $tenant);

        $product = $this->product($tenant, ['markup_percent' => 0], []);

        $calculation = $this->calculator->calculate($product);

        $this->assertSame(0, $calculation['price']);
        $this->assertNull($calculation['margin']);
    }

    public function test_workspace_settings_are_applied_to_the_formula(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $tenant->update(['settings' => [
            'hourly_rate' => 50000,
            'overhead_percent' => 0,
            'rounding_step' => 10000,
            'default_markup_percent' => 25,
        ]]);
        $this->setContext($user, $tenant);

        // «Работа» is priced by the hourly rate at the moment of its creation.
        $product = $this->product($tenant, ['markup_percent' => null], [
            [40000, 1.0],
        ], [
            ['work' => 2.0],
        ]);

        // materials = 400 ₽; operations = 2 × 500 ₽; cost = 1400 ₽; × 1.25 = 1750 ₽ → up to 1800 ₽
        $calculation = $this->calculator->calculate($product);

        $this->assertSame(40000, $calculation['materials']);
        $this->assertSame(100000, $calculation['operations']);
        $this->assertSame(140000, $calculation['cost']);
        $this->assertSame(180000, $calculation['price']);
        $this->assertSame(40000, $calculation['profit']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array{0: int, 1: float}>  $materials  [price kopecks, qty]
     * @param  list<array{work?: float, price?: int, qty?: float}>  $operations
     *                                                                           «Работа» by hours (`work`) or an arbitrary operation (`price` + `qty`)
     * @param  array<string, mixed>  $extra
     */
    private function product(Tenant $tenant, array $attributes, array $materials = [], array $operations = [], array $extra = []): Product
    {
        $product = Product::factory()->create(['tenant_id' => $tenant->id] + $extra + $attributes);

        foreach ($materials as [$price, $qty]) {
            $material = Material::factory()->create(['tenant_id' => $tenant->id, 'price' => $price]);
            $this->addMaterialLine($product, $material->id, $qty);
        }

        foreach ($operations as $operation) {
            if (array_key_exists('work', $operation)) {
                $this->addWorkLine($product, $tenant, $operation['work'], $this->position($product));

                continue;
            }

            $reference = Operation::factory()->create(['tenant_id' => $tenant->id, 'price' => $operation['price']]);
            $this->addOperationLine($product, $reference->id, $operation['qty'], $this->position($product));
        }

        return $product->load(['lines.material', 'lines.operation']);
    }

    private function position(Product $product): int
    {
        return (int) $product->lines()->max('position') + 1;
    }

    private function setContext(User $user, Tenant $tenant): void
    {
        app(TenantContext::class)->setMembership(
            $user->memberships()->where('tenant_id', $tenant->id)->firstOrFail(),
        );
    }
}
