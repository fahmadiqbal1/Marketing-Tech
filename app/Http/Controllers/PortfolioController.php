<?php

namespace App\Http\Controllers;

use App\Governance\AutonomyLevel;
use App\Governance\ClientReadinessService;
use App\Models\AgentJob;
use App\Models\Business;
use App\Models\Campaign;
use App\Models\ContentCalendar;
use App\Models\ExecutionReceipt;
use App\Models\Scopes\BusinessScope;
use App\Models\SocialAccount;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The agency portfolio cockpit.
 *
 * The audit: "/admin is primarily tenant administration, /dashboard is primarily
 * one-client execution. The missing product surface is an agency portfolio
 * cockpit with cross-client priorities and exceptions." An operator running six
 * clients had to enter each tenant workspace to get the full picture.
 *
 * This answers the five questions that open the working day, across every client:
 *   1. What needs approval today?
 *   2. What is scheduled in the next 24 hours?
 *   3. Which campaigns are underperforming or overspending?
 *   4. Which integrations, queues or workflows are unhealthy?
 *   5. Which client needs a strategic decision from me?
 *
 * Superadmin only — it deliberately reads across tenants.
 */
class PortfolioController extends Controller
{
    private const CACHE_TTL = 60;

    public function __construct(
        private readonly ClientReadinessService $readiness,
        private readonly \App\Outcomes\ExpectedValueRanker $ev,
    ) {}

    public function index()
    {
        return view('portfolio');
    }

    public function apiOverview(): JsonResponse
    {
        $data = Cache::remember('portfolio:overview', self::CACHE_TTL, function () {
            $businesses = Business::query()->orderBy('name')->get();

            return [
                'clients'     => $businesses->map(fn (Business $b) => $this->clientRow($b))->values()->all(),
                'totals'      => $this->totals($businesses),
                'attention'   => $this->attention($businesses),
            ];
        });

        return response()->json($data + ['generated_at' => now()->toIso8601String()]);
    }

    // ── Per-client row ────────────────────────────────────────────

