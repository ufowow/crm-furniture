<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The asset of service of an order (spec §4.3): nullable — a metalworking
     * shop has no assets, the field stays empty (spec §7, DECISIONS 32).
     */
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            // A plain ADD COLUMN keeps the table in place: the rebuild that
            // Laravel makes for a foreign key would cascade the rows of the
            // child tables away (the pragma that disables the foreign keys is
            // a no-op inside the transaction of the test run). SQLite allows
            // a nullable REFERENCES clause in ADD COLUMN by itself.
            DB::statement('alter table "orders" add column "asset_id" integer references "assets"("id") on delete set null');

            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('asset_id')->nullable()->constrained('assets')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // The foreign key goes first: SQLite rebuilds the table and
            // refuses to drop a column a foreign key still names.
            $table->dropForeign(['asset_id']);
            $table->dropColumn('asset_id');
        });
    }
};
