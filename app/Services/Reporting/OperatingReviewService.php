<?php

namespace App\Services\Reporting;

use App\Governance\ClientReadinessService;
use App\Models\AgentJob;
use App\Models\Business;
use App\Models\Campaign;
use App\Models\ContentCalendar;
use App\Models\ExecutionReceipt;
use App\Models\OperatingReview;
use App\Models\Scopes\BusinessScope;
use App\Models\SocialAccount;
use App\Models\Workflow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Builds the weekly operating review the audit asks for:
 *
 *   objective vs actual · what shipped and what failed · winners and losers ·
 *   spend and AI cost · risks and expiring credentials · recommended next
 *   actions · decisions awaiting approval
 *
 * Every number here is a real query. The headline and recommendations are
 * derived deterministically from those numbers rather than written by a model —
 * a report whose prose can drift from its own figures is worse than no report,
 * and this one has to be safe to send to a client without being re-read.
 */
class OperatingReviewService
{
    public function __construct(
        private readonly ClientReadinessService $readiness,
        private readonly \App\Outcomes\OutcomeLedger $ledger,
        private readonly \App\Outcomes\IncrementalityAssessor $incrementality,
    ) {}

    /** The week that just ended (Mon–Sun) as of $asOf. */
    public function lastCompleteWeek(?CarbonImmutable $asOf = null): array
    {
        $asOf  = $asOf ?? CarbonImmutable::now();
        $start = $asOf->startOfWeek()->subWeek();

        return [$start, $start->addDays(6)];
    }

    // ── Per client ────────────────────────────────────────────────

    public function generateForBusiness(Business $business, CarbonImmutable $start, CarbonImmutable $end): OperatingReview
    {
        $data = $this->measure($business, $start, $end);

        $recommendations = $this->recommend($data, $business);

        return $this->persist($business->id, $start, $end, $this->headline($data, $business->name), $data, $recommendations);
    }

    /**
     * @return array<string, mixed>
     */
    private function measure(Business $business, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $from = $start->startOfDay();
        $to   = $end->endOfDay();

        // Fresh builder per use — Eloquent builders are stateful.
        $calendar = fn () => ContentCalendar::withoutGlobalScope(BusinessScope::class)->where('business_id', $business->id);

        $publishedCount = $calendar()->where('status', 'published')->whereBetween('published_at', [$from, $to])->count();
        $failedCount    = $calendar()->where('status', 'failed')->whereBetween('updated_at', [$from, $to])->count();
        $rejectedCount  = $calendar()->where('moderation_status', 'rejected')->whereBetween('updated_at', [$from, $to])->count();
        $awaiting       = $calendar()->where('moderation_status', 'pending')->count();

        $byPlatform = $calendar()
            ->where('status', 'published')
            ->whereBetween('published_at', [$from, $to])
            ->select('platform', DB::raw('count(*) as n'))
            ->groupBy('platform')
            ->pluck('n', 'platform')
            ->all();

        $agentJobs = AgentJob::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $business->id)
            ->whereBetween('created_at', [$from, $to]);

        $jobsRun    = (clone $agentJobs)->count();
        $jobsFailed = (clone $agentJobs)->where('status', 'failed')->count();

