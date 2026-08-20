<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Atomic claim + delivery-latency measurement for the notification outbox
 * (adversarial audit roadmap, Gate 3 — "the outbox needs atomic claim/lease
 * ... and delivery latency metrics").
 *
 * `telegram:dispatch-outbox` runs every minute and `dispatchPending()`
 * SELECTed due rows then processed them in a loop with no claim. A run that
 * takes longer than a minute overlaps the next one, and both see the same
 * pending rows — so the owner gets the same approval card twice. Exactly the
 * duplicate-delivery class already fixed for agent jobs and workflow tasks;
 * the outbox had the same shape.
 *
 * `claimed_at` is the lease timestamp: a row moves pending -> claimed in one
 * conditional UPDATE, so only one worker can own it. A claim older than the
 * lease window is reclaimable, so a worker that dies mid-delivery does not
 * strand the message forever.
 *
 * `enqueued_at` (defaulting to created_at for existing rows) plus `sent_at`
 * gives real end-to-end delivery latency rather than inferring it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('telegram_outbox')) {
            return;
        }

        Schema::table('telegram_outbox', function (Blueprint $table) {
            if (! Schema::hasColumn('telegram_outbox', 'claimed_at')) {
                $table->timestamp('claimed_at')->nullable()->index();
            }
        });

        // 'claimed' is a real lifecycle state and the CHECK constraint must
        // accept it, or the claiming UPDATE fails outright.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE telegram_outbox DROP CONSTRAINT IF EXISTS telegram_outbox_status_check');
            DB::statement("ALTER TABLE telegram_outbox ADD CONSTRAINT telegram_outbox_status_check
                CHECK (status IN ('pending','claimed','sent','failed','abandoned'))");
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('telegram_outbox')) {
            return;
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            // Any row mid-flight must go back to pending before the constraint
            // narrows again, or the ALTER is rejected by existing data.
            DB::statement("UPDATE telegram_outbox SET status = 'pending' WHERE status = 'claimed'");
            DB::statement('ALTER TABLE telegram_outbox DROP CONSTRAINT IF EXISTS telegram_outbox_status_check');
            DB::statement("ALTER TABLE telegram_outbox ADD CONSTRAINT telegram_outbox_status_check
                CHECK (status IN ('pending','sent','failed','abandoned'))");
        }

        if (Schema::hasColumn('telegram_outbox', 'claimed_at')) {
            Schema::table('telegram_outbox', function (Blueprint $table) {
                $table->dropColumn('claimed_at');
            });
        }
    }
};
