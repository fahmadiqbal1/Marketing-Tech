<?php

namespace App\Outcomes;

use App\Models\Business;
use App\Models\OutcomeEvent;
use App\Models\Scopes\BusinessScope;
use Illuminate\Support\Carbon;

/**
 * "Portfolio strategist: reallocates operator attention by expected value and
 * risk."
 *
 * An operator with six clients and two hours has to choose. Severity ordering
 * answers "what is most broken"; it does not answer "where does my next hour
 * earn the most". This estimates the value at stake behind each call on the
 * operator's attention, from that client's OWN measured economics.
 *
 * The honesty constraint: a monetary estimate is only produced when the ledger
 * actually contains revenue and conversions for that client. Otherwise the item
 * keeps its severity ordering and is labelled `basis: severity` — an invented
 * dollar figure would be worse than no figure, because it would silently
 * reorder the operator's day around a number nobody measured.
 */
class ExpectedValueRanker
{
    /** How far back to read a client's economics. */
    private const LOOKBACK_DAYS = 90;

    /** Below this many conversions the per-conversion value is not stable. */
    private const MIN_CONVERSIONS = 3;

    /**
     * A client's measured unit economics, or nulls when unmeasured.
     *
     * @return array{revenue_per_conversion: ?float, conversions_per_post: ?float, measured: bool}
     */
    public function economics(Business $business): array
    {
        $from = Carbon::now()->subDays(self::LOOKBACK_DAYS);
        $to   = Carbon::now();

        $base = fn () => OutcomeEvent::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $business->id)
            ->between($from, $to);

        $conversions = (int) $base()->stage(OutcomeStage::Conversion)->sum('quantity');
        $revenue     = (float) $base()->stage(OutcomeStage::Revenue)->sum('value_usd');

        if ($conversions < self::MIN_CONVERSIONS || $revenue <= 0) {
            return ['revenue_per_conversion' => null, 'conversions_per_post' => null, 'measured' => false];
        }

        $publishedPosts = \App\Models\ContentCalendar::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $business->id)
            ->where('status', 'published')
            ->whereBetween('published_at', [$from, $to])
            ->count();

        return [
            'revenue_per_conversion' => round($revenue / $conversions, 2),
            'conversions_per_post'   => $publishedPosts > 0 ? round($conversions / $publishedPosts, 3) : null,
            'measured'               => true,
        ];
    }

    /**
     * Value at stake behind one call on the operator's attention.
     *
     * @param  string $kind  pending_approvals | quiet_client | blocked_publishing
     * @param  int    $units how many items / posts the estimate covers
     * @return array{value_usd: ?float, basis: string, explanation: string}
     */
    public function valueAtStake(Business $business, string $kind, int $units): array
    {
        $econ = $this->economics($business);

        if (! $econ['measured'] || $econ['conversions_per_post'] === null) {
            return [
                'value_usd'   => null,
                'basis'       => 'severity',
                'explanation' => 'No measured revenue per conversion for this client yet — ranked by severity, not value.',
            ];
        }

        $perPost = $econ['conversions_per_post'] * $econ['revenue_per_conversion'];
        $value   = round($perPost * max(0, $units), 2);

        return [
            'value_usd'   => $value,
            'basis'       => 'measured',
            'explanation' => sprintf(
                '%d item(s) × %.2f conversions/post × $%s per conversion, from this client\'s last %d days.',
                $units,
                $econ['conversions_per_post'],
                number_format($econ['revenue_per_conversion'], 2),
                self::LOOKBACK_DAYS,
            ),
        ];
    }

    /**
     * Order attention items by expected value where measured, severity otherwise.
     *
     * Measured items sort above unmeasured ones of the same severity — not
     * because they matter more, but because they are the ones the operator can
     * reason about with a number.
     *
     * @param  list<array> $items each with severity, priority, and optional value_usd
     * @return list<array>
     */
    public function rank(array $items): array
    {
        $severityWeight = ['error' => 3, 'warning' => 2, 'info' => 1];

        usort($items, function ($a, $b) use ($severityWeight) {
            // Risk first: a broken integration outranks a lucrative opportunity,
            // because the downside is already happening.
            $sev = ($severityWeight[$b['severity']] ?? 0) <=> ($severityWeight[$a['severity']] ?? 0);
            if ($sev !== 0) {
                return $sev;
            }

            $av = $a['value_usd'] ?? null;
            $bv = $b['value_usd'] ?? null;

            if ($av !== null && $bv !== null) {
                return $bv <=> $av;
            }

            // A measured item beats an unmeasured one at the same severity.
            if ($av !== null xor $bv !== null) {
                return $av !== null ? -1 : 1;
            }

            return ($b['priority'] ?? 0) <=> ($a['priority'] ?? 0);
        });

        return array_values($items);
    }
}
