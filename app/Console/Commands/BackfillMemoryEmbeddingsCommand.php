<?php

namespace App\Console\Commands;

use App\Models\KnowledgeBase;
use App\Services\Memory\MemoryEmbeddingService;
use Illuminate\Console\Command;

/**
 * Populate memory_embeddings (pgvector) from existing knowledge_base entries and
 * lessons. Idempotent — content_hash dedupe means it can run on a schedule to
 * pick up newly-stored knowledge/lessons without re-embedding what's already in.
 *
 * Carries each row's business_id so tenant isolation holds (lessons stay scoped;
 * shared/global rows are business_id NULL and visible to everyone).
 */
class BackfillMemoryEmbeddingsCommand extends Command
{
    protected $signature   = 'memory:backfill-embeddings {--limit=500 : Max parent rows to process this run}';
    protected $description = 'Embed knowledge_base entries + lessons into pgvector memory (idempotent).';

    public function handle(MemoryEmbeddingService $memory): int
    {
        if (! $memory->available()) {
            $this->warn('pgvector memory_embeddings unavailable — run the migration first. Skipping.');
            return self::SUCCESS;
        }

        $limit   = max(1, (int) $this->option('limit'));
        $done    = 0;
        $skipped = 0;

        KnowledgeBase::withoutGlobalScopes()
            ->whereNull('parent_id')               // parents only (full docs, not chunk fragments)
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get(['id', 'title', 'content', 'category', 'business_id'])
            ->each(function (KnowledgeBase $row) use ($memory, &$done, &$skipped) {
                $type    = ($row->category === 'lesson') ? 'lesson' : 'knowledge';
                $content = trim(($row->title ? $row->title . "\n" : '') . (string) $row->content);
                if ($content === '') {
                    $skipped++;
                    return;
                }
                $ok = $memory->remember(
                    businessId: $row->business_id ?? null,
                    sourceType: $type,
                    sourceId:   $row->id,
                    content:    $content,
                    importance: $type === 'lesson' ? 0.7 : 0.5,
                    // The real category (e.g. 'agent-skills', 'brand',
                    // 'content') — source_type above only ever collapsed
                    // this to a coarse knowledge|lesson bucket, which is
                    // what left ContextAssembler's $categories filter with
                    // nothing to match against.
                    category: $row->category,
                );
                $ok ? $done++ : $skipped++;
            });

        $this->info("Memory backfill complete: embedded/kept {$done}, skipped {$skipped}.");
        return self::SUCCESS;
    }
}
