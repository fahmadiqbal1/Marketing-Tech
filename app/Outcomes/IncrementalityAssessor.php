<?php

namespace App\Outcomes;

use App\Models\Business;
use App\Models\OutcomeEvent;
use App\Models\Scopes\BusinessScope;
use Carbon\CarbonInterface;

/**
 * "Causal learning layer: separates correlation from incremental lift WHERE
 * DATA PERMITS."
 *
 * The load-bearing clause is "where data permits", and for a small agency it
 * usually does not. So this is built primarily as a GUARD: its main job is to
 * say, in plain language, that a difference is not evidence of lift — and to
 * refuse the causal claim rather than dress a correlation up as one.
 *
 * It reports incremental lift only when there is a genuine comparison (a
 * declared holdout, or a clean before/after with enough volume) and the
 * difference clears a two-proportion z-test. Otherwise it returns
 * `verdict: insufficient_evidence` with what is missing.
 *
 * This is deliberately conservative. An agency that tells a client "this
 * campaign caused 40 bookings" on the strength of a correlation will eventually
 * be found out; one that says "we cannot separate this from the baseline yet"
 * keeps its credibility.
 */
class IncrementalityAssessor
{
    public const VERDICT_LIFT        = 'lift';
    public const VERDICT_NO_LIFT     = 'no_lift';
    public const VERDICT_INSUFFICIENT = 'insufficient_evidence';

    /** Below this many exposures per arm, nothing can be concluded. */
    private const MIN_PER_ARM = 100;

    /** Below this many conversions total, nothing can be concluded. */
    private const MIN_CONVERSIONS = 10;

    /** Two-sided z at ~95% confidence. */
    private const Z_95 = 1.96;

    /**
     * Compare a campaign's period against the equivalent period before it ran.
     *
     * A before/after comparison is the weakest usable design — it cannot rule
     * out seasonality or anything else that changed at the same time — so the
     * verdict always carries that caveat even when the numbers clear the test.
     *
     * @return array{verdict: string, lift: ?float, confidence: ?float, caveats: list<string>, arms: array}
     */
    public function beforeAfter(
        Business        $business,
        CarbonInterface $from,
        CarbonInterface $to,
        ?string         $campaignId = null,
    ): array {
        $days   = max(1, (int) abs($from->diffInDays($to)));
        $priorTo   = (clone $from);
        $priorFrom = (clone $from)->subDays($days);

        $treatment = $this->arm($business, $from, $to, $campaignId);
        $control   = $this->arm($business, $priorFrom, $priorTo, $campaignId);

        return $this->judge(
            treatment: $treatment,
            control:   $control,
            design:    'before/after',
            extraCaveats: [
                'A before/after comparison cannot rule out seasonality or other changes that happened at the same time.',
            ],
        );
    }

    /**
     * Compare two explicitly-declared arms — a real holdout.
     *
     * `metadata.arm` on the outcome events is what makes this a controlled
     * comparison rather than a story told after the fact.
     */
    public function holdout(
        Business        $business,
        CarbonInterface $from,
        CarbonInterface $to,
        string          $treatmentArm = 'treatment',
        string          $controlArm = 'control',
    ): array {
        return $this->judge(
            treatment: $this->arm($business, $from, $to, null, $treatmentArm),
            control:   $this->arm($business, $from, $to, null, $controlArm),
            design:    'declared holdout',
        );
    }

    // ── Internals ─────────────────────────────────────────────────

    /**
     * @return array{exposures: int, conversions: int, rate: ?float}
     */
    private function arm(
        Business        $business,
        CarbonInterface $from,
        CarbonInterface $to,
        ?string         $campaignId = null,
        ?string         $armLabel = null,
    ): array {
        $base = fn () => OutcomeEvent::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $business->id)
            ->between($from, $to)
            ->when($campaignId, fn ($q) => $q->where('campaign_id', $campaignId))
            ->when($armLabel, fn ($q) => $q->where('metadata->arm', $armLabel));

