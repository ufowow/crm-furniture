<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The plan of the position (spec §4.3, addendum №1 §2.3): `plan_lines` is
     * the composition snapshot of the creation moment and the plan totals
     * replace `cost_snapshot` of v0.1. The data is transferred: plan_cost
     * keeps the old snapshot, the lines are rebuilt from the current
     * `product_lines` with the current prices (the historical prices did not
     * exist in v0.1 — an accepted approximation), the plan cost splits are the
     * raw line sums without the overhead.
     */
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->jsonb('plan_lines')->default('[]'); // [{line_type, ref_id, name, unit, qty, unit_price}]
            $table->integer('plan_cost')->default(0); // full cost with the overhead, kopecks
            $table->integer('plan_materials_cost')->default(0); // raw sum of the material lines
            $table->integer('plan_operations_cost')->default(0); // raw sum of the operation lines
        });

        $this->transferPlan();

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('cost_snapshot');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->integer('cost_snapshot')->default(0);
        });

        // The plan cost is the closest equivalent of the v0.1 snapshot.
        DB::table('order_items')->update(['cost_snapshot' => DB::raw('plan_cost')]);

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['plan_lines', 'plan_cost', 'plan_materials_cost', 'plan_operations_cost']);
        });
    }

    /**
     * qty × price of one line, rounded to a kopeck — the same formula as
     * CostCalculator::lineCost, without Eloquent (the migration runs on the
     * raw tables).
     */
    protected function transferPlan(): void
    {
        foreach (DB::table('order_items')->orderBy('id')->get() as $item) {
            $lines = [];
            $materials = 0;
            $operations = 0;

            foreach (DB::table('product_lines')->where('product_id', $item->product_id)->orderBy('position')->get() as $line) {
                $reference = $line->line_type === 'material'
                    ? DB::table('materials')->find($line->material_id)
                    : DB::table('operations')->find($line->operation_id);

                if ($reference === null) {
                    continue;
                }

                $price = (int) $reference->price;
                $amount = (int) round(((int) round(((float) $line->qty) * 1000)) * $price / 1000);

                if ($line->line_type === 'material') {
                    $materials += $amount;
                } else {
                    $operations += $amount;
                }

                $lines[] = [
                    'line_type' => $line->line_type,
                    'ref_id' => (int) ($line->material_id ?? $line->operation_id),
                    'name' => $reference->name,
                    'unit' => $reference->unit,
                    'qty' => (float) $line->qty,
                    'unit_price' => $price,
                ];
            }

            DB::table('order_items')->where('id', $item->id)->update([
                'plan_lines' => json_encode($lines, JSON_UNESCAPED_UNICODE),
                'plan_cost' => (int) $item->cost_snapshot,
                'plan_materials_cost' => $materials,
                'plan_operations_cost' => $operations,
            ]);
        }
    }
};
