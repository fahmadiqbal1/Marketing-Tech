<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant spine: every workflow-owned record must resolve back to a Business.
 *
 * Before this migration `workflows`, `workflow_tasks` and `artifacts` had no
 * tenant column at all, so any work that entered through the workflow engine
 * (rather than a direct AgentJob) lost its client identity — the multi-client
 * reliability gap called out in the operator audit.
 *
 * Nullable + no FK, matching 2026_03_29_200001: NULL means platform-owned /
 * unowned, never "belongs to whoever asked last".
 */
return new class extends Migration
{
    private array $tables = ['workflows', 'workflow_tasks', 'artifacts'];

    public function up(): void
    {
        foreach ($this->tables as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'business_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->uuid('business_id')->nullable()->index()->after('id');
                });
            }
        }

        // Backfill from the agent jobs each workflow already spawned. A workflow
        // whose jobs all belong to one business unambiguously belongs to it too.
        if (Schema::hasTable('agent_jobs') && Schema::hasColumn('agent_jobs', 'workflow_id')) {
            DB::statement(<<<'SQL'
                UPDATE workflows w
                SET business_id = sub.business_id
                FROM (
                    SELECT workflow_id, MIN(business_id::text)::uuid AS business_id
                    FROM agent_jobs
                    WHERE workflow_id IS NOT NULL AND business_id IS NOT NULL
                    GROUP BY workflow_id
                    HAVING COUNT(DISTINCT business_id) = 1
                ) sub
                WHERE w.id = sub.workflow_id AND w.business_id IS NULL
            SQL);
        }

        // Tasks and artifacts inherit from their parent workflow.
        DB::statement(<<<'SQL'
            UPDATE workflow_tasks t
            SET business_id = w.business_id
            FROM workflows w
            WHERE t.workflow_id = w.id AND t.business_id IS NULL AND w.business_id IS NOT NULL
        SQL);

        DB::statement(<<<'SQL'
            UPDATE artifacts a
            SET business_id = w.business_id
            FROM workflows w
            WHERE a.workflow_id = w.id AND a.business_id IS NULL AND w.business_id IS NOT NULL
        SQL);
    }

    public function down(): void
    {
        foreach ($this->tables as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'business_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropColumn('business_id');
                });
            }
        }
    }
};