        $workflowsFailed = Workflow::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $business->id)
            ->where('status', Workflow::STATUS_FAILED)
            ->whereBetween('updated_at', [$from, $to])
            ->count();

        $aiSpend = (float) DB::table('ai_usage')
            ->where('business_id', $business->id)
            ->whereBetween('created_at', [$from, $to])
            ->sum('cost_usd');

        $aiSpendPrior = (float) DB::table('ai_usage')
            ->where('business_id', $business->id)
            ->whereBetween('created_at', [$from->subWeek(), $to->subWeek()])
            ->sum('cost_usd');

        $publishedPrior = $calendar()
            ->where('status', 'published')
            ->whereBetween('published_at', [$from->subWeek(), $to->subWeek()])
            ->count();

        // Risks: credentials about to expire, accounts already unhealthy,
        // publishes we could not confirm.
        $expiringAccounts = SocialAccount::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $business->id)
            ->where('is_connected', true)
            ->where('token_expires_at', '<', now()->addDays(7))
            ->get(['platform', 'handle', 'token_expires_at'])
            ->map(fn ($a) => [
                'platform'   => $a->platform,
                'handle'     => $a->handle,
                'expires_at' => optional($a->token_expires_at)->toDateString(),
            ])->all();

        $unhealthyAccounts = SocialAccount::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $business->id)
            ->where('is_connected', true)
            ->where('connection_healthy', false)
            ->count();

        $unverifiedPublishes = ExecutionReceipt::where('business_id', $business->id)
            ->where('kind', ExecutionReceipt::KIND_SOCIAL_PUBLISH)
            ->whereIn('status', [ExecutionReceipt::STATUS_IN_FLIGHT, ExecutionReceipt::STATUS_FAILED])
            ->count();

        $campaignsAwaiting = Campaign::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $business->id)->where('status', 'review')->count();

        $readiness = $this->readiness->assess($business, fresh: true);
        $settings  = $business->settings ?? [];

        // Objective vs actual: prefer the live campaigns' typed briefs, which
        // carry a real measurable target, over the client's standing settings.
        $campaignObjectives = Campaign::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $business->id)
            ->whereIn('status', ['active', 'review'])
            ->get()
            ->map(fn (Campaign $c) => $c->brief())
            ->filter()
            ->map(fn ($b) => array_filter([
                'campaign'       => $b->identity['name'] ?? null,
                'statement'      => $b->objective['statement'] ?? null,
                'target'         => $b->objective['target'] ?? null,
                'primary_metric' => $b->measurement['primary_metric'] ?? null,
                'source'         => $b->measurement['source_of_truth'] ?? null,
            ]))
            ->filter(fn ($o) => ! empty($o['statement']))
            ->values()
            ->all();

        return [
            'client'      => ['id' => $business->id, 'name' => $business->name],
            'objective'   => $settings['objectives'] ?? null,
            'campaign_objectives' => $campaignObjectives,

            'shipped' => [
                'published'        => $publishedCount,
                'published_prior'  => $publishedPrior,
                'change'           => $publishedCount - $publishedPrior,
                'by_platform'      => $byPlatform,
            ],
            'failed' => [
                'posts'      => $failedCount,
                'rejected'   => $rejectedCount,
                'agent_jobs' => $jobsFailed,
                'workflows'  => $workflowsFailed,
            ],
            'effort' => [
                'agent_jobs_run' => $jobsRun,
                'ai_spend_usd'   => round($aiSpend, 2),
                'ai_spend_prior' => round($aiSpendPrior, 2),
            ],
            'awaiting_decision' => [
                'content'   => $awaiting,
                'campaigns' => $campaignsAwaiting,
            ],
            'risks' => [
                'expiring_credentials' => $expiringAccounts,
                'unhealthy_accounts'   => $unhealthyAccounts,
                'unverified_publishes' => $unverifiedPublishes,
            ],
            'governance' => [
                'autonomy_configured' => $business->autonomyLevel()->value,
                'autonomy_effective'  => $business->effectiveAutonomyLevel()->value,
                'readiness_score'     => $readiness['score'],
                'readiness_blocking'  => $readiness['blocking'],
            ],

            // Business outcome, not activity: leads, conversions, revenue, CPL,
            // CAC and ROAS — with attribution coverage and explicit caveats, so
            // the report never presents a number it cannot support.
            'outcomes' => $this->ledger->rollup($business, $from, $to),

            // Correlation vs causation. Usually returns insufficient_evidence,
            // which is the honest answer at this data volume and is precisely
            // why it is reported rather than left to inference.
            'incrementality' => $this->incrementality->beforeAfter($business, $from, $to),
        ];
    }

    private function headline(array $d, string $clientName): string
    {
        $published = $d['shipped']['published'];
        $change    = $d['shipped']['change'];

        if ($published === 0) {
            return "{$clientName} published nothing this week.";
        }

        $direction = match (true) {
            $change > 0 => "up {$change} on the week before",
            $change < 0 => 'down ' . abs($change) . ' on the week before',
            default     => 'level with the week before',
        };

        $spend = number_format((float) $d['effort']['ai_spend_usd'], 2);

        // Lead with the business outcome when there is one. Activity alone is
        // the fallback, not the headline — that inversion is the audit's point.
        $leads       = (int) ($d['outcomes']['metrics']['leads'] ?? 0);
        $conversions = (int) ($d['outcomes']['metrics']['conversions'] ?? 0);

        if ($conversions > 0) {
            return "{$clientName}: {$conversions} conversion(s) from {$leads} lead(s) on {$published} post(s), {$direction}.";
        }

        if ($leads > 0) {
            return "{$clientName}: {$leads} lead(s) from {$published} post(s), {$direction}, at \${$spend} in AI cost.";
        }

        return "{$clientName} published {$published} post(s), {$direction}, at \${$spend} in AI cost — no leads recorded yet.";
    }

    /**
     * Next actions with the reason attached. Only things the data actually
     * supports — no generic advice.
     *
     * @return list<array{action: string, why: string, severity: string}>
     */
    private function recommend(array $d, ?Business $business = null): array
    {
        $out = [];

        if (! empty($d['risks']['unverified_publishes'])) {
            $out[] = [
                'action'   => 'Clear the unverified publishes on the Exceptions screen.',
                'why'      => "{$d['risks']['unverified_publishes']} publish attempt(s) could not be confirmed; they are held to avoid duplicate posts.",
                'severity' => 'error',
            ];
        }

        foreach ($d['risks']['expiring_credentials'] as $cred) {
            $out[] = [
                'action'   => "Reconnect {$cred['platform']} (@{$cred['handle']}).",
                'why'      => "The access token expires on {$cred['expires_at']}; publishing stops when it does.",
                'severity' => 'warning',
            ];
        }

        if (! empty($d['risks']['unhealthy_accounts'])) {
            $out[] = [
                'action'   => 'Reconnect the unhealthy social account(s).',
                'why'      => "{$d['risks']['unhealthy_accounts']} connected account(s) failed their last health check.",
                'severity' => 'warning',
            ];
        }

        $awaiting = $d['awaiting_decision']['content'] + $d['awaiting_decision']['campaigns'];
        if ($awaiting > 0) {
            $out[] = [
                'action'   => "Clear {$awaiting} item(s) in the approval queue.",
                'why'      => 'Approved work cannot ship while it waits, and items expire after 72 hours.',
                'severity' => 'info',
            ];
        }

        if ($d['shipped']['published'] === 0) {
            $out[] = [
                'action'   => 'Find out why nothing shipped.',
                'why'      => 'No posts were published this week — check the approval queue, the schedule and account health.',
                'severity' => 'warning',
            ];
        }

        // Outcome-driven actions. Each caveat the ledger raised is a real gap in
        // the measurement chain, so it becomes an action rather than a footnote.
        foreach ($d['outcomes']['caveats'] ?? [] as $caveat) {
            $out[] = [
                'action'   => 'Close a measurement gap.',
                'why'      => $caveat,
                'severity' => 'info',
            ];
        }

        $outcomes = $d['outcomes']['metrics'] ?? [];

        if (($outcomes['clicks'] ?? 0) > 50 && ($outcomes['leads'] ?? 0) === 0) {
            $out[] = [
                'action'   => 'Check the path from click to enquiry.',
                'why'      => "{$outcomes['clicks']} click(s) produced no recorded leads — the traffic is arriving but not converting, or the enquiry source is not being captured.",
                'severity' => 'warning',
            ];
        }

        // Say plainly when a result cannot be claimed as caused by the work.
        if (($d['incrementality']['verdict'] ?? null) === \App\Outcomes\IncrementalityAssessor::VERDICT_LIFT) {
            $out[] = [
                'action'   => 'Do more of what ran this period.',
                'why'      => $d['incrementality']['statement'],
                'severity' => 'info',
            ];
        }

        if (($outcomes['cpl_usd'] ?? null) !== null && $outcomes['cpl_usd'] > 0) {
            $out[] = [
                'action'   => 'Review cost per lead ($' . number_format((float) $outcomes['cpl_usd'], 2) . ').',
                'why'      => 'Compare against the stop conditions in the campaign brief before spending more.',
                'severity' => 'info',
            ];
        }

        if (! empty($d['governance']['readiness_blocking'])) {
            $blocking = count($d['governance']['readiness_blocking']);
            // Human label, not the raw enum value — this report goes to clients.
            $level = \App\Governance\AutonomyLevel::fromNullable($d['governance']['autonomy_effective'])->label();
            $out[] = [
                'action'   => "Clear {$blocking} readiness check(s) to raise this client's autonomy.",
                'why'      => "Autonomy is capped at {$level} until they pass, so routine work keeps needing you.",
                'severity' => 'info',
            ];
        }

        if ($d['failed']['posts'] > 0 || $d['failed']['workflows'] > 0) {
            $out[] = [
                'action'   => 'Review this week\'s failures on the Exceptions screen.',
                'why'      => "{$d['failed']['posts']} post(s) and {$d['failed']['workflows']} workflow(s) failed.",
                'severity' => 'warning',
            ];
        }

        if (empty($d['objective']) && empty($d['campaign_objectives'])) {
            $out[] = [
                'action'   => 'Set this client\'s objectives and KPIs.',
                'why'      => 'Without a target metric there is no way to say whether this week\'s work helped.',
                'severity' => 'info',
            ];
        }

        // A campaign running without a stated measurable target is activity, not
        // marketing — the distinction the audit's measurement section draws.
        $untargeted = collect($d['campaign_objectives'] ?? [])->filter(fn ($o) => empty($o['target']))->pluck('campaign')->filter();
        if ($untargeted->isNotEmpty()) {
            $out[] = [
                'action'   => 'Add a measurable target to: ' . $untargeted->implode(', ') . '.',
                'why'      => 'These campaigns have an objective but no countable target, so success cannot be judged.',
                'severity' => 'info',
            ];
        }

        return $out;
    }

    // ── Portfolio roll-up ─────────────────────────────────────────

    public function generatePortfolio(CarbonImmutable $start, CarbonImmutable $end): OperatingReview
    {
        $reviews = OperatingReview::withoutGlobalScope(BusinessScope::class)
            ->whereNotNull('business_id')
            ->whereDate('period_start', $start->toDateString())
            ->get();

        $sum = fn (string ...$path) => $reviews->sum(fn (OperatingReview $r) => data_get($r->data, implode('.', $path), 0));

        $data = [
            'clients'   => $reviews->count(),
            'published' => $sum('shipped', 'published'),
            'failed'    => [
                'posts'     => $sum('failed', 'posts'),
                'workflows' => $sum('failed', 'workflows'),
            ],
            'ai_spend_usd'      => round((float) $sum('effort', 'ai_spend_usd'), 2),
            'awaiting_decision' => $sum('awaiting_decision', 'content') + $sum('awaiting_decision', 'campaigns'),
            'risks'             => [
                'unverified_publishes' => $sum('risks', 'unverified_publishes'),
                'unhealthy_accounts'   => $sum('risks', 'unhealthy_accounts'),
            ],
            // Clients that shipped nothing — the silent-failure case.
            'quiet_clients' => $reviews
                ->filter(fn (OperatingReview $r) => (int) data_get($r->data, 'shipped.published', 0) === 0)
                ->map(fn (OperatingReview $r) => data_get($r->data, 'client.name'))
                ->values()->all(),
            'per_client' => $reviews->map(fn (OperatingReview $r) => [
                'name'      => data_get($r->data, 'client.name'),
                'published' => data_get($r->data, 'shipped.published', 0),
                'spend'     => data_get($r->data, 'effort.ai_spend_usd', 0),
                'awaiting'  => (int) data_get($r->data, 'awaiting_decision.content', 0)
                             + (int) data_get($r->data, 'awaiting_decision.campaigns', 0),
            ])->values()->all(),
        ];

        $headline = sprintf(
            '%d client(s) published %d post(s) at $%s in AI cost.%s',
            $data['clients'],
            $data['published'],
            number_format((float) $data['ai_spend_usd'], 2),
            $data['quiet_clients'] ? ' ' . count($data['quiet_clients']) . ' client(s) shipped nothing.' : '',
        );

        $recommendations = [];

        if ($data['quiet_clients']) {
            $recommendations[] = [
                'action'   => 'Look into: ' . implode(', ', $data['quiet_clients']) . '.',
                'why'      => 'These clients published nothing this week — a silent failure that per-metric views miss.',
                'severity' => 'warning',
            ];
        }

        if ($data['awaiting_decision'] > 0) {
            $recommendations[] = [
                'action'   => "Clear {$data['awaiting_decision']} approval(s) across the portfolio.",
                'why'      => 'Work cannot ship while it waits on you.',
                'severity' => 'info',
            ];
        }

        return $this->persist(null, $start, $end, $headline, $data, $recommendations);
    }

    // ── Persistence ───────────────────────────────────────────────

    private function persist(?string $businessId, CarbonImmutable $start, CarbonImmutable $end, string $headline, array $data, array $recommendations): OperatingReview
    {
        // Regenerating a week updates it rather than stacking duplicates —
        // but never clobbers the operator's own notes or a signed-off review.
        $existing = OperatingReview::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $businessId)
            ->whereDate('period_start', $start->toDateString())
            ->first();

        if ($existing && $existing->status === OperatingReview::STATUS_FINAL) {
            return $existing;
        }

        $attributes = [
            'period_end'      => $end->toDateString(),
            'status'          => OperatingReview::STATUS_DRAFT,
            'headline'        => $headline,
            'data'            => $data,
            'recommendations' => $recommendations,
            'generated_at'    => now(),
        ];

        if ($existing) {
            $existing->update($attributes);

            return $existing->fresh();
        }

        return OperatingReview::withoutGlobalScope(BusinessScope::class)->create($attributes + [
            'business_id'  => $businessId,
            'period_start' => $start->toDateString(),
        ]);
    }
}
