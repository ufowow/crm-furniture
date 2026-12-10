<?php

namespace Tests\Feature\Catalog;

use App\Models\AuditLog;
use App\Models\Material;
use App\Models\Operation;
use App\Models\PriceChange;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * The journal of the price changes (addendum №1 §2.4, criterion 14 of the
 * spec §5): the purchase price with the toggle rewrites the reference price,
 * a manual edit of a material or an operation is recorded too, saving the
 * same value is not an event.
 */
class PriceChangesTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    public function test_the_receipt_with_the_toggle_moves_the_reference_price(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'price' => 100000]);

        $this->actAsMember($owner, $tenant)
            ->postJson('/stock/receive', [
                'material_id' => $material->id,
                'qty' => 10,
                'unit_price' => 120000,
                'update_price' => true,
            ])
            ->assertOk()
            ->assertJsonPath('movement.unit_cost', 120000);

        // Criterion 14: the reference price follows the last purchase.
        $this->assertSame(120000, (int) $material->fresh()->price);

        $movement = StockMovement::query()->sole();

        $this->assertSame(120000, (int) $movement->unit_cost);

        $change = PriceChange::query()->sole();

        $this->assertSame(PriceChange::ENTITY_MATERIAL, $change->entity_type);
        $this->assertSame($material->id, $change->entity_id);
        $this->assertSame(100000, $change->old_price);
        $this->assertSame(120000, $change->new_price);
        $this->assertSame(PriceChange::SOURCE_RECEIPT, $change->source);
        $this->assertSame($owner->id, $change->changed_by);

        // Rule 7: the audit entry with the source.
        $audit = AuditLog::query()->where('action', 'material.price_changed')->sole();

        $this->assertSame($owner->id, $audit->user_id);
        $this->assertSame(120000, $audit->diff['price']['new']);
        $this->assertSame('receipt', $audit->diff['source']);
    }

    public function test_the_receipt_without_the_toggle_keeps_the_reference_price(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'price' => 100000]);

        $this->actAsMember($owner, $tenant)
            ->postJson('/stock/receive', [
                'material_id' => $material->id,
                'qty' => 10,
                'unit_price' => 120000,
                'update_price' => false,
            ])
            ->assertOk();

        // The movement keeps the price of the delivery, the reference stays.
        $this->assertSame(100000, (int) $material->fresh()->price);
        $this->assertSame(120000, (int) StockMovement::query()->sole()->unit_cost);
        $this->assertSame(0, PriceChange::query()->count());
    }

    public function test_the_receipt_without_a_price_costs_the_reference_price(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'price' => 100000]);

        // The old client sends no unit_price at all.
        $this->actAsMember($owner, $tenant)
            ->postJson('/stock/receive', ['material_id' => $material->id, 'qty' => 10])
            ->assertOk()
            ->assertJsonPath('movement.unit_cost', 100000);

        $this->assertSame(100000, (int) $material->fresh()->price);
        $this->assertSame(0, PriceChange::query()->count());
    }

    public function test_the_same_receipt_price_is_not_an_event(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'price' => 100000]);

        $this->actAsMember($owner, $tenant)
            ->postJson('/stock/receive', [
                'material_id' => $material->id,
                'qty' => 10,
                'unit_price' => 100000,
            ])
            ->assertOk();

        $this->assertSame(100000, (int) $material->fresh()->price);
        $this->assertSame(0, PriceChange::query()->count());
    }

    public function test_a_manual_price_change_of_a_material_is_recorded(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'price' => 100000, 'name' => 'Труба', 'unit' => 'м']);

        $this->actAsMember($owner, $tenant)
            ->patchJson("/materials/{$material->id}", ['name' => 'Труба', 'unit' => 'м', 'price' => 130000])
            ->assertOk();

        $change = PriceChange::query()->sole();

        $this->assertSame(100000, $change->old_price);
        $this->assertSame(130000, $change->new_price);
        $this->assertSame(PriceChange::SOURCE_MANUAL, $change->source);
        $this->assertSame($owner->id, $change->changed_by);

        // Saving the same value writes nothing.
        $this->actAsMember($owner, $tenant)
            ->patchJson("/materials/{$material->id}", ['name' => 'Труба', 'unit' => 'м', 'price' => 130000])
            ->assertOk();

        $this->assertSame(1, PriceChange::query()->count());
    }

    public function test_a_manual_price_change_of_an_operation_is_recorded(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $operation = $this->workOperation($tenant);

        $this->actAsMember($owner, $tenant)
            ->patchJson("/operations/{$operation->id}", [
                'name' => 'Работа',
                'unit' => 'ч',
                'price' => 150000,
            ])
            ->assertOk();

        $change = PriceChange::query()->sole();

        $this->assertSame(PriceChange::ENTITY_OPERATION, $change->entity_type);
        $this->assertSame($operation->id, $change->entity_id);
        $this->assertSame(100000, $change->old_price);
        $this->assertSame(150000, $change->new_price);
        $this->assertSame(PriceChange::SOURCE_MANUAL, $change->source);

        $audit = AuditLog::query()->where('action', 'operation.price_changed')->sole();

        $this->assertSame($owner->id, $audit->user_id);
    }
}
