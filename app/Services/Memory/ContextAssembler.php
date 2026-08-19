<?php

namespace App\Services\Memory;

use App\Services\Knowledge\VectorStoreService;
use Illuminate\Support\Facades\Log;

/**
 * Single entry point for retrieving task context for an agent run.
 *
 * Vector-first: a cheap pgvector ANN lookup (no LLM). Only when vector hits are
 * thin does it supplement/fall back to VectorStoreService (PageIndex → ILIKE),
 * which costs an LLM reasoning call. So a well-populated memory store skips that
 * call entirely — the token win — while a sparse/cold store stays correct.
 *
 * Returns the SAME shape VectorStoreService::search returns, so it's a drop-in
 * for BaseAgent::buildInitialMessages:
 *   [{id, title, content, category, similarity}]
 */
class ContextAssembler
{
    /** Trust vector-only results (skip the costly PageIndex call) at/above this many hits. */
    private const VECTOR_TRUST_MIN = 3;

    public function __construct(
        private readonly MemoryEmbeddingService $memory,
        private readonly VectorStoreService     $knowledge,
    ) {}

    public function retrieve(?string $businessId, string $query, int $topK = 5, array $categories = []): array
    {
        $results = [];
        $seen    = [];

        // 1. Vector recall (tenant + shared), cheap, no LLM. $categories was
        // previously silently dropped here — MemoryEmbeddingService::search()
        // had no category column or parameter to apply it to, so once ≥3
        // vector hits came back (the common case once memory warms up), an
        // agent's retrieval was never actually scoped to its own category
        // (skill manifest, brand voice, ...) — just whatever ranked highest
        // on raw textual similarity against the whole tenant's memory.
        try {
            foreach ($this->memory->search($businessId, $query, $topK, $categories) as $hit) {
                $key = md5(mb_substr((string) $hit['content'], 0, 200, 'UTF-8'));
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $results[]  = [
                    'id'         => $hit['id'],
                    'title'      => ucfirst($hit['category'] ?? $hit['source_type']) . ' memory',
                    'content'    => $hit['content'],
                    'category'   => $hit['category'] ?? $hit['source_type'],
                    'similarity' => round((float) $hit['similarity'], 4),
                ];
            }
        } catch (\Throwable $e) {
            Log::info('[ContextAssembler] vector search failed: ' . $e->getMessage());
        }

        // Enough strong vector hits → trust them, skip the LLM retrieval call.
        $trustThreshold = min($topK, self::VECTOR_TRUST_MIN);
        if (count($results) >= $trustThreshold) {
            return array_slice($results, 0, $topK);
        }

        // 2. Thin/cold → supplement via the knowledge search (PageIndex → ILIKE).
        // $businessId is explicit here (not left to KnowledgeBase's own
        // TenantOrSharedScope) because this call runs inside a queue worker —
        // that scope is a deliberate no-op there (see its docblock), so
        // without this, an agent's fallback retrieval could surface another
        // tenant's manually-entered knowledge or GitHub-imported content.
        try {
            $need   = max(1, $topK - count($results)) + 2;
            $legacy = $this->knowledge->search($query, $need, null, $categories, $businessId);
            foreach ($legacy as $item) {
                $key = md5(mb_substr((string) ($item['content'] ?? ''), 0, 200, 'UTF-8'));
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $results[]  = $item;
                if (count($results) >= $topK) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            Log::info('[ContextAssembler] knowledge fallback failed: ' . $e->getMessage());
        }

        return array_slice($results, 0, $topK);
    }
}
