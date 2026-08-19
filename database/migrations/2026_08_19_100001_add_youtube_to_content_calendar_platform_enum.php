<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * DashboardController and EnrichCalendarEntryJob already accept/branch on
 * platform === 'youtube' (social_accounts got this same widening in
 * 2026_03_29_000001), but content_calendar's check constraint never did —
 * an insert with platform=youtube throws a constraint violation today.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE content_calendar DROP CONSTRAINT IF EXISTS content_calendar_platform_check");
        DB::statement("ALTER TABLE content_calendar ADD CONSTRAINT content_calendar_platform_check
            CHECK (platform IN ('tiktok','instagram','facebook','twitter','linkedin','youtube'))");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE content_calendar DROP CONSTRAINT IF EXISTS content_calendar_platform_check");
        DB::statement("ALTER TABLE content_calendar ADD CONSTRAINT content_calendar_platform_check
            CHECK (platform IN ('tiktok','instagram','facebook','twitter','linkedin'))");
    }
};
