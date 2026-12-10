<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The fact of the order (spec §4.3, addendum №1 §2.3): what really left
     * the workshop. The rows are created by the `writeoff_materials` trigger
     * (source `writeoff`) and are edited by hand with `orders.edit_fact`
     * (the source stays as it was, see DECISIONS).
     */
    public function up(): void
    {
        Schema::create('order_cost_facts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained()->cascadeOnDelete();
            $table->string('line_type'); // material | operation
            // material_id or operation_id; without a foreign key — two different tables.
            $table->unsignedBigInteger('ref_id')->nullable()->index();
            $table->string('name'); // copies of the moment of recording
            $table->string('unit');
            $table->decimal('qty', 12, 3); // how much really
            $table->integer('unit_price'); // kopecks, copy of the price of the moment
            $table->integer('amount'); // qty × unit_price, kopecks
            $table->string('source'); // writeoff | manual
            $table->timestamp('recorded_at');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['order_id', 'line_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_cost_facts');
    }
};
