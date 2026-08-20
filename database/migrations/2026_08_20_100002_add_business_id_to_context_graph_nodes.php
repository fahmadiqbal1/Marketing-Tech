<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `context_graph_nodes` had NO tenant column at all — `WorkflowStateMachine`
 * (the single canonical workflow lifecycle) calls
 * `ContextGraphService::learnFromWorkflow()` on every completed workflow,
 * writing the raw instruction text and outcome summary into this table with
 * zero scoping, and `retrieveForWorkflow()` (called at the START of every
 * new workflow, to build context) semantically searches across ALL of it —
 * meaning one tenant's private request history and outcomes could surface
 * as retrieved context for a completely different tenant's new workflow.
 * Found live via adversarial audit, 2026-08-20.
 *
 * Nullable, mirroring KnowledgeBase's business_id/TenantOrSharedScope
 * pattern — NULL is an intentional "shared/platform-wide" node, not an
 * unscoped one; existing rows (all pre-dating this fix) are left NULL rather
 * than guessed, since there is no reliable way to backfill which tenant's
 * workflow produced them from this table alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('context_graph_nodes') || Schema::hasColumn('context_graph_nodes', 'business_id')) {
            return;
        }

        Schema::table('context_graph_nodes', function (Blueprint $table) {
            $table->uuid('business_id')->nullable()->index()->after('id');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('context_graph_nodes') && Schema::hasColumn('context_graph_nodes', 'business_id')) {
            Schema::table('context_graph_nodes', function (Blueprint $table) {
                $table->dropColumn('business_id');
            });
        }
    }
};
