<?php

namespace App\Console\Commands;

use App\Models\KnowledgeBase;
use App\Services\LessonService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Autonomous knowledge-base de-duplication. Runs on a schedule so the system
 * keeps itself clean — no manual backend purging.
 *
 * Two passes:
 *   1. RESEARCH / document entries → collapse by source URL (and content hash):
 *      keep the newest copy per source, delete older duplicates + their chunks.
 *   2. LESSONS → cluster by token-overlap (Jaccard); within each cluster keep
 *      the most-reinforced (highest access_count, then longest) and delete the
 *      rest. Scoped per business + shared so we never merge across tenants.
 */
class DedupeKnowledgeCommand extends Command
{
    protected $signature = 'knowledge:dedupe {--dry : report only, delete nothing} {--threshold=0.5 : lesson similarity threshold}';
    protected $description = 'Detect and purge duplicate lessons and research entries automatically.';

    public function handle(LessonService $lessons): int
    {
        $dry       = (bool) $this->option('dry');
        $threshold = (float) $this->option('threshold');
        $removed   = 0;

        // ── Pass 1: research/document entries by source ──────────────────
        $docCategories = ['research'];
        $parents = KnowledgeBase::withoutGlobalScopes()
            ->whereIn('category', $docCategories)
            ->whereNull('parent_id')
            ->whereNotNull('source')
            ->orderByDesc('created_at')
            ->get(['id', 'source', 'business_id', 'created_at']);

        $seen = [];
        foreach ($parents as $p) {
            $key = ($p->business_id ?? 'shared') . '|' . $p->source;
            if (isset($seen[$key])) {
                // Older duplicate — delete it and its chunks.
                if (! $dry) {
                    KnowledgeBase::withoutGlobalScopes()
                        ->where('id', $p->id)->orWhere('parent_id', $p->id)
                        ->forceDelete();
                }
                $removed++;
                continue;
            }
            $seen[$key] = $p->id;
        }
        $this->info(($dry ? '[dry] ' : '') . "Research: collapsed duplicates by source → removed {$removed} document(s).");

        // ── Pass 2: lessons by semantic-ish overlap ──────────────────────
        $lessonRemoved = 0;
        // Group lessons by scope (business_id incl. null=shared) and cluster.
        $allLessons = KnowledgeBase::withoutGlobalScopes()
            ->where('category', 'lesson')
            ->get(['id', 'business_id', 'content', 'access_count']);

        $byScope = $allLessons->groupBy(fn ($l) => $l->business_id ?? 'shared');

        foreach ($byScope as $scopeLessons) {
            $items = $scopeLessons->values()->all();
            $n     = count($items);
            $keep  = array_fill(0, $n, true);

            for ($i = 0; $i < $n; $i++) {
                if (! $keep[$i]) continue;
                $tokI = $this->tokenSet($items[$i]->content);
                for ($j = $i + 1; $j < $n; $j++) {
                    if (! $keep[$j]) continue;
                    $sim = $this->jaccard($tokI, $this->tokenSet($items[$j]->content));
                    if ($sim >= $threshold) {
                        // Duplicate pair — drop the weaker (lower access_count,
                        // then shorter content). Keep i unless j is stronger.
                        $iStronger = [$items[$i]->access_count, strlen($items[$i]->content)]
                                   >= [$items[$j]->access_count, strlen($items[$j]->content)];
                        $drop = $iStronger ? $j : $i;
                        $keep[$drop] = false;
                        if (! $dry) {
                            KnowledgeBase::withoutGlobalScopes()->where('id', $items[$drop]->id)->forceDelete();
                        }
                        $lessonRemoved++;
                        if ($drop === $i) break; // i dropped — move to next i
                    }
                }
            }
        }
        $this->info(($dry ? '[dry] ' : '') . "Lessons: merged near-duplicates → removed {$lessonRemoved}.");

        // ── Pass 3: media assets — same subject photographed twice ───────
        $mediaRemoved = 0;
        $media = \App\Models\BusinessMediaAsset::withoutGlobalScopes()
            ->whereNotNull('ai_description')
            ->get(['id', 'business_id', 'ai_description', 'created_at']);
        foreach ($media->groupBy('business_id') as $group) {
            $items = $group->values()->all();
            $n     = count($items);
            $keep  = array_fill(0, $n, true);
            for ($i = 0; $i < $n; $i++) {
                if (! $keep[$i]) continue;
                $tokI = $this->tokenSet($items[$i]->ai_description);
                for ($j = $i + 1; $j < $n; $j++) {
                    if (! $keep[$j]) continue;
                    if ($this->jaccard($tokI, $this->tokenSet($items[$j]->ai_description)) >= 0.6) {
                        // Keep the older (first uploaded); drop the later dup.
                        $keep[$j] = false;
                        if (! $dry) {
                            \App\Models\BusinessMediaAsset::withoutGlobalScopes()->where('id', $items[$j]->id)->forceDelete();
                        }
                        $mediaRemoved++;
                    }
                }
            }
        }
        $this->info(($dry ? '[dry] ' : '') . "Media: collapsed duplicate photos → removed {$mediaRemoved}.");

        if (! $dry && ($removed + $lessonRemoved + $mediaRemoved) > 0) {
            Log::info('[knowledge:dedupe] purged', ['research' => $removed, 'lessons' => $lessonRemoved, 'media' => $mediaRemoved]);
        }

        $this->info('Done. Total removed: ' . ($removed + $lessonRemoved + $mediaRemoved));
        return self::SUCCESS;
    }

    private function tokenSet(string $text): array
    {
        static $stop = ['the','a','an','and','or','to','of','for','in','on','with','your','our','their','is','are','be','it','this','that','as','at','by','from','you','we','they','will','should','must','can','if','when','use','using','not','no','do','post','posts','content','social','media','patient','patients'];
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
}
