<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gate 3 (orchestration determinism & recovery), ADR-0004 / G3-3:
 * agent_dead_letters was write-only — a tombstone with agent_type/reason/
 * last_step and nothing else, no operator actions, no tenant column of its
 * own (the dashboard resolved tenancy by joining to agent_jobs, which is
 * fragile if that row is ever pruned). This turns it into a real inbox:
 * replay context captured at write time (so retry doesn't depend on the
 * original AgentJob row still existing), a status an operator action
 * actually moves, and who/when/why for that action.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_dead_letters', function (Blueprint $table) {
            $table->uuid('business_id')->nullable()->after('agent_job_id')->index();
            $table->jsonb('context')->nullable()->after('last_step');
            $table->string('status', 20)->default('open')->after('context')->index();
            $table->string('resolved_by')->nullable()->after('status');
            $table->timestamp('resolved_at')->nullable()->after('resolved_by');
            $table->text('resolution_note')->nullable()->after('resolved_at');
        });

        DB::statement("ALTER TABLE agent_dead_letters ADD CONSTRAINT agent_dead_letters_status_check
            CHECK (status IN ('open','retried','resolved','abandoned'))");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE agent_dead_letters DROP CONSTRAINT IF EXISTS agent_dead_letters_status_check");
        Schema::table('agent_dead_letters', function (Blueprint $table) {
            $table->dropColumn(['business_id', 'context', 'status', 'resolved_by', 'resolved_at', 'resolution_note']);
        });
    }
};
