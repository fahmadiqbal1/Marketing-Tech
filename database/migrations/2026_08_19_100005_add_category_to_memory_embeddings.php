<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ContextAssembler::retrieve() accepts $categories (e.g. an agent's own type
 * plus 'agent-skills'/'brand'/'general') and passes them all the way down to
 * MemoryEmbeddingService::search() — which has never had anywhere to apply
 * them: memory_embeddings only carried source_type (a coarse
 * knowledge|lesson|profile_fact|conversation bucket), and every writer
 * collapsed the real KnowledgeBase.category into that same bucket at embed
 * time (SeedAgentKnowledgeCommand, BackfillMemoryEmbeddingsCommand). Once
 * ≥3 vector hits come back the category-aware fallback path is skipped
 * entirely, so once memory warms up an agent's RAG retrieval competes purely
 * on textual similarity — it is not actually scoped to its own operating
 * manual, brand voice, or skill category at all.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memory_embeddings', function (Blueprint $table) {
            $table->string('category', 64)->nullable()->after('source_type');
            $table->index(['business_id', 'category']);
        });
    }

    public function down(): void
    {
        Schema::table('memory_embeddings', function (Blueprint $table) {
            $table->dropIndex(['business_id', 'category']);
            $table->dropColumn('category');
        });
    }
};
