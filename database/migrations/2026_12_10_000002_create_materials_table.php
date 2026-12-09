<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('unit');
            $table->integer('price')->default(0); // purchase price per unit, kopecks (spec §4)
            $table->decimal('stock_qty', 12, 3)->default(0);
            $table->decimal('min_stock_qty', 12, 3)->default(0);
            $table->decimal('lot_size', 12, 3)->nullable(); // size of a typical delivery
            $table->jsonb('custom_fields')->default('{}');
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('materials');
    }
};
