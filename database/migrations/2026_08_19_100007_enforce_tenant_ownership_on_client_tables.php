<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gate 1 (tenant execution envelope), readiness register G1-5.
 *
 * content_calendar and agent_jobs both allow a nullable business_id today,
 * enforced only at the application layer — ContentCalendar's `creating`
 * guard throws on empty business_id, but AgentJob has NO such guard at all
 * (only an auth-session auto-fill that silently no-ops outside a web
 * session, e.g. every queue/console context). A database constraint is the
 * actual enforcement; the application guard is just a fast, friendly
 * failure in front of it.
 *
 * This migration deliberately does NOT blindly force NOT NULL: this
 * session has no access to production data, and historical bugs already
 * documented in this codebase (ProcessTrends creating business-less empty
 * calendar rows every 4h, before that was fixed) mean orphaned rows may
 * already exist. Silently deleting or guessing an owner for them would be
 * actively harmful — a client's content assigned to the wrong tenant is
 * worse than a slow rollout. Instead: check first, and only add the
 * constraint if the table is already clean. If not, fail loudly with an
 * actionable count so an operator resolves it deliberately (deploy.sh runs
 * migrate --force as part of every deploy, so a thrown exception here
 * correctly blocks the deploy rather than silently corrupting tenant data).
 *
 * Deliberately scoped to just these two tables for this pass — other
 * client-owned tables (social_accounts, campaigns, hashtag_sets,
 * candidates, job_postings) need the same treatment but weren't part of
 * this session's audit; knowledge_base and memory_embeddings must NOT get
 * this constraint — business_id = NULL is their intentional "shared
 * platform content" design, not an oversight.
 */
return new class extends Migration
{
    private array $tables = ['content_calendar', 'agent_jobs'];

    public function up(): void
    {
        foreach ($this->tables as $table) {
            $orphans = DB::table($table)->whereNull('business_id')->count();

            if ($orphans > 0) {
                throw new \RuntimeException(
                    "Cannot enforce tenant ownership on `{$table}`: {$orphans} row(s) have a NULL "
                    . "business_id. Resolve these first — either assign each row to its correct "
                    . "business (if determinable) or deliberately delete rows that are genuinely "
                    . "orphaned — then re-run migrations. This migration refuses to guess an owner "
                    . "or silently delete client data."
                );
            }

            DB::statement("ALTER TABLE {$table} ALTER COLUMN business_id SET NOT NULL");
            DB::statement(
                "ALTER TABLE {$table} ADD CONSTRAINT {$table}_business_id_fk "
                . "FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE RESTRICT"
            );
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $table) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$table}_business_id_fk");
            DB::statement("ALTER TABLE {$table} ALTER COLUMN business_id DROP NOT NULL");
        }
    }
};
