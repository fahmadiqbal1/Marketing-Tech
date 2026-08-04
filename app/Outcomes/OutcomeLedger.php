<?php

namespace App\Outcomes;

use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\OutcomeEvent;
use App\Models\PatientEnquiry;
use App\Models\Scopes\BusinessScope;
use Illuminate\Database\QueryException;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Append-only ledger of what marketing activity actually produced.
 *
 * Two rules the rest of the system depends on:
 *
 *  1. INGESTION IS IDEMPOTENT. Every event carries a deterministic dedupe_key,
 *     so re-running a metrics window (which FetchSocialMetrics does daily) can
 *     never double-count.
 *
 *  2. ATTRIBUTION IS HONEST. An outcome is credited to a campaign only when
 *     something actually links it — a declared reference, or a traceable post.
 *     Everything else is recorded with AttributionModel::None and shows up in
 *     business totals but never in a campaign's ROAS. Rollups report how much of
 *     the total was attributable so the number can be read with the right
 *     scepticism.
 */
class OutcomeLedger
{
    /** Below this, an attributed event is not counted toward campaign metrics. */
    public const MIN_CAMPAIGN_CONFIDENCE = 0.5;

    // ── Recording ─────────────────────────────────────────────────

    /**
     * Record one outcome event. Returns null when the event already exists —
     * a duplicate is a successful no-op, not an error.
     */
    public function record(
        string           $businessId,
        OutcomeStage     $stage,
        CarbonInterface  $occurredAt,
        string           $source,
        string           $dedupeKey,
        int              $quantity = 1,
        ?float           $valueUsd = null,
        AttributionModel $attribution = AttributionModel::None,
        ?float           $confidence = null,
        ?string          $campaignId = null,
        ?string          $contentCalendarId = null,
        ?string          $contentVariationId = null,
        ?string          $platform = null,
        ?string          $externalPostId = null,
        ?string          $sourceRef = null,
        array            $metadata = [],
    ): ?OutcomeEvent {
        // An unattributable event must not carry a campaign link — otherwise
        // "unattributed" leaks into campaign rollups through the back door.
        if (! $attribution->canCreditACampaign()) {
            $campaignId = null;
        }

        try {
            return DB::transaction(fn () => OutcomeEvent::withoutGlobalScope(BusinessScope::class)->create([
                'business_id'          => $businessId,
                'stage'                => $stage->value,
                'campaign_id'          => $campaignId,
                'content_calendar_id'  => $contentCalendarId,
                'content_variation_id' => $contentVariationId,
                'platform'             => $platform,
                'external_post_id'     => $externalPostId,
                'quantity'             => $quantity,
                'value_usd'            => $valueUsd,
                'attribution_model'    => $attribution->value,
                'confidence'           => $confidence ?? $attribution->baseConfidence(),
                'source'               => $source,
                'source_ref'           => $sourceRef,
                'occurred_at'          => $occurredAt,
                'metadata'             => $metadata,
                'dedupe_key'           => $dedupeKey,
            ]));
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505' || str_contains($e->getMessage(), 'Unique')) {
                return null; // already ledgered
            }

            throw $e;
        }
    }

    // ── Ingestion from real sources ───────────────────────────────

    /**
     * Platform activity → impression / click / conversion events.
     *
     * Reads content_performance (populated by FetchSocialMetrics) and walks
     * variation → calendar entry → campaign, so activity inherits whatever
     * campaign link the content itself has. That link is a real one, hence
     * Declared attribution.
     *
     * @return int events written
     */
    public function ingestContentPerformance(Business $business, CarbonInterface $from, CarbonInterface $to): int
    {
        $rows = DB::table('content_performance as cp')
            ->join('content_variations as cv', 'cv.id', '=', 'cp.content_variation_id')
            ->join('agent_jobs as aj', 'aj.id', '=', 'cv.agent_job_id')
            ->leftJoin('content_calendar as cc', 'cc.content_variation_id', '=', 'cv.id')
            ->where('aj.business_id', $business->id)
            ->whereBetween('cp.recorded_at', [$from, $to])
            ->select([
                'cp.id as perf_id', 'cp.impressions', 'cp.clicks', 'cp.conversions',
                'cp.source', 'cp.recorded_at', 'cp.content_variation_id',
                'cc.id as calendar_id', 'cc.campaign_id', 'cc.platform', 'cc.external_post_id',
            ])
            ->get();

        $written = 0;

        foreach ($rows as $row) {
            $occurredAt = \Illuminate\Support\Carbon::parse($row->recorded_at);

            // Simulated metrics are recorded but must never look like evidence.
            $isReal      = ($row->source ?? 'real') === 'real';
            $attribution = $row->campaign_id
                ? AttributionModel::Declared
                : AttributionModel::None;
            $confidence  = $isReal ? null : 0.10;

            $stages = [
                [OutcomeStage::Impression, (int) $row->impressions],
                [OutcomeStage::Click,      (int) $row->clicks],
                [OutcomeStage::Conversion, (int) $row->conversions],
            ];

            foreach ($stages as [$stage, $quantity]) {
                if ($quantity <= 0) {
                    continue;
                }

                $event = $this->record(
                    businessId:         $business->id,
                    stage:              $stage,
                    occurredAt:         $occurredAt,
                    source:             $isReal ? 'platform_api' : 'inferred',
                    dedupeKey:          "cp:{$row->perf_id}:{$stage->value}",
                    quantity:           $quantity,
                    attribution:        $attribution,
                    confidence:         $confidence,
                    campaignId:         $row->campaign_id,
                    contentCalendarId:  $row->calendar_id,
                    contentVariationId: $row->content_variation_id,
                    platform:           $row->platform,
                    externalPostId:     $row->external_post_id,
                    sourceRef:          (string) $row->perf_id,
                    metadata:           ['simulated' => ! $isReal],
                );

                if ($event) {
                    $written++;
                }
            }
        }

        return $written;
    }

    /**
     * Enquiries → lead events.
     *
     * PatientEnquiry is this platform's real lead record. `source` /
     * `source_ref` sometimes name where the enquiry came from; when that maps
     * to a campaign we credit it as Declared, otherwise the lead is ledgered
     * unattributed. Guessing here would quietly invent ROAS.
     */
    public function ingestEnquiries(Business $business, CarbonInterface $from, CarbonInterface $to): int
    {
        $enquiries = PatientEnquiry::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $business->id)
            ->whereBetween('created_at', [$from, $to])
            ->get();

        $written = 0;

        foreach ($enquiries as $enquiry) {
            [$campaignId, $attribution] = $this->resolveEnquiryAttribution($business, $enquiry);

            $event = $this->record(
                businessId:  $business->id,
                stage:       $this->enquiryStage($enquiry),
                occurredAt:  $enquiry->created_at,
                source:      'intake_form',
                dedupeKey:   "enquiry:{$enquiry->id}",
                attribution: $attribution,
                campaignId:  $campaignId,
                sourceRef:   $enquiry->source_ref ?: $enquiry->source,
                metadata:    ['interest' => $enquiry->interest, 'status' => $enquiry->status],
            );

            if ($event) {
                $written++;
            }
        }

        return $written;
    }

    /**
     * A converted enquiry is a stronger outcome than a raw one. Only statuses
     * the app actually sets are mapped; anything else stays a plain lead.
     */
    private function enquiryStage(PatientEnquiry $enquiry): OutcomeStage
    {
        return match ((string) $enquiry->status) {
            'converted', 'booked', 'won' => OutcomeStage::Conversion,
            'qualified', 'contacted'     => OutcomeStage::QualifiedLead,
            default                      => OutcomeStage::Lead,
        };
    }

    /**
     * @return array{0: ?string, 1: AttributionModel}
     */
    private function resolveEnquiryAttribution(Business $business, PatientEnquiry $enquiry): array
    {
        $ref = trim((string) ($enquiry->source_ref ?? ''));

        // A source_ref that IS a campaign id is a declared attribution.
        if ($ref !== '' && \Illuminate\Support\Str::isUuid($ref)) {
            $exists = \App\Models\Campaign::withoutGlobalScope(BusinessScope::class)
                ->where('id', $ref)
                ->where('business_id', $business->id)
                ->exists();

            if ($exists) {
                return [$ref, AttributionModel::Declared];
            }
        }

        return [null, AttributionModel::None];
    }

    /** Marketing spend recorded against the business (AI cost is a real cost). */
    public function ingestAiSpend(Business $business, CarbonInterface $from, CarbonInterface $to): int
    {
        $total = (float) DB::table('ai_usage')
            ->where('business_id', $business->id)
            ->whereBetween('created_at', [$from, $to])
            ->sum('cost_usd');

        if ($total <= 0) {
            return 0;
        }

        $event = $this->record(
            businessId:  $business->id,
            stage:       OutcomeStage::Spend,
            occurredAt:  $to,
            source:      'platform_api',
            dedupeKey:   "aispend:{$business->id}:{$from->toDateString()}:{$to->toDateString()}",
            valueUsd:    round($total, 2),
            attribution: AttributionModel::None,
            metadata:    ['kind' => 'ai_cost'],
        );

        return $event ? 1 : 0;
    }

    public function ingestAll(Business $business, CarbonInterface $from, CarbonInterface $to): array
    {
        return [
            'performance' => $this->safely(fn () => $this->ingestContentPerformance($business, $from, $to), 'content_performance'),
            'enquiries'   => $this->safely(fn () => $this->ingestEnquiries($business, $from, $to), 'enquiries'),
            'ai_spend'    => $this->safely(fn () => $this->ingestAiSpend($business, $from, $to), 'ai_spend'),
        ];
    }

    private function safely(callable $fn, string $label): int
    {
        try {
            return (int) $fn();
        } catch (\Throwable $e) {
            Log::warning("OutcomeLedger: {$label} ingestion failed", ['error' => $e->getMessage()]);

            return 0;
        }
    }

    // ── Rollups ───────────────────────────────────────────────────

    /**
     * Business-level outcome summary for a window.
     *
     * Reports both the raw totals and how much of the outcome side was actually
     * attributable, plus explicit caveats — so nobody reads a ROAS that rests on
     * three unattributed leads as if it were measured.
     */
    public function rollup(Business $business, CarbonInterface $from, CarbonInterface $to, ?string $campaignId = null): array
    {
        $base = fn () => OutcomeEvent::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $business->id)
            ->between($from, $to)
            ->when($campaignId, fn ($q) => $q->where('campaign_id', $campaignId));

        $qty = fn (OutcomeStage $stage) => (int) $base()->stage($stage)->sum('quantity');
        $val = fn (OutcomeStage $stage) => (float) $base()->stage($stage)->sum('value_usd');

        $impressions = $qty(OutcomeStage::Impression);
        $clicks      = $qty(OutcomeStage::Click);
        $leads       = $qty(OutcomeStage::Lead) + $qty(OutcomeStage::QualifiedLead);
        $conversions = $qty(OutcomeStage::Conversion);
        $revenue     = $val(OutcomeStage::Revenue);
        $spend       = $val(OutcomeStage::Spend);

        // How much of the outcome side can actually be tied to marketing.
        $outcomeStages = [
            OutcomeStage::Lead->value,
            OutcomeStage::QualifiedLead->value,
            OutcomeStage::Conversion->value,
        ];

        $outcomeTotal = (int) $base()->whereIn('stage', $outcomeStages)->sum('quantity');
        $attributed   = (int) $base()->whereIn('stage', $outcomeStages)
            ->attributable(self::MIN_CAMPAIGN_CONFIDENCE)->sum('quantity');

        $coverage = $outcomeTotal > 0 ? round($attributed / $outcomeTotal, 2) : 0.0;

        $metrics = [
            'impressions' => $impressions,
            'clicks'      => $clicks,
            'leads'       => $leads,
            'conversions' => $conversions,
            'revenue_usd' => round($revenue, 2),
            'spend_usd'   => round($spend, 2),
            'ctr'         => $impressions > 0 ? round($clicks / $impressions * 100, 2) : null,
            'cpl_usd'     => $leads > 0 && $spend > 0 ? round($spend / $leads, 2) : null,
            'cac_usd'     => $conversions > 0 && $spend > 0 ? round($spend / $conversions, 2) : null,
            'roas'        => $spend > 0 && $revenue > 0 ? round($revenue / $spend, 2) : null,
            'conversion_rate' => $leads > 0 ? round($conversions / $leads * 100, 2) : null,
        ];

        return [
            'period'              => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'campaign_id'         => $campaignId,
            'metrics'             => $metrics,
            'attribution'         => [
                'outcome_events'     => $outcomeTotal,
                'attributed_events'  => $attributed,
                'coverage'           => $coverage,
                'min_confidence'     => self::MIN_CAMPAIGN_CONFIDENCE,
            ],
            'caveats'             => $this->caveats($metrics, $coverage, $outcomeTotal, $base),
        ];
    }

    /**
     * Say plainly why a number should not be trusted. The audit's whole
     * complaint about the old loop was that it reported activity as if it were
     * outcome; a rollup that cannot support a claim must decline to make it.
     *
     * @return list<string>
     */
    private function caveats(array $m, float $coverage, int $outcomeTotal, callable $base): array
    {
        $out = [];

        if ($outcomeTotal === 0) {
            $out[] = 'No leads or conversions were recorded in this window — impressions and clicks alone cannot show business impact.';
        } elseif ($coverage < 0.5) {
            $out[] = sprintf(
                'Only %d%% of outcomes could be attributed to a campaign; the rest arrived without a campaign reference.',
                (int) round($coverage * 100),
            );
        }

        if ($m['revenue_usd'] <= 0 && $m['conversions'] > 0) {
            $out[] = 'Conversions were recorded but no revenue — ROAS cannot be calculated until revenue is entered.';
        }

        if ($m['spend_usd'] <= 0) {
            $out[] = 'No spend recorded, so cost-per-lead and CAC are unavailable.';
        }

        $simulated = (int) $base()->where('metadata->simulated', true)->count();
        if ($simulated > 0) {
            $out[] = "{$simulated} event(s) came from simulated metrics and are not evidence.";
        }

        return $out;
    }

    /** Per-campaign rollups, best business outcome first. */
    public function byCampaign(Business $business, CarbonInterface $from, CarbonInterface $to): array
    {
        $campaignIds = OutcomeEvent::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $business->id)
            ->between($from, $to)
            ->whereNotNull('campaign_id')
            ->distinct()
            ->pluck('campaign_id');

        $names = \App\Models\Campaign::withoutGlobalScope(BusinessScope::class)
            ->whereIn('id', $campaignIds)
            ->pluck('name', 'id');

        return collect($campaignIds)
            ->map(fn ($id) => [
                'campaign_id' => $id,
                'name'        => $names[$id] ?? '(deleted campaign)',
            ] + $this->rollup($business, $from, $to, $id))
            ->sortByDesc(fn ($r) => [$r['metrics']['conversions'], $r['metrics']['leads'], $r['metrics']['clicks']])
            ->values()
            ->all();
    }
}
