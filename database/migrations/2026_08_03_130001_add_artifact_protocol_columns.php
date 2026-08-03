<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Turns `artifacts` into the typed handoff record the audit asks for.
 *
 *   kind           — ArtifactKind (brief|draft|asset|verification|approval|
 *                    receipt|observation|lesson|conclusion)
 *   payload        — the typed body, validated against the kind's required keys
 *   schema_version — so old artifacts stay interpretable after a shape change
 *   agent_job_id   — closes the "weakest wire": an agent's conclusion becomes a
 *                    queryable artifact instead of a job-result string
 *
 * `type` (the pre-existing free-text column) is left alone for backwards
 * compatibility; `kind` is the governed field.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('artifacts')) {
            return;
        }

        Schema::table('artifacts', function (Blueprint $table) {
            if (! Schema::hasColumn('artifacts', 'kind')) {
                $table->string('kind', 32)->nullable()->index();
            }
            if (! Schema::hasColumn('artifacts', 'payload')) {
                $table->jsonb('payload')->default('{}');
            }
            if (! Schema::hasColumn('artifacts', 'schema_version')) {
                $table->string('schema_version', 32)->nullable();
            }
            if (! Schema::hasColumn('artifacts', 'agent_job_id')) {
                $table->uuid('agent_job_id')->nullable()->index();
            }
        });

        // Composite index for the common read: "this client's artifacts of kind X".
        Schema::table('artifacts', function (Blueprint $table) {
            $table->index(['business_id', 'kind', 'created_at'], 'artifacts_tenant_kind_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('artifacts')) {
            return;
        }

        Schema::table('artifacts', function (Blueprint $table) {
            $table->dropIndex('artifacts_tenant_kind_idx');
        });

        Schema::table('artifacts', function (Blueprint $table) {
            foreach (['kind', 'payload', 'schema_version', 'agent_job_id'] as $column) {
                if (Schema::hasColumn('artifacts', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
