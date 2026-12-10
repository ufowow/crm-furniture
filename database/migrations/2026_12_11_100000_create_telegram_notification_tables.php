<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Telegram notifications and tariffs (spec §10, §15.7): the queue of
     * notifications with the dedup key, the one-time bot link tokens (only
     * hashes are kept), the per-user subscription modes and the `notify`
     * flag of the order statuses. The tariff key lives in `tenants.plan`
     * (spec §4.1): the column existed unused, now it holds one of the
     * `config/tariffs.php` keys. The default of the new workspaces is set
     * where they are created (the column change does not survive the table
     * recreation of SQLite, see DECISIONS).
     */
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('event_code');
            // The idempotency key (spec §15.7): a repeated event with the same
            // key does not create the second message. Unique allows many NULLs.
            $table->string('dedup_key')->nullable()->unique();
            $table->jsonb('payload')->default('{}');
            $table->string('status')->default('pending'); // pending | sent | failed | skipped
            $table->timestamp('scheduled_at');
            $table->timestamp('sent_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
        });

        // Spec §15.5: the raw token is never stored, only its sha256 hash.
        Schema::create('telegram_link_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->unique('token_hash');
        });

        // Spec §15.4: the per-user mode of every event; the defaults come
        // from the event catalog (§15.2) when the row is absent.
        Schema::create('notification_prefs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('event_code');
            $table->string('mode'); // instant | digest | off
            $table->timestamps();

            $table->unique(['user_id', 'tenant_id', 'event_code']);
        });

        // Spec §15.2: a status transition notifies only when the flag is on.
        Schema::table('order_statuses', function (Blueprint $table) {
            $table->boolean('notify')->default(true);
        });

        // The legacy placeholder value of the column becomes the starter key.
        DB::table('tenants')->where('plan', 'start')->update(['plan' => 'starter']);
    }

    public function down(): void
    {
        DB::table('tenants')->where('plan', 'starter')->update(['plan' => 'start']);

        Schema::table('order_statuses', function (Blueprint $table) {
            $table->dropColumn('notify');
        });

        Schema::dropIfExists('notification_prefs');
        Schema::dropIfExists('telegram_link_tokens');
        Schema::dropIfExists('notifications');
    }
};
