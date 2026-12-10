<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The journal of the price changes (spec §4.3, addendum №1 §2.4, §5 rule 7):
     * every change of a material or operation price — by hand or by a receipt.
     */
    public function up(): void
    {
        Schema::create('price_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('entity_type'); // material | operation
            // The id in the matching reference; without a foreign key — two tables.
            $table->unsignedBigInteger('entity_id')->index();
            $table->integer('old_price'); // kopecks
            $table->integer('new_price'); // kopecks
            $table->string('source'); // manual | receipt
            $table->timestamp('changed_at');
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'entity_type', 'entity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_changes');
    }
};
