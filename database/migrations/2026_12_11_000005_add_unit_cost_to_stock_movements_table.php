<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The price of one unit of the movement (spec §4.2, addendum №1 §2.4):
     * filled for the receipts and the write-offs, so a future costing method
     * (FIFO, average) does not need a migration of the data (addendum №1
     * §2.6). The existing movements get `materials.price` of the migration
     * moment — the historical prices were not stored before (an accepted
     * approximation).
     */
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->integer('unit_cost')->nullable(); // kopecks per unit
        });

        foreach (DB::table('stock_movements')
            ->whereIn('reason', ['purchase', 'order_writeoff'])
            ->whereNull('unit_cost')
            ->get() as $movement) {
            $price = DB::table('materials')->where('id', $movement->material_id)->value('price');

            if ($price !== null) {
                DB::table('stock_movements')->where('id', $movement->id)->update(['unit_cost' => (int) $price]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropColumn('unit_cost');
        });
    }
};
