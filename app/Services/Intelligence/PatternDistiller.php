<?php

namespace App\Services\Intelligence;

use App\Models\LearnedPattern;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Turns measured performance into evidence-linked, expiring recommendations.
 *
 * Three things this fixes about the previous "winning patterns" prompt text:
 *
 *  1. It was TENANT-BLIND — patterns were derived by agent_type across every
 *     client, so one client's winning hooks were taught to another's agents.
 *  2. It was TIMELESS — a pattern learned once was asserted forever, long after
 *     the evidence stopped being true.
 *  3. It was UNSUPPORTED — the prompt asserted a claim with no sample size,
 *     effect or confidence, so a model could not weigh it and a human could not
 *     audit it.
 */
class PatternDistiller
{
    /** How long a distilled pattern is asserted before it must be re-earned. */
    private const TTL_DAYS = 30;

    /** Below this many observations a difference is noise. */
    private const MIN_SAMPLES = 5;

    /** A pattern must beat the tenant's own baseline by this much to be claimed. */
    private const MIN_UPLIFT = 0.15;

    private const LOOKBACK_DAYS = 60;

    /**
     * Re-derive patterns for one tenant + agent type from measured performance.
     *
     * @return int patterns written or renewed
     */
    public function distil(?string $businessId, string $agentType): int
    {
        $rows = DB::table('content_variations as cv')
            ->join('agent_jobs as aj', 'aj.id', '=', 'cv.agent_job_id')
            ->join('content_performance as cp', 'cp.content_variation_id', '=', 'cv.id')
            ->where('aj.agent_type', $agentType)
            // The tenant filter that was missing.
            ->when($businessId, fn ($q) => $q->where('aj.business_id', $businessId))
            ->when(! $businessId, fn ($q) => $q->whereNull('aj.business_id'))
            ->where('cv.created_at', '>=', now()->subDays(self::LOOKBACK_DAYS))
            // Real metrics only — simulated numbers are not evidence.
            ->where('cp.source', 'real')
            ->get(['cv.id as variation_id', 'cv.metadata', 'cp.score', 'cp.ctr']);

        if ($rows->count() < self::MIN_SAMPLES) {
            return 0;
        }

        $baseline = $rows->avg('score');

        if (! $baseline || $baseline <= 0) {
            return 0;
        }

        $written = 0;

        foreach ($this->groupByTrait($rows) as $patternType => $groups) {
            foreach ($groups as $traitValue => $group) {
                if (count($group) < self::MIN_SAMPLES) {
                    continue;
                }

                $mean   = collect($group)->avg('score');
                $uplift = ($mean - $baseline) / $baseline;

                if ($uplift < self::MIN_UPLIFT) {
                    continue;
                }

                $this->upsert(
                    businessId:  $businessId,
                    agentType:   $agentType,
                    patternType: $patternType,
                    claim:       $this->claimFor($patternType, $traitValue),
                    evidence:    [
                        'sample_size'  => count($group),
                        'mean_score'   => round($mean, 3),
                        'baseline'     => round($baseline, 3),
                        'uplift'       => round($uplift, 3),
                        'effect'       => '+' . (int) round($uplift * 100) . '% vs baseline',
                        'variation_ids'=> collect($group)->pluck('variation_id')->take(20)->values()->all(),
                        'derived_at'   => now()->toIso8601String(),
                    ],
                    // More samples and a bigger effect earn more confidence,
                    // capped so a distilled pattern never reads as certainty.
                    confidence: min(0.9, 0.4 + (count($group) / 100) + min($uplift, 0.5)),
                );

                $written++;
            }
        }

        return $written;
    }

    /**
     * Active patterns for a tenant, rendered for prompt injection.
     * Returns '' when there is nothing currently supported by evidence — an
     * empty block is better than an outdated assertion.
     */
    public function activeFor(string $agentType, ?string $businessId): string
    {
        try {
            $patterns = LearnedPattern::query()
                ->where('agent_type', $agentType)
                ->forTenant($businessId)
                ->active()
                ->orderByDesc('confidence')
                ->limit(6)
                ->get();

            if ($patterns->isEmpty()) {
                return '';
            }

            return "WHAT HAS ACTUALLY WORKED FOR THIS CLIENT (evidence-backed, expires if not re-earned):\n"
                . $patterns->map->toPromptLine()->implode("\n")
                . "\nTreat these as evidence, not rules — a low sample size or small effect deserves less weight.";
        } catch (\Throwable $e) {
            Log::warning('PatternDistiller: could not load patterns', ['error' => $e->getMessage()]);

            return '';
        }
    }

    /** Retire patterns whose evidence has aged out. */
    public function expireStale(): int
    {
        return LearnedPattern::whereNull('superseded_at')
            ->where('expires_at', '<=', now())
            ->update(['superseded_at' => now()]);
    }

    // ── Internals ─────────────────────────────────────────────────

    /**
     * Group observations by the traits we can actually read off a variation.
     * Only traits the metadata really carries — no invented dimensions.
     *
     * @return array<string, array<string, list<object>>>
     */
    private function groupByTrait($rows): array
    {
        $out = ['hook' => [], 'format' => [], 'length' => []];

        foreach ($rows as $row) {
            $meta = is_array($row->metadata)
                ? $row->metadata
                : (json_decode($row->metadata ?? '{}', true) ?? []);

            foreach (['hook' => 'hook_type', 'format' => 'format'] as $patternType => $key) {
                $value = $meta[$key] ?? null;
                if (is_string($value) && $value !== '') {
                    $out[$patternType][$value][] = $row;
                }
            }

            if (isset($meta['length']) && is_numeric($meta['length'])) {
                $bucket = match (true) {
                    $meta['length'] < 120 => 'short (<120 chars)',
                    $meta['length'] < 400 => 'medium (120-400 chars)',
                    default               => 'long (400+ chars)',
                };
                $out['length'][$bucket][] = $row;
            }
        }

        return $out;
    }

    private function claimFor(string $patternType, string $traitValue): string
    {
        return match ($patternType) {
            'hook'   => "Posts opening with a \"{$traitValue}\" hook outperform this client's average.",
            'format' => "The \"{$traitValue}\" format outperforms this client's average.",
            'length' => "{$traitValue} posts outperform this client's average.",
            default  => "\"{$traitValue}\" outperforms this client's average.",
        };
    }

    private function upsert(
        ?string $businessId,
        string  $agentType,
        string  $patternType,
        string  $claim,
        array   $evidence,
        float   $confidence,
    ): void {
        LearnedPattern::updateOrCreate(
            [
                'business_id' => $businessId,
                'agent_type'  => $agentType,
                'claim_hash'  => hash('sha256', $claim),
            ],
            [
                'pattern_type'  => $patternType,
                'claim'         => $claim,
                'evidence'      => $evidence,
                'confidence'    => round($confidence, 2),
                // Renewal: fresh evidence pushes the expiry out again.
                'expires_at'    => now()->addDays(self::TTL_DAYS),
                'superseded_at' => null,
            ],
        );
    }
}