    private function clientRow(Business $b): array
    {
        $readiness = $this->readiness->assess($b);
        $ceiling   = AutonomyLevel::from($readiness['ceiling']);
        $configured = $b->autonomyLevel();
        $effective = $configured->isAtMost($ceiling) ? $configured : $ceiling;

        $pendingApprovals = ContentCalendar::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $b->id)->where('moderation_status', 'pending')->count()
          + Campaign::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $b->id)->where('status', 'review')->count();

        $scheduled24h = ContentCalendar::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $b->id)
            ->where('status', 'scheduled')
            ->whereBetween('scheduled_at', [now(), now()->addDay()])
            ->count();

        $failedPosts7d = ContentCalendar::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $b->id)
            ->where('status', 'failed')
            ->where('updated_at', '>=', now()->subWeek())
            ->count();

        $unhealthyAccounts = SocialAccount::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $b->id)
            ->where('is_connected', true)
            ->where(function ($q) {
                $q->where('connection_healthy', false)
                  ->orWhere('token_expires_at', '<', now()->addHours(24));
            })
            ->count();

        $failedWorkflows = Workflow::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $b->id)
            ->where('status', Workflow::STATUS_FAILED)
            ->where('updated_at', '>=', now()->subWeek())
            ->count();

        $unverifiedPublishes = ExecutionReceipt::where('business_id', $b->id)
            ->where('kind', ExecutionReceipt::KIND_SOCIAL_PUBLISH)
            ->whereIn('status', [ExecutionReceipt::STATUS_IN_FLIGHT, ExecutionReceipt::STATUS_FAILED])
            ->count();

        $spendMtd = (float) DB::table('ai_usage')
            ->where('business_id', $b->id)
            ->where('created_at', '>=', now()->startOfMonth())
            ->sum('cost_usd');

        $publishedThisWeek = ContentCalendar::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $b->id)
            ->where('status', 'published')
            ->where('published_at', '>=', now()->subWeek())
            ->count();

        return [
            'id'                  => $b->id,
            'name'                => $b->name,
            'slug'                => $b->slug,
            'is_active'           => (bool) $b->is_active,
            'autonomy'            => $effective->value,
            'autonomy_label'      => $effective->label(),
            'autonomy_downgraded' => $effective !== $configured,
            'configured_autonomy' => $configured->value,
            'readiness_score'     => $readiness['score'],
            'readiness_blocking'  => count($readiness['blocking']),
            'pending_approvals'   => $pendingApprovals,
            'scheduled_24h'       => $scheduled24h,
            'published_7d'        => $publishedThisWeek,
            'failed_posts_7d'     => $failedPosts7d,
            'unhealthy_accounts'  => $unhealthyAccounts,
            'failed_workflows_7d' => $failedWorkflows,
            'unverified_publishes'=> $unverifiedPublishes,
            'ai_spend_mtd'        => round($spendMtd, 2),
            'health'              => $this->health((bool) $b->is_active, $unhealthyAccounts, $failedPosts7d, $failedWorkflows, $unverifiedPublishes),
        ];
    }

    private function health(bool $isActive, int $unhealthyAccounts, int $failedPosts, int $failedWorkflows, int $unverified): string
    {
        // A suspended client is not "ok" — nothing is running for them. Reading
        // green next to a red "suspended" badge is exactly the false coherence
        // this cockpit exists to remove.
        if (! $isActive) {
            return 'suspended';
        }

        if ($unverified > 0 || $unhealthyAccounts > 0) {
            return 'error';
        }

        if ($failedPosts > 0 || $failedWorkflows > 0) {
            return 'warning';
        }

        return 'ok';
    }

    // ── Portfolio roll-up ─────────────────────────────────────────

    private function totals($businesses): array
    {
        return [
            'clients'            => $businesses->count(),
            'active'             => $businesses->where('is_active', true)->count(),
            'suspended'          => $businesses->where('is_active', false)->count(),
            'pending_approvals'  => ContentCalendar::withoutGlobalScope(BusinessScope::class)->where('moderation_status', 'pending')->count()
                                  + Campaign::withoutGlobalScope(BusinessScope::class)->where('status', 'review')->count(),
            'scheduled_24h'      => ContentCalendar::withoutGlobalScope(BusinessScope::class)
                                        ->where('status', 'scheduled')
                                        ->whereBetween('scheduled_at', [now(), now()->addDay()])->count(),
            'ai_spend_mtd'       => round((float) DB::table('ai_usage')->where('created_at', '>=', now()->startOfMonth())->sum('cost_usd'), 2),
            'agent_jobs_running' => AgentJob::withoutGlobalScope(BusinessScope::class)->where('status', 'running')->count(),
            'stuck_tasks'        => WorkflowTask::where('status', 'running')
                                        ->whereNotNull('started_at')
                                        ->get()
                                        ->filter(fn ($t) => $t->started_at->addSeconds((int) ($t->timeout_seconds ?: 300))->isPast())
                                        ->count(),
            'failed_queue_jobs'  => $this->failedQueueJobs(),
        ];
    }

    /**
     * Question 5: which client needs a decision from me?
     *
     * Ranked, with a stated reason — the operator should not have to infer
     * priority from six separate numbers.
     */
    private function attention($businesses): array
    {
        $out = [];

        foreach ($businesses as $b) {
            $row = $this->clientRow($b);

            if (! $row['is_active']) {
                $out[] = $this->flag($row, 'error', 'Suspended — no work is running for this client.', 100);
                continue;
            }

            if ($row['unverified_publishes'] > 0) {
                $out[] = $this->flag($row, 'error',
                    "{$row['unverified_publishes']} publish(es) unverified — held to avoid a duplicate post.", 90);
            }

            if ($row['unhealthy_accounts'] > 0) {
                $out[] = $this->flag($row, 'error',
                    "{$row['unhealthy_accounts']} social account(s) unhealthy or expiring within 24h.", 85);
            }

            if ($row['autonomy_downgraded']) {
                $out[] = $this->flag($row, 'warning',
                    "Autonomy capped at {$row['autonomy_label']} by readiness — {$row['readiness_blocking']} check(s) blocking.", 70);
            }

            if ($row['failed_workflows_7d'] > 0) {
                $out[] = $this->flag($row, 'warning',
                    "{$row['failed_workflows_7d']} workflow(s) failed this week.", 60);
            }

            if ($row['pending_approvals'] > 0) {
                // What is actually at stake behind an approval queue: the value
                // of the work that cannot ship while it waits.
                $out[] = $this->flag($row, 'info',
                    "{$row['pending_approvals']} item(s) waiting on you.", 50,
                    $this->ev->valueAtStake($b, 'pending_approvals', $row['pending_approvals']));
            }

            // A live client producing nothing is a silent failure — it looks
            // healthy on every individual metric.
            if ($row['published_7d'] === 0 && $row['scheduled_24h'] === 0 && $row['pending_approvals'] === 0) {
                $out[] = $this->flag($row, 'warning',
                    'Nothing published this week and nothing queued — this client has gone quiet.', 75,
                    // Opportunity cost of a silent week, at this client's normal cadence.
                    $this->ev->valueAtStake($b, 'quiet_client', 3));
            }
        }

        // Risk first, then expected value where it is measured, then severity.
        return array_slice($this->ev->rank($out), 0, 25);
    }

    private function flag(array $row, string $severity, string $reason, int $priority, ?array $stake = null): array
    {
        return [
            'client_id'   => $row['id'],
            'client'      => $row['name'],
            'severity'    => $severity,
            'reason'      => $reason,
            'priority'    => $priority,
            'url'         => "/admin/tenants/{$row['id']}",
            'value_usd'   => $stake['value_usd'] ?? null,
            'value_basis' => $stake['basis'] ?? 'severity',
            'value_note'  => $stake['explanation'] ?? null,
        ];
    }

    private function failedQueueJobs(): int
    {
        try {
            return DB::table('failed_jobs')->count();
        } catch (\Throwable) {
            return 0;
        }
    }
}
