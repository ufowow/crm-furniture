<?php

namespace Tests\Feature\Orders;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The data transfer of the plan/fact migration (addendum №1 §2.3, §2.4): the
 * old `cost_snapshot` becomes `plan_cost`, the composition snapshot is built
 * from the current `product_lines`, the past movements get the unit costs of
 * the migration moment. A rollback brings the v0.1 shape back.
 */
class PlanMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_transfers_the_plan_and_the_unit_costs(): void
    {
        // Back to the schema before this stage: `cost_snapshot` on the
        // positions, no `order_cost_facts`/`price_changes`, no `unit_cost`.
        // Step 7: the five migrations of the stage 6.5 and the three of the
        // stage 7 (custom field defs, assets, orders.asset_id).
        Artisan::call('migrate:rollback', ['--step' => 7]);

        $this->assertTrue(Schema::hasColumn('order_items', 'cost_snapshot'));
        $this->assertFalse(Schema::hasTable('order_cost_facts'));
        $this->assertFalse(Schema::hasTable('price_changes'));
        $this->assertFalse(Schema::hasColumn('stock_movements', 'unit_cost'));

        $tenant = (int) DB::table('tenants')->insertGetId([
            'name' => 'Мастерская',
            'settings' => json_encode(['hourly_rate' => 100000]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $status = (int) DB::table('order_statuses')->insertGetId([
            'tenant_id' => $tenant,
            'key' => 'new',
            'name' => 'Новый',
            'position' => 0,
            'is_initial' => true,
            'triggers' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $material = (int) DB::table('materials')->insertGetId([
            'tenant_id' => $tenant, 'name' => 'Труба 40×40', 'unit' => 'м', 'price' => 100000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $work = (int) DB::table('operations')->insertGetId([
            'tenant_id' => $tenant, 'name' => 'Работа', 'unit' => 'ч', 'price' => 100000, 'is_system' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $product = (int) DB::table('products')->insertGetId([
            'tenant_id' => $tenant, 'name' => 'Стол', 'markup_percent' => 30,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // One row per insert: a batch insert with different keys misaligns
        // the columns (material_id/operation_id are mutually exclusive).
        DB::table('product_lines')->insert([
            'product_id' => $product, 'line_type' => 'material', 'material_id' => $material,
            'qty' => 2, 'position' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_lines')->insert([
            'product_id' => $product, 'line_type' => 'operation', 'operation_id' => $work,
            'qty' => 2, 'position' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $order = (int) DB::table('orders')->insertGetId([
            'tenant_id' => $tenant, 'number' => '000001', 'status_id' => $status,
            'custom_fields' => json_encode([]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // The v0.1 position: the cost of the creation moment is frozen, the
        // composition is not (the historical prices did not exist).
        DB::table('order_items')->insert([
            'tenant_id' => $tenant, 'order_id' => $order, 'product_id' => $product,
            'qty' => 2, 'unit_price' => 575000, 'cost_snapshot' => 440000,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ([
            ['qty' => 10, 'reason' => 'purchase'],
            ['qty' => -2, 'reason' => 'order_writeoff', 'order_id' => $order],
            ['qty' => -1, 'reason' => 'manual'],
        ] as $movement) {
            DB::table('stock_movements')->insert($movement + [
                'tenant_id' => $tenant, 'material_id' => $material,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        Artisan::call('migrate');

        $item = DB::table('order_items')->sole();

        // The plan cost keeps the frozen snapshot.
        $this->assertSame(440000, (int) $item->plan_cost);
        $this->assertFalse(Schema::hasColumn('order_items', 'cost_snapshot'));

        // The lines are rebuilt by the CURRENT prices (the accepted
        // approximation): 2 м × 1000 ₽ and 2 ч × 1000 ₽.
        $lines = json_decode($item->plan_lines, true);

        $this->assertCount(2, $lines);
        $this->assertSame('material', $lines[0]['line_type']);
        $this->assertSame('Труба 40×40', $lines[0]['name']);
        $this->assertSame('м', $lines[0]['unit']);
        $this->assertEquals(2.0, $lines[0]['qty']);
        $this->assertSame(100000, $lines[0]['unit_price']);
        $this->assertSame('operation', $lines[1]['line_type']);
        $this->assertSame(100000, $lines[1]['unit_price']);

        // The splits are the raw line sums, without the overhead.
        $this->assertSame(200000, (int) $item->plan_materials_cost);
        $this->assertSame(200000, (int) $item->plan_operations_cost);

        // The old movements get the price of the migration moment; the manual
        // ones (no costing meaning) stay without it.
        $movements = DB::table('stock_movements')->get()->keyBy('reason');

        $this->assertSame(100000, (int) $movements['purchase']->unit_cost);
        $this->assertSame(100000, (int) $movements['order_writeoff']->unit_cost);
        $this->assertNull($movements['manual']->unit_cost);

        $this->assertTrue(Schema::hasTable('order_cost_facts'));
        $this->assertTrue(Schema::hasTable('price_changes'));
    }

    public function test_rollback_restores_the_v01_shape(): void
    {
        // The window of the stage 6.5 rollback: see the comment in the first test.
        Artisan::call('migrate:rollback', ['--step' => 7]);
        Artisan::call('migrate');
        Artisan::call('migrate:rollback', ['--step' => 7]);

        // The snapshot is back, filled from the plan (the closest equivalent).
        $this->assertTrue(Schema::hasColumn('order_items', 'cost_snapshot'));
        $this->assertFalse(Schema::hasColumn('order_items', 'plan_cost'));
        $this->assertFalse(Schema::hasColumn('stock_movements', 'unit_cost'));
        $this->assertFalse(Schema::hasTable('order_cost_facts'));
        $this->assertFalse(Schema::hasTable('price_changes'));
    }
}
