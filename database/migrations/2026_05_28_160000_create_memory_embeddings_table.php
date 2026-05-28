<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Unified semantic memory store (pgvector). One table holds embeddings for
 * knowledge_base entries, lessons (ReasoningBank), and profile facts so the
 * agent loop can do a single cheap ANN lookup instead of the costly PageIndex
 * "reason over a 200-doc catalog" LLM call.
 *
 * Tenant isolation: rows carry business_id; retrieval filters to
 * (business_id = :tenant OR business_id IS NULL) — own data + shared skills,
 * never another tenant's data.
 *
 * Dimension 1536 = text-embedding-3-small (kept under pgvector's 2000-dim index
 * cap and cheap). Defensive: if pgvector is somehow unavailable the column
 * degrades to text and ContextAssembler simply falls back to PageIndex.
 */
return new class extends Migration {
    public function up(): void
    {
        // pgvector is already used by artifacts/knowledge_base/workflows, but make
        // the extension explicit + idempotent in case this runs on a fresh DB.
        try {
            DB::statement('CREATE EXTENSION IF NOT EXISTS vector');
        } catch (\Throwable $e) {
            Log::info('memory_embeddings: CREATE EXTENSION vector skipped: ' . $e->getMessage());
        }

        if (! Schema::hasTable('memory_embeddings')) {
            Schema::create('memory_embeddings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('business_id')->nullable();   // NULL = shared/global skill
                $t->string('source_type', 32);         // knowledge | lesson | profile_fact | conversation
                $t->uuid('source_id')->nullable();
                $t->text('content');
                $t->string('content_hash', 64)->nullable();
                $t->float('importance')->default(0.5);
                $t->timestamp('last_used_at')->nullable();
                $t->timestamp('created_at')->useCurrent();

                $t->index(['business_id', 'source_type']);
                $t->index('content_hash');
            });
        }

        // Vector column (critical) then ANN index (best-effort).
        try {
            DB::statement('ALTER TABLE memory_embeddings ADD COLUMN IF NOT EXISTS embedding vector(1536)');
        } catch (\Throwable $e) {
            Log::warning('memory_embeddings: vector column add failed, degrading to text: ' . $e->getMessage());
            if (! Schema::hasColumn('memory_embeddings', 'embedding')) {
                Schema::table('memory_embeddings', fn (Blueprint $t) => $t->longText('embedding')->nullable());
            }
        }

        try {
            DB::statement(
                'CREATE INDEX IF NOT EXISTS memory_embeddings_hnsw_idx
                 ON memory_embeddings USING hnsw (embedding vector_cosine_ops)'
            );
        } catch (\Throwable $e) {
            // Index is optional — sequential scan is fine at modest volumes.
            Log::info('memory_embeddings: hnsw index skipped: ' . $e->getMessage());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('memory_embeddings');
    }
};
