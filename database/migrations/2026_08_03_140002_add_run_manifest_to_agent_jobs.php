<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Version prompts, models, tools, policies, context snapshots, and schemas on
 * every run."
 *
 * Without this, a quality regression cannot be traced to what changed: the same
 * instruction produces different output next month and nothing records that the
 * model tier, the prompt hash or the policy version moved underneath it.
 *
 * One jsonb column rather than a table: the manifest is only ever read for the
 * run it belongs to, and keeping it on agent_jobs means it cannot be orphaned.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('agent_jobs') && ! Schema::hasColumn('agent_jobs', 'run_manifest')) {
            Schema::table('agent_jobs', function (Blueprint $table) {
                $table->jsonb('run_manifest')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('agent_jobs') && Schema::hasColumn('agent_jobs', 'run_manifest')) {
            Schema::table('agent_jobs', function (Blueprint $table) {
                $table->dropColumn('run_manifest');
            });
        }
    }
};
