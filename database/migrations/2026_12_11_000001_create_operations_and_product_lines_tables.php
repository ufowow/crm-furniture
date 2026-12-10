<?php

use App\Support\TenantSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Catalog v0.2 (spec §4.2, addendum №1 §1): the operations reference, the
     * `product_lines` composition instead of `product_materials` and the price
     * mode of the product. The data is transferred: every composition row
     * becomes a material line, `labor_hours` becomes a line of the system
     * operation «Работа» priced by the workspace hourly rate.
     */
    public function up(): void
    {
        Schema::create('operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('unit');
            $table->integer('price')->default(0); // kopecks per unit (spec §4)
            $table->string('kind')->default('internal'); // internal — own work, external — contractor
            $table->text('note')->nullable(); // who the contractor is, terms
            $table->boolean('is_active')->default(true);
            $table->boolean('is_system')->default(false); // the «Работа» operation (addendum №1 §1.4)
            $table->jsonb('custom_fields')->default('{}');
            $table->timestamps();
            $table->softDeletes();
        });

        // The composition is rebuilt in full on every product edit, so soft
        // deletes are not needed (see DECISIONS).
        Schema::create('product_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('line_type'); // material | operation
            $table->foreignId('material_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('operation_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('qty', 12, 3);
            $table->integer('position')->default(0);
            $table->timestamps();

            $table->index(['product_id', 'line_type']);
        });

        // 1. Composition rows of v0.1 become material lines, the order is kept by id.
        $positionByProduct = [];

        foreach (DB::table('product_materials')->orderBy('id')->get() as $row) {
            $position = $positionByProduct[$row->product_id] = ($positionByProduct[$row->product_id] ?? -1) + 1;

            DB::table('product_lines')->insert([
                'product_id' => $row->product_id,
                'line_type' => 'material',
                'material_id' => $row->material_id,
                'qty' => $row->qty,
                'position' => $position,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // 2. Every workspace gets the system operation «Работа» priced by its
        // hourly rate, and the hours of every product become its composition
        // line — the last one, after the materials.
        foreach (DB::table('tenants')->get() as $tenant) {
            $workOperationId = $this->workOperationId($tenant);

            foreach (DB::table('products')->where('tenant_id', $tenant->id)->where('labor_hours', '>', 0)->get() as $product) {
                DB::table('product_lines')->insert([
                    'product_id' => $product->id,
                    'line_type' => 'operation',
                    'operation_id' => $workOperationId,
                    'qty' => $product->labor_hours,
                    'position' => (int) DB::table('product_lines')->where('product_id', $product->id)->max('position') + 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        // 3. The price of a product is either the markup calculation (default) or a fixed one.
        Schema::table('products', function (Blueprint $table) {
            $table->string('price_mode')->default('auto'); // auto — price by markup, fixed — fixed_price
            $table->integer('fixed_price')->nullable(); // kopecks (spec §4)
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('labor_hours');
        });

        Schema::drop('product_materials');
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('labor_hours', 6, 2)->default(0);
            $table->dropColumn(['price_mode', 'fixed_price']);
        });

        // The hours are restored from the «Работа» lines before the composition is dropped.
        foreach (DB::table('product_lines')->where('line_type', 'operation')->get() as $line) {
            $isSystem = (bool) DB::table('operations')->where('id', $line->operation_id)->where('is_system', true)->exists();

            if ($isSystem) {
                DB::table('products')->where('id', $line->product_id)->update(['labor_hours' => $line->qty]);
            }
        }

        Schema::create('product_materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('material_id')->constrained()->cascadeOnDelete();
            $table->decimal('qty', 12, 3);
            $table->timestamps();

            $table->unique(['product_id', 'material_id']);
        });

        foreach (DB::table('product_lines')->where('line_type', 'material')->get() as $line) {
            // The unique index keeps only one row per pair, a duplicate is skipped.
            DB::table('product_materials')->insertOrIgnore([
                'product_id' => $line->product_id,
                'material_id' => $line->material_id,
                'qty' => $line->qty,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Schema::drop('product_lines');
        Schema::drop('operations');
    }

    /**
     * Id of the system operation «Работа» of the workspace: the existing one
     * or the freshly created one with the price of its hourly rate.
     *
     * @param  object{id: int, settings: string|null}  $tenant
     */
    protected function workOperationId(object $tenant): int
    {
        $existing = DB::table('operations')->where('tenant_id', $tenant->id)->where('is_system', true)->first();

        if ($existing !== null) {
            return (int) $existing->id;
        }

        $settings = json_decode((string) $tenant->settings, true);

        return (int) DB::table('operations')->insertGetId([
            'tenant_id' => $tenant->id,
            'name' => 'Работа',
            'unit' => 'ч',
            'price' => (int) ($settings['hourly_rate'] ?? TenantSettings::DEFAULT_HOURLY_RATE),
            'kind' => 'internal',
            'is_active' => true,
            'is_system' => true,
            'custom_fields' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
};
