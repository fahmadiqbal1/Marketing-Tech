<?php

namespace App\Services\Memory;

use App\Services\AI\OpenAIService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Unified semantic memory over pgvector. Stores + retrieves embeddings for
 * knowledge, lessons, and profile facts so the agent loop can do one cheap ANN
 * lookup instead of an LLM "reason over the catalog" retrieval call.
 *
 * Tenant isolation is enforced in search(): (business_id = :tenant OR
 * business_id IS NULL) — own rows + shared skills, never another tenant's.
 *
 * Everything degrades gracefully: if pgvector or the embedding key is missing,
 * methods no-op/return [] and callers (ContextAssembler) fall back to PageIndex.
 */
class MemoryEmbeddingService
{
    private const DIM   = 1536;
    private const MODEL = 'text-embedding-3-small';

    private ?bool $availableCache = null;

    public function __construct(private readonly OpenAIService $openai) {}

    /** True when the pgvector-backed table + column actually exist. Memoized. */
    public function available(): bool
    {
        if ($this->availableCache !== null) {
            return $this->availableCache;
        }
        try {
            if (! Schema::hasTable('memory_embeddings')) {
                return $this->availableCache = false;
            }
            $col = DB::selectOne(
                "SELECT 1 AS ok FROM information_schema.columns
                 WHERE table_name = 'memory_embeddings' AND column_name = 'embedding' AND udt_name = 'vector'"
            );
            return $this->availableCache = ($col !== null);
        } catch (\Throwable) {
            return $this->availableCache = false;
        }
    }

    /** Embed text to a 1536-dim vector, or null on failure. */
    public function embed(string $text): ?array
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        try {
            $vec = $this->openai->embed(mb_substr($text, 0, 8000, 'UTF-8'), self::MODEL, self::DIM);
            return (is_array($vec) && count($vec) === self::DIM) ? $vec : null;
        } catch (\Throwable $e) {
            Log::info('[MemoryEmbedding] embed failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Store one memory. Idempotent via content_hash (per business + source_type).
     * Returns true when the row exists or was created.
     */
    public function remember(
        ?string $businessId,
        string  $sourceType,
        ?string $sourceId,
        string  $content,
        float   $importance = 0.5,
        ?string $category   = null,
    ): bool {
        $content = trim($content);
        if ($content === '' || ! $this->available()) {
            return false;
        }

        $hash = md5(($businessId ?? 'shared') . '|' . $sourceType . '|'
            . mb_substr(strtolower(preg_replace('/\s+/', ' ', $content)), 0, 1000, 'UTF-8'));

        try {
            if (DB::table('memory_embeddings')->where('content_hash', $hash)->exists()) {
                // Row already embedded from an earlier run that didn't carry
                // a category — backfill it now rather than skipping forever.
                if ($category !== null) {
                    DB::table('memory_embeddings')
                        ->where('content_hash', $hash)
                        ->whereNull('category')
                        ->update(['category' => $category]);
                }
                return true;
            }

            $vec = $this->embed($content);
            if ($vec === null) {
                return false;
            }

            DB::insert(
                'INSERT INTO memory_embeddings
                    (id, business_id, source_type, category, source_id, content, content_hash, importance, embedding, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?::vector, now())',
                [
                    (string) Str::uuid(),
                    $businessId,
                    $sourceType,
                    $category,
                    $sourceId,
                    mb_substr($content, 0, 8000, 'UTF-8'),
                    $hash,
                    $importance,
                    $this->literal($vec),
                ]
            );
            return true;
        } catch (\Throwable $e) {
            Log::info('[MemoryEmbedding] remember failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Cosine ANN search scoped to the tenant + shared rows, optionally
     * narrowed to a set of categories (see ContextAssembler::retrieve()'s
     * $categories — an agent's own type plus 'agent-skills'/'brand'/etc).
     * A row with no category (older data embedded before this existed, or a
     * source with no meaningful category) is never excluded by a category
     * filter — it competes on similarity alone rather than being hidden.
     *
     * @return array<int, array{id: string, content: string, source_type: string, category: ?string, similarity: float}>
     */
    public function search(?string $businessId, string $query, int $topK = 5, array $categories = []): array
    {
        if (trim($query) === '' || ! $this->available()) {
            return [];
        }
        $vec = $this->embed($query);
        if ($vec === null) {
            return [];
        }

        $literal = $this->literal($vec);

        try {
            // Binding order must match the SQL text left-to-right exactly:
            // literal (SELECT), businessId (WHERE), [categories (WHERE)],
            // literal (ORDER BY), topK (LIMIT).
            $categoryClause = '';
            $categoryBindings = [];
            if (! empty($categories)) {
                $placeholders     = implode(',', array_fill(0, count($categories), '?'));
                $categoryClause   = " AND (category IS NULL OR category IN ({$placeholders}))";
                $categoryBindings = $categories;
            }
            $bindings = [$literal, $businessId, ...$categoryBindings, $literal, $topK];

            $rows = DB::select(
                "SELECT id, content, source_type, category, 1 - (embedding <=> ?::vector) AS similarity
                 FROM memory_embeddings
                 WHERE embedding IS NOT NULL AND (business_id = ? OR business_id IS NULL)
                 {$categoryClause}
                 ORDER BY embedding <=> ?::vector
                 LIMIT ?",
                $bindings
            );

            $ids = array_map(fn ($r) => $r->id, $rows);
            if (! empty($ids)) {
                try {
                    DB::table('memory_embeddings')->whereIn('id', $ids)->update(['last_used_at' => now()]);
                } catch (\Throwable) {
                    // non-fatal
                }
            }

            return array_map(fn ($r) => [
                'id'          => $r->id,
                'content'     => $r->content,
                'source_type' => $r->source_type,
                'category'    => $r->category,
                'similarity'  => (float) $r->similarity,
            ], $rows);
        } catch (\Throwable $e) {
            Log::info('[MemoryEmbedding] search failed: ' . $e->getMessage());
            return [];
        }
    }

    /** Render a float vector as a pgvector text literal: [0.1,0.2,...]. */
    private function literal(array $vec): string
    {
        return '[' . implode(',', array_map(fn ($f) => (float) $f, $vec)) . ']';
    }
}
