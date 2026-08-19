<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gate 2 (publication governance), ADR-0002: formalizes the intermediate
 * 'publishing' state SocialPublisher now sets between claiming an
 * ExecutionReceipt and calling the external platform API, so a crash mid-flight
 * leaves a visibly-distinct row (not a misleading 'scheduled') for
 * ReconcileSocialPublishes and the dashboard to surface.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE content_calendar DROP CONSTRAINT IF EXISTS content_calendar_status_check");
        DB::statement("ALTER TABLE content_calendar ADD CONSTRAINT content_calendar_status_check
            CHECK (status IN ('draft','scheduled','pending_approval','publishing','published','simulated','failed'))");
    }

    public function down(): void
    {
        DB::statement("UPDATE content_calendar SET status = 'scheduled' WHERE status = 'publishing'");
        DB::statement("ALTER TABLE content_calendar DROP CONSTRAINT IF EXISTS content_calendar_status_check");
        DB::statement("ALTER TABLE content_calendar ADD CONSTRAINT content_calendar_status_check
            CHECK (status IN ('draft','scheduled','pending_approval','published','simulated','failed'))");
    }
};
