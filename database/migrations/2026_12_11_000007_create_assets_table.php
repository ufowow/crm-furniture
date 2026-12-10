<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Assets of service (spec §4.2, optional): the car of an auto repair
     * shop, unused by a metalworking shop. The industry preset decides
     * whether the entity is filled (spec §7).
     */
    public function up(): void
    {
        Schema::create('assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type')->default('vehicle'); // vehicle — the car of an auto repair shop
            $table->string('title');
            $table->jsonb('custom_fields')->default('{}'); // e.g. plate number, VIN, mileage
            $table->timestamps();

            $table->index(['tenant_id', 'client_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('assets');
    }
};
