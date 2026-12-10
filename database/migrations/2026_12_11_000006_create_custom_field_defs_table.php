<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Custom field definitions of the workspace (spec §4.4): what fields the
     * user added to which entity. The values live in the `custom_fields`
     * JSONB of the entity itself.
     */
    public function up(): void
    {
        Schema::create('custom_field_defs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('entity'); // client | asset | product | order | material
            $table->string('key'); // the key inside the entity's custom_fields
            $table->string('label');
            $table->string('type'); // text | number | select | date | bool
            $table->jsonb('options')->nullable(); // the choices of a select
            $table->boolean('required')->default(false);
            $table->integer('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'entity', 'key']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('custom_field_defs');
    }
};
