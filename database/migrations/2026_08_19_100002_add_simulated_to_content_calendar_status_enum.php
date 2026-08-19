<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SocialPublisher and DispatchScheduledPosts previously collapsed a dry-run
 * (SOCIAL_DRY_RUN / no connected account) publish into status='published' —
 * simulated success recorded as terminal real success, with the distinction
 * surviving only inside ExecutionReceipt (STATUS_SIMULATED). This gives
 * ContentCalendar.status a real value to carry that distinction up, so the
 * dashboard and the owner's Telegram notifications can tell the difference.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE content_calendar DROP CONSTRAINT IF EXISTS content_calendar_status_check");
        DB::statement("ALTER TABLE content_calendar ADD CONSTRAINT content_calendar_status_check
            CHECK (status IN ('draft','scheduled','pending_approval','published','simulated','failed'))");
    }

    public function down(): void
    {
        DB::statement("UPDATE content_calendar SET status = 'published' WHERE status = 'simulated'");
        DB::statement("ALTER TABLE content_calendar DROP CONSTRAINT IF EXISTS content_calendar_status_check");
        DB::statement("ALTER TABLE content_calendar ADD CONSTRAINT content_calendar_status_check
            CHECK (status IN ('draft','scheduled','pending_approval','published','failed'))");
    }
};
