<?php

namespace Tests\Feature\Catalog;

use App\Models\Product;
use App\Services\CostCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The data transfer of the catalog v0.2 migration (addendum №1 §1): the
 * composition keeps its cost, the hours of work become the lines of «Работа»,
 * every workspace gets the system operation priced by its hourly rate.
 */
class CatalogMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_transfers_the_v01_catalog(): void
    {
        // Back to the v0.1 schema and fill it with the dev-like data. The five
        // migrations after the catalog one (the plan of the orders, the facts,
        // the price journal, the unit costs) are rolled back with it, plus the
        // three of the stage 7 (custom field defs, assets, orders.asset_id).
        Artisan::call('migrate:rollback', ['--step' => 8]);

        $tenantA = (int) DB::table('tenants')->insertGetId([
            'name' => 'Мастерская А',
            'settings' => json_encode(['hourly_rate' => 80000]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $tenantB = (int) DB::table('tenants')->insertGetId([
            'name' => 'Мастерская Б',
            'settings' => json_encode(['hourly_rate' => 50000]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $frame = (int) DB::table('materials')->insertGetId([
            'tenant_id' => $tenantA, 'name' => 'Рама', 'unit' => 'м', 'price' => 25000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $glass = (int) DB::table('materials')->insertGetId([
            'tenant_id' => $tenantA, 'name' => 'Стекло', 'unit' => 'м²', 'price' => 40000,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $table = (int) DB::table('products')->insertGetId([
            'tenant_id' => $tenantA, 'name' => 'Стол', 'labor_hours' => 2, 'markup_percent' => 30,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $shelf = (int) DB::table('products')->insertGetId([
            'tenant_id' => $tenantA, 'name' => 'Полка', 'labor_hours' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('product_materials')->insert([
            ['product_id' => $table, 'material_id' => $frame, 'qty' => 2, 'created_at' => now(), 'updated_at' => now()],
            ['product_id' => $table, 'material_id' => $glass, 'qty' => 1.5, 'created_at' => now(), 'updated_at' => now()],
            ['product_id' => $shelf, 'material_id' => $frame, 'qty' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // The v0.1 cost of «Стол»: materials 1100 ₽ + 2 h × 800 ₽ = 2700 ₽,
        // with the 10 % overhead — 2970 ₽.
        $this->assertSame(297000, (int) ((110000 + 2 * 80000) * 1.1));

        Artisan::call('migrate');

        // Every workspace got «Работа» priced by its hourly rate.
        $workA = DB::table('operations')->where('tenant_id', $tenantA)->where('is_system', true)->sole();
        $workB = DB::table('operations')->where('tenant_id', $tenantB)->where('is_system', true)->sole();
        $this->assertSame('Работа', $workA->name);
        $this->assertSame(80000, (int) $workA->price);
        $this->assertSame(50000, (int) $workB->price);

        // The composition: two material lines, then the «Работа» line.
        $lines = DB::table('product_lines')->where('product_id', $table)->orderBy('position')->get();
        $this->assertCount(3, $lines);
        $this->assertSame('material', $lines[0]->line_type);
        $this->assertSame($frame, (int) $lines[0]->material_id);
        $this->assertSame(2.0, (float) $lines[0]->qty);
        $this->assertSame('material', $lines[1]->line_type);
        $this->assertSame($glass, (int) $lines[1]->material_id);
        $this->assertSame('operation', $lines[2]->line_type);
        $this->assertSame((int) $workA->id, (int) $lines[2]->operation_id);
        $this->assertSame(2.0, (float) $lines[2]->qty);
        $this->assertSame([0, 1, 2], $lines->pluck('position')->map(fn ($p) => (int) $p)->all());

        // The shelf keeps its material line only, the tenant without products — «Работа».
        $this->assertSame(1, DB::table('product_lines')->where('product_id', $shelf)->count());
        $this->assertSame(0, DB::table('product_lines')->where('product_id', $table)->whereNull('material_id')->whereNull('operation_id')->count());

        // The transferred product costs the same as in v0.1.
        $calculation = app(CostCalculator::class)->calculate(Product::query()->findOrFail($table));
        $this->assertSame(110000, $calculation['materials']);
        $this->assertSame(160000, $calculation['operations']);
        $this->assertSame(297000, $calculation['cost']);
    }
}
