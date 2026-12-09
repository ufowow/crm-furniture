<?php

namespace Tests\Feature\Catalog;

use App\Models\Material;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Services\StockService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

class StockServiceTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    private StockService $stock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stock = app(StockService::class);
    }

    public function test_receive_increases_the_stock_and_writes_a_purchase_movement(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $this->setContext($user, $tenant);

        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'stock_qty' => 1]);

        $movement = $this->stock->receive($material, 2.5, $user->id);

        $this->assertSame(StockMovement::REASON_PURCHASE, $movement->reason);
        $this->assertSame(2.5, (float) $movement->qty);
        $this->assertSame($user->id, $movement->created_by);
        $this->assertSame($tenant->id, $movement->tenant_id);
        $this->assertSame(3.5, (float) $material->fresh()->stock_qty);
    }

    public function test_receive_of_zero_or_negative_qty_is_rejected(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $this->setContext($user, $tenant);

        $material = Material::factory()->create(['tenant_id' => $tenant->id]);

        $this->expectException(ValidationException::class);

        $this->stock->receive($material, -1, $user->id);
    }

    public function test_manual_negative_movement_down_to_zero_is_allowed(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $this->setContext($user, $tenant);

        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'stock_qty' => 3]);

        $movement = $this->stock->manual($material, -3, $user->id, 'брак');

        $this->assertSame(StockMovement::REASON_MANUAL, $movement->reason);
        $this->assertSame('брак', $movement->comment);
        $this->assertSame(0.0, (float) $material->fresh()->stock_qty);
    }

    public function test_manual_movement_below_zero_is_rejected_and_stock_is_unchanged(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $this->setContext($user, $tenant);

        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'stock_qty' => 1]);

        try {
            $this->stock->manual($material, -2, $user->id);
            $this->fail('Ожидалось исключение об отрицательном остатке.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('qty', $exception->errors());
        }

        $this->assertSame(1.0, (float) $material->fresh()->stock_qty);
        $this->assertSame(0, $material->movements()->count());
    }

    public function test_is_low_is_strictly_below_the_minimum(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $this->setContext($user, $tenant);

        $exactlyMinimum = Material::factory()->create(['tenant_id' => $tenant->id, 'stock_qty' => 5, 'min_stock_qty' => 5]);
        $belowMinimum = Material::factory()->create(['tenant_id' => $tenant->id, 'stock_qty' => 4.999, 'min_stock_qty' => 5]);
        $aboveMinimum = Material::factory()->create(['tenant_id' => $tenant->id, 'stock_qty' => 5.001, 'min_stock_qty' => 5]);

        $this->assertFalse($this->stock->isLow($exactlyMinimum));
        $this->assertTrue($this->stock->isLow($belowMinimum));
        $this->assertFalse($this->stock->isLow($aboveMinimum));
    }

    public function test_low_materials_lists_only_the_low_materials_of_the_workspace(): void
    {
        [$userA, $tenantA] = $this->createWorkspace();
        [$userB, $tenantB] = $this->createWorkspace();
        $this->setContext($userA, $tenantA);

        $lowA = Material::factory()->create(['tenant_id' => $tenantA->id, 'name' => 'Низкий остаток A', 'stock_qty' => 1, 'min_stock_qty' => 2]);
        Material::factory()->create(['tenant_id' => $tenantA->id, 'name' => 'Достаточно A', 'stock_qty' => 3, 'min_stock_qty' => 2]);
        Material::factory()->create(['tenant_id' => $tenantB->id, 'name' => 'Низкий остаток B', 'stock_qty' => 0, 'min_stock_qty' => 2]);

        $low = $this->stock->lowMaterials($tenantA);

        $this->assertSame([$lowA->id], $low->pluck('id')->all());
    }

    private function setContext(User $user, Tenant $tenant): void
    {
        app(TenantContext::class)->setMembership(
            $user->memberships()->where('tenant_id', $tenant->id)->firstOrFail(),
        );
    }
}
