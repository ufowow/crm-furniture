<?php

namespace Tests\Feature\Catalog;

use App\Models\Material;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CostCalculator;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

class CostCalculatorTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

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

        // materials = 2 × 1000 ₽ + 1.5 × 250 ₽ = 2375 ₽; labor = 2 × 1000 ₽ = 2000 ₽
        $product = $this->product($tenant, ['labor_hours' => 2, 'markup_percent' => 30], [
            [100000, 2.0],
            [25000, 1.5],
        ]);

        $calculation = $this->calculator->calculate($product);

        // cost = (2375 + 2000) × 1.1 = 4812.50 ₽; price = 6256.25 ₽ → up to 6300 ₽
        $this->assertSame(237500, $calculation['materials']);
        $this->assertSame(200000, $calculation['labor']);
        $this->assertSame(481250, $calculation['cost']);
        $this->assertSame(630000, $calculation['price']);
        $this->assertSame(148750, $calculation['profit']);
        $this->assertEqualsWithDelta(148750 / 630000, $calculation['margin'], 0.000001);
    }

    public function test_price_rounds_up_to_the_rounding_step(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $this->setContext($user, $tenant);

        // cost = 1000 ₽ × 1.1 = 1100 ₽; × 1.3 = 1430 ₽ → rounded up to 1450 ₽
        $product = $this->product($tenant, ['labor_hours' => 0, 'markup_percent' => 30], [
            [100000, 1.0],
        ]);

        $calculation = $this->calculator->calculate($product);

        $this->assertSame(110000, $calculation['cost']);
        $this->assertSame(145000, $calculation['price']);
        $this->assertSame(35000, $calculation['profit']);
    }

    public function test_default_markup_comes_from_workspace_settings(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $tenant->update(['settings' => ['default_markup_percent' => 25, 'rounding_step' => 10000]]);
        $this->setContext($user, $tenant);

        // A product without its own markup uses default_markup_percent.
        $product = $this->product($tenant, ['labor_hours' => 0, 'markup_percent' => null], [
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

        $product = $this->product($tenant, ['labor_hours' => 0, 'markup_percent' => 30], [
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

        $product = $this->product($tenant, ['labor_hours' => 0, 'markup_percent' => 0], []);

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

        $product = $this->product($tenant, ['labor_hours' => 2, 'markup_percent' => null], [
            [40000, 1.0],
        ]);

        // materials = 400 ₽; labor = 2 × 500 ₽; cost = 1400 ₽; × 1.25 = 1750 ₽ → up to 1800 ₽
        $calculation = $this->calculator->calculate($product);

        $this->assertSame(40000, $calculation['materials']);
        $this->assertSame(100000, $calculation['labor']);
        $this->assertSame(140000, $calculation['cost']);
        $this->assertSame(180000, $calculation['price']);
        $this->assertSame(40000, $calculation['profit']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array{0: int, 1: float}>  $composition  [price kopecks, qty]
     */
    private function product(Tenant $tenant, array $attributes, array $composition): Product
    {
        $product = Product::factory()->create(['tenant_id' => $tenant->id] + $attributes);

        foreach ($composition as [$price, $qty]) {
            $material = Material::factory()->create(['tenant_id' => $tenant->id, 'price' => $price]);
            $product->materials()->attach($material->id, ['qty' => $qty]);
        }

        return $product->load('materials');
    }

    private function setContext(User $user, Tenant $tenant): void
    {
        app(TenantContext::class)->setMembership(
            $user->memberships()->where('tenant_id', $tenant->id)->firstOrFail(),
        );
    }
}
