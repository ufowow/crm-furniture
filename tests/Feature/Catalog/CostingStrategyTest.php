<?php

namespace Tests\Feature\Catalog;

use App\Models\Material;
use App\Models\PriceChange;
use App\Models\StockMovement;
use App\Services\Costing\CostingStrategy;
use App\Services\Costing\CostingStrategyFactory;
use App\Services\Costing\CurrentPriceStrategy;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * Criterion 20 (spec §5, addendum №1 §2.6): the way the write-off price is
 * determined is a strategy in the container — a stub binds instead of the
 * default and the write-off follows it without any change of the schema or
 * of the callers.
 */
class CostingStrategyTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    /** The stub of another costing method (FIFO is not implemented yet). */
    protected function bindStub(int $price): void
    {
        $this->app->instance(CostingStrategy::class, new class($price) implements CostingStrategy
        {
            public function __construct(protected int $price) {}

            public function unitPrice(Material $material): int
            {
                return $this->price;
            }
        });
    }

    public function test_the_writeoff_follows_the_bound_strategy(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $material = Material::factory()->create([
            'tenant_id' => $tenant->id, 'price' => 100000, 'stock_qty' => 5,
        ]);

        $this->bindStub(777000);
        $this->setTenantContext($owner, $tenant);

        $writtenOff = app(StockService::class)->writeoff($material, 2, $owner->id);

        $this->assertSame(2.0, $writtenOff);

        // The movement costs what the strategy said, not the reference price.
        $this->assertSame(777000, (int) StockMovement::query()->sole()->unit_cost);

        // The reference price and the journal stay untouched by the write-off.
        $this->assertSame(100000, (int) $material->fresh()->price);
        $this->assertSame(0, PriceChange::query()->count());
    }

    public function test_the_bound_strategy_wins_over_the_settings(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $tenant->update(['settings' => ['costing_method' => 'current']]);

        $this->bindStub(1);

        $this->assertSame(1, app(CostingStrategyFactory::class)->for($tenant)->unitPrice(
            new Material(['price' => 500000]),
        ));
    }

    public function test_the_default_strategy_is_the_current_price(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $factory = app(CostingStrategyFactory::class);

        // Without the setting, with the known value and with an unknown one
        // (the future «fifo») — always the current price.
        $this->assertInstanceOf(CurrentPriceStrategy::class, $factory->for($tenant));
        $this->assertInstanceOf(CurrentPriceStrategy::class, $factory->for(null));

        $tenant->update(['settings' => ['costing_method' => 'fifo']]);
        $this->assertInstanceOf(CurrentPriceStrategy::class, $factory->for($tenant));
    }

    public function test_the_current_strategy_reads_the_reference_price(): void
    {
        $material = new Material(['price' => 640000]);

        $this->assertSame(640000, (new CurrentPriceStrategy)->unitPrice($material));
    }
}
