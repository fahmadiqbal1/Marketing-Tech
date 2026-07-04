<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        // Only create indexes if pgvector extension is available
        try {
            DB::statement("SELECT 'vector'::regtype");
        } catch (Throwable) {
            // pgvector not installed — skip silently
            return;
        }

        // ivfflat/hnsw builds on 1536-dim columns need >64MB maintenance_work_mem
        // (pgvector asks for ~78MB with lists=100); the Postgres default is 64MB.
        // Session-level SET needs no special privileges.
        DB::statement("SET maintenance_work_mem = '128MB'");

        // IVFFlat index on knowledge_base.embedding (up to 2000 dims — cosine similarity)
        // Note: IVFFlat requires > 0 rows; guard against missing column
        $hasKbEmbedding = DB::select(
            "SELECT 1 FROM information_schema.columns
             WHERE table_name = 'knowledge_base' AND column_name = 'embedding'
             LIMIT 1"
        );

        if (! empty($hasKbEmbedding)) {
            DB::statement(
                'CREATE INDEX IF NOT EXISTS knowledge_base_embedding_ivfflat_idx
                 ON knowledge_base
                 USING ivfflat (embedding vector_cosine_ops)
                 WITH (lists = 100)'
            );
        }

        // HNSW index on workflows.embedding if column exists
        $hasWorkflowEmbedding = DB::select(
            "SELECT 1 FROM information_schema.columns
             WHERE table_name = 'workflows' AND column_name = 'embedding'
             LIMIT 1"
        );

        if (! empty($hasWorkflowEmbedding)) {
            DB::statement(
                'CREATE INDEX IF NOT EXISTS workflows_embedding_hnsw_idx
                 ON workflows
                 USING hnsw (embedding vector_cosine_ops)
                 WITH (m = 16, ef_construction = 64)'
            );
        }

        DB::statement('RESET maintenance_work_mem');
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        try {
            DB::statement('DROP INDEX IF EXISTS knowledge_base_embedding_ivfflat_idx');
            DB::statement('DROP INDEX IF EXISTS workflows_embedding_hnsw_idx');
        } catch (Throwable) {
            // Ignore — pgvector may not be installed
        }
    }
};
