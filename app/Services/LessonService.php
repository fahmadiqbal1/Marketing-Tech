<?php

namespace App\Services;

use App\Models\KnowledgeBase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * ReasoningBank — the self-improving memory layer.
 *
 * Stores concise, reusable "lessons" distilled from three signal sources:
 *   - mistakes (failed jobs / recurring errors)
 *   - owner feedback + corrections (the Telegram conversation)
 *   - content performance (winning / losing posts)
 *
 * Lessons live in the existing knowledge_base table under category='lesson'.
 * Retrieval uses the Postgres full-text index already on that table (no
 * embedding dependency — the vector column dimension doesn't match our models
 * and isn't used in the hot path).
 *
 * Tenant scoping:
 *   business_id = <id>  → private to that business
 *   business_id = NULL  → SHARED skill, applied to every business
 * recall() always returns both the business's own lessons AND shared ones, so
 * skills refined anywhere lift everyone, while private facts never leak.
 */
class LessonService
{
    private const CATEGORY = 'lesson';

    /**
     * Persist a distilled lesson. Deduplicates on normalised content.
     *
     * @param string|null $businessId  null = shared/global skill
     * @param string      $signalType  'mistake' | 'owner_feedback' | 'performance'
     */
    public function record(
        ?string $businessId,
        string  $signalType,
        string  $title,
        string  $lesson,
        array   $tags = [],
    ): ?KnowledgeBase {
        $lesson = trim($lesson);
        if ($lesson === '') {
            return null;
        }

        $normalised  = strtolower(preg_replace('/\s+/', ' ', $lesson));
        $contentHash = md5(($businessId ?? 'shared') . '|' . mb_substr($normalised, 0, 500));

        // 1) Exact-duplicate guard (byte-identical after normalisation).
        $existing = KnowledgeBase::withoutGlobalScopes()
            ->where('content_hash', $contentHash)
            ->first();
        if ($existing) {
            $existing->increment('access_count');
            return $existing;
        }

        // 2) SEMANTIC near-duplicate guard — if two links carry the same insight
        //    worded differently, absorb it once. We pull the closest existing
        //    lessons (full-text) and compare token overlap; >= threshold = dupe.
        if ($near = $this->findNearDuplicate($businessId, $lesson)) {
            $near->increment('access_count'); // reinforce instead of duplicate
            return $near;
        }

        try {
            return KnowledgeBase::withoutGlobalScopes()->create([
                'id'           => (string) Str::uuid(),
                'business_id'  => $businessId,
                'title'        => Str::limit($title, 180),
                'content'      => $lesson,
                'category'     => self::CATEGORY,
                'tags'         => array_values(array_unique(array_merge([$signalType], $tags))),
                'source'       => 'reasoningbank',
                'content_hash' => $contentHash,
                'access_count' => 0,
            ]);
        } catch (\Throwable $e) {
            Log::warning('[LessonService] record failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Retrieve the most relevant lessons for a context. Returns lesson strings.
     * Combines the business's own lessons with shared ones.
     */
    public function recall(?string $businessId, string $query, int $k = 6): array
    {
        $base = KnowledgeBase::withoutGlobalScopes()
            ->where('category', self::CATEGORY)
            ->where(function ($q) use ($businessId) {
                $q->whereNull('business_id'); // shared skills
                if ($businessId) {
                    $q->orWhere('business_id', $businessId); // + this tenant's
                }
            });

        $query = trim($query);
        $rows = null;

        if ($query !== '') {
            // Full-text relevance via the existing gin(to_tsvector) index.
            try {
                $rows = (clone $base)
                    ->whereRaw("to_tsvector('english', content) @@ plainto_tsquery('english', ?)", [$query])
                    ->orderByRaw("ts_rank(to_tsvector('english', content), plainto_tsquery('english', ?)) DESC", [$query])
                    ->limit($k)
                    ->get();
            } catch (\Throwable $e) {
                Log::info('[LessonService] FTS recall fell back to recency: ' . $e->getMessage());
            }
        }

        // Fallback / no-query: most-used + most-recent.
        if (! $rows || $rows->isEmpty()) {
            $rows = (clone $base)
                ->orderByDesc('access_count')
                ->orderByDesc('created_at')
                ->limit($k)
                ->get();
        }

        if ($rows->isNotEmpty()) {
            // Bump usage so popular lessons surface first over time.
            KnowledgeBase::withoutGlobalScopes()
                ->whereIn('id', $rows->pluck('id'))
                ->increment('access_count');
        }

        return $rows->map(fn ($r) => trim($r->content))->filter()->values()->all();
    }

    /**
     * Prompt-ready block of recalled lessons, or '' if none. Drop this into any
     * agent system prompt so the model applies what we've learned.
     */
    public function recallBlock(?string $businessId, string $query, int $k = 6): string
    {
        $lessons = $this->recall($businessId, $query, $k);
        if (empty($lessons)) {
            return '';
        }
        $lines = array_map(fn ($l) => '- ' . $l, $lessons);
        return "Lessons learned so far (apply these — they come from past results, "
             . "your own corrections, and what works across similar businesses):\n"
             . implode("\n", $lines);
    }

    /**
     * Find an existing lesson in scope that is semantically near-identical to a
     * candidate. Uses the Postgres full-text index to fetch the most lexically
     * related lessons, then a token Jaccard overlap to decide duplication.
     * No embeddings needed; fast for the lesson corpus size.
     */
    private function findNearDuplicate(?string $businessId, string $candidate): ?KnowledgeBase
    {
        $scope = KnowledgeBase::withoutGlobalScopes()
            ->where('category', self::CATEGORY)
            ->where(function ($q) use ($businessId) {
                $q->whereNull('business_id');
                if ($businessId) {
                    $q->orWhere('business_id', $businessId);
                }
            });

        // Candidate token set (used both for FTS query and Jaccard).
        $candTokens = $this->tokenSet($candidate);
        if (count($candTokens) < 3) {
            return null; // too short to judge
        }

        $rows = collect();
        try {
            $rows = (clone $scope)
                ->whereRaw("to_tsvector('english', content) @@ plainto_tsquery('english', ?)", [$candidate])
                ->limit(15)
                ->get(['id', 'content', 'access_count']);
        } catch (\Throwable) {
            // FTS unavailable — fall back to scanning the most recent lessons.
            $rows = (clone $scope)->latest('created_at')->limit(50)->get(['id', 'content', 'access_count']);
        }
        if ($rows->isEmpty()) {
            // Last resort: small corpus, compare against everything.
            $rows = (clone $scope)->limit(200)->get(['id', 'content', 'access_count']);
        }

        foreach ($rows as $row) {
            $sim = $this->jaccard($candTokens, $this->tokenSet((string) $row->content));
            if ($sim >= 0.55) {
                return $row;
            }
        }
        return null;
    }

    /** Lowercased, stop-word-stripped unique token set for overlap scoring. */
    private function tokenSet(string $text): array
    {
        static $stop = ['the','a','an','and','or','to','of','for','in','on','with','your','our','their','is','are','be','it','this','that','as','at','by','from','you','we','they','will','should','must','can','if','when','use','using','not','no','do'];
        $words = preg_split('/[^a-z0-9]+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_filter($words, fn ($w) => strlen($w) > 2 && ! in_array($w, $stop, true));
        return array_values(array_unique($words));
    }

    private function jaccard(array $a, array $b): float
    {
        if (empty($a) || empty($b)) return 0.0;
        $inter = count(array_intersect($a, $b));
        $union = count(array_unique(array_merge($a, $b)));
        return $union > 0 ? $inter / $union : 0.0;
    }

    /** Count of lessons in scope — for /profile-style status surfaces. */
    public function countFor(?string $businessId): array
    {
        $own = $businessId
            ? KnowledgeBase::withoutGlobalScopes()->where('category', self::CATEGORY)->where('business_id', $businessId)->count()
            : 0;
        $shared = KnowledgeBase::withoutGlobalScopes()->where('category', self::CATEGORY)->whereNull('business_id')->count();
        return ['own' => $own, 'shared' => $shared];
    }
}