        // Clicks are the exposure denominator: the population that had a real
        // chance to convert. Impressions overstate it badly.
        $exposures   = (int) $base()->stage(OutcomeStage::Click)->sum('quantity');
        $conversions = (int) $base()->stage(OutcomeStage::Conversion)->sum('quantity');

        return [
            'exposures'   => $exposures,
            'conversions' => $conversions,
            'rate'        => $exposures > 0 ? $conversions / $exposures : null,
        ];
    }

    private function judge(array $treatment, array $control, string $design, array $extraCaveats = []): array
    {
        $caveats = $extraCaveats;

        $totalConversions = $treatment['conversions'] + $control['conversions'];

        // ── Refusals ──────────────────────────────────────────────
        if ($treatment['exposures'] < self::MIN_PER_ARM || $control['exposures'] < self::MIN_PER_ARM) {
            $caveats[] = sprintf(
                'Each arm needs at least %d clicks to compare; this has %d and %d.',
                self::MIN_PER_ARM,
                $treatment['exposures'],
                $control['exposures'],
            );

            return $this->insufficient($treatment, $control, $design, $caveats);
        }

        if ($totalConversions < self::MIN_CONVERSIONS) {
            $caveats[] = sprintf(
                'Only %d conversion(s) across both arms; at least %d are needed before a difference means anything.',
                $totalConversions,
                self::MIN_CONVERSIONS,
            );

            return $this->insufficient($treatment, $control, $design, $caveats);
        }

        // ── Two-proportion z-test ─────────────────────────────────
        $p1 = $treatment['rate'];
        $p2 = $control['rate'];
        $n1 = $treatment['exposures'];
        $n2 = $control['exposures'];

        $pooled = ($treatment['conversions'] + $control['conversions']) / ($n1 + $n2);
        $se     = sqrt($pooled * (1 - $pooled) * (1 / $n1 + 1 / $n2));

        if ($se <= 0.0) {
            $caveats[] = 'The two arms are identical; there is nothing to test.';

            return $this->insufficient($treatment, $control, $design, $caveats);
        }

        $z          = ($p1 - $p2) / $se;
        $significant = abs($z) >= self::Z_95;
        $lift        = $p2 > 0 ? ($p1 - $p2) / $p2 : null;

        if (! $significant) {
            $caveats[] = 'The difference is within what chance alone would produce at this sample size.';
        }

        return [
            'verdict'    => $significant
                ? ($p1 > $p2 ? self::VERDICT_LIFT : self::VERDICT_NO_LIFT)
                : self::VERDICT_NO_LIFT,
            'design'     => $design,
            'lift'       => $lift === null ? null : round($lift, 3),
            'confidence' => $significant ? 0.95 : null,
            'z'          => round($z, 2),
            'arms'       => ['treatment' => $treatment, 'control' => $control],
            'caveats'    => $caveats,
            'statement'  => $this->statement($significant, $p1 > $p2, $lift, $design),
        ];
    }

    private function insufficient(array $treatment, array $control, string $design, array $caveats): array
    {
        return [
            'verdict'    => self::VERDICT_INSUFFICIENT,
            'design'     => $design,
            'lift'       => null,
            'confidence' => null,
            'z'          => null,
            'arms'       => ['treatment' => $treatment, 'control' => $control],
            'caveats'    => $caveats,
            'statement'  => 'Not enough data to say whether this caused anything. Any difference here is a correlation, not measured lift.',
        ];
    }

    private function statement(bool $significant, bool $positive, ?float $lift, string $design): string
    {
        if (! $significant) {
            return 'No measurable lift. The difference between the two periods is not distinguishable from chance.';
        }

        $pct       = $lift === null ? null : (int) round(abs($lift) * 100);
        $direction = $positive ? 'higher' : 'lower';

        return sprintf(
            'Conversion rate was %s%s than the comparison arm, beyond what chance explains (95%% confidence, %s design).',
            $pct !== null ? "{$pct}% " : '',
            $direction,
            $design,
        );
    }
}
