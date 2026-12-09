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
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('number'); // sequential within the workspace: 000001, 000002…
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            // Not in spec §4.3: needed for the 'own' scope and the audit trail.
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('status_id')->constrained('order_statuses')->restrictOnDelete();
            $table->date('due_date')->nullable();
            $table->integer('prepayment')->default(0); // kopecks
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();
            $table->jsonb('custom_fields')->default('{}');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'status_id']);
            $table->index(['tenant_id', 'assignee_id']); // 'own' scope filter
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
