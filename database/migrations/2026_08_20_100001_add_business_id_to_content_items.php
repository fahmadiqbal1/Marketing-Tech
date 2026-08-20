<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `content_items` had no tenant column, so every client's content (and any
 * agent-run query grouping by it) shared one pool — the same class of gap the
 * spine work closed for workflows and the P2 audit closed for experiments.
 * Found via Gate 6 (operator UX / audit visibility): the dashboard's Content
 * page and GrowthAgent's report tool were both silently reading/aggregating
 * across every tenant, not just the current one.
 *
 * Backfilled from agent_job_id where that is unambiguous (mirrors the
 * experiments->campaigns backfill); rows with no agent_job_id, or whose job
 * predates business_id being required, stay NULL (platform-level) rather
 * than being guessed. Left nullable, matching experiments — enforcing NOT
 * NULL requires verifying live data first, which this sandbox has no DB
 * access to do.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('content_items') || Schema::hasColumn('content_items', 'business_id')) {
            return;
        }

        Schema::table('content_items', function (Blueprint $table) {
            $table->uuid('business_id')->nullable()->index()->after('id');
        });

        DB::statement(<<<'SQL'
            UPDATE content_items ci
            SET business_id = aj.business_id
            FROM agent_jobs aj
            WHERE ci.agent_job_id = aj.id
              AND ci.business_id IS NULL
              AND aj.business_id IS NOT NULL
        SQL);
    }

    public function down(): void
    {
        if (Schema::hasTable('content_items') && Schema::hasColumn('content_items', 'business_id')) {
            Schema::table('content_items', function (Blueprint $table) {
                $table->dropColumn('business_id');
            });
        }
    }
};
