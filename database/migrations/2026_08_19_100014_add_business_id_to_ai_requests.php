<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gate 4 (AI economics & token control), ADR-0003 / G4-1, G4-2: ai_requests
 * (AIRouter::logRequest()) had no tenant attribution at all — only
 * agent_run_id/workflow_id. Nullable, not backfilled: existing rows predate
 * attribution and stay unattributed rather than guessing an owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_requests', function (Blueprint $table) {
            $table->uuid('business_id')->nullable()->after('workflow_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('ai_requests', function (Blueprint $table) {
            $table->dropColumn('business_id');
        });
    }
};
