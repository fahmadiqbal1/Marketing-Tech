<?php

namespace App\Http\Controllers;

use App\Governance\AutonomyPolicy;
use App\Governance\PolicyDecision;
use App\Governance\RiskLevel;
use App\Models\Business;
use App\Models\Campaign;
use App\Models\ContentCalendar;
use App\Models\Scopes\BusinessScope;
use App\Models\SystemEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * One approval queue for everything waiting on a person.
 *
 * The audit's complaint: approvals were spread across the content calendar, the
 * campaign concept screen, hiring, and Telegram callbacks, with no risk level,
 * no stated reason, no bulk action and no expiry. An operator running six
 * clients had to visit each module in each tenant to find out what was waiting.
 *
 * Everything here is tenant-scoped by BusinessScope; a superadmin sees the whole
 * portfolio and each item is labelled with its client.
 */
class ApprovalController extends Controller
{
    /** Items older than this are stale — acting on them is usually wrong. */
    private const EXPIRY_HOURS = 72;

    public function __construct(private readonly AutonomyPolicy $policy) {}

    public function index()
    {
        return view('approvals');
    }

    // ── Queue ─────────────────────────────────────────────────────

    public function apiQueue(Request $request): JsonResponse
    {
        $items = collect()
            ->merge($this->pendingContent())
            ->merge($this->pendingCampaigns())
            ->sortBy([
                // Highest risk first, then oldest — the operator's attention
                // should go where being wrong is most expensive.
                fn ($a, $b) => $b['risk_rank'] <=> $a['risk_rank'],
                fn ($a, $b) => $a['created_at'] <=> $b['created_at'],
            ])
            ->values();

        return response()->json([
            'items'   => $items->all(),
            'counts'  => [
                'total'    => $items->count(),
                'expired'  => $items->where('expired', true)->count(),
                'high'     => $items->whereIn('risk', ['high', 'critical'])->count(),
                'by_client' => $items->groupBy('client')->map->count(),
            ],
            'expiry_hours' => self::EXPIRY_HOURS,
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    private function pendingContent(): array
    {
        return ContentCalendar::where('moderation_status', 'pending')
            ->with('business')
            ->orderBy('created_at')
            ->limit(200)
            ->get()
            ->map(function (ContentCalendar $e) {
                // Prefer the decision recorded when the item was created; fall
                // back to deciding now for rows that predate the policy engine.
                $policy   = $e->metadata['policy'] ?? null;
                $recorded = $policy !== null;

                if (! $recorded) {
                    $live   = $this->policy->decide(
                        $e->business,
                        AutonomyPolicy::ACTION_CONTENT_PUBLISH,
                        ['text' => $e->draft_content, 'platform' => $e->platform],
                    );
                    $policy = $live->toArray();

                    // The item is queued but today's policy would have let it
                    // through — usually because autonomy was raised after it was
                    // created. Say that, rather than showing a reason that reads
                    // like a justification for it being here.
                    if ($live->isAllowed()) {
                        $policy['reason'] = 'Queued before this client reached its current autonomy level — '
                                          . 'today\'s policy would allow it, so this is safe to approve.';
                    }
                }

                $risk = RiskLevel::tryFrom($policy['risk'] ?? 'medium') ?? RiskLevel::Medium;

                return [
                    'type'         => 'content',
                    'id'           => $e->id,
                    'client'       => $e->business?->name ?? 'Unknown client',
                    'client_id'    => $e->business_id,
                    'title'        => $e->title,
                    'preview'      => \Illuminate\Support\Str::limit((string) $e->draft_content, 280),
                    'channel'      => $e->platform,
                    'scheduled_at' => optional($e->scheduled_at)->toIso8601String(),
                    'risk'         => $risk->value,
                    'risk_rank'    => $risk->rank(),
                    'risk_classes' => $risk->badgeClasses(),
                    'reason'       => $policy['reason'] ?? null,
                    'policy_version' => $policy['policy_version'] ?? null,
                    'created_at'   => $e->created_at->toIso8601String(),
                    'age_hours'    => (int) $e->created_at->diffInHours(now()),
                    'expired'      => $e->created_at->addHours(self::EXPIRY_HOURS)->isPast(),
                    'approve_url'  => "/dashboard/api/content-calendar/{$e->id}/approve",
                    'detail_url'   => '/dashboard/content',
                ];
            })
            ->all();
    }

    private function pendingCampaigns(): array
    {
        return Campaign::where('status', 'review')
            ->with('business')
            ->orderBy('created_at')
            ->limit(100)
            ->get()
            ->map(function (Campaign $c) {
                // A campaign concept is a strategic commitment, not a single
                // post — always at least medium, and high once it names a budget.
                $risk = ! empty($c->concept['budget'] ?? null) ? RiskLevel::High : RiskLevel::Medium;

                return [
                    'type'         => 'campaign',
                    'id'           => $c->id,
                    'client'       => $c->business?->name ?? 'Unknown client',
                    'client_id'    => $c->business_id,
                    'title'        => $c->name,
                    'preview'      => \Illuminate\Support\Str::limit((string) ($c->concept['objective'] ?? $c->brief ?? ''), 280),
                    'channel'      => implode(', ', (array) ($c->concept['channels'] ?? [])),
                    'scheduled_at' => null,
                    'risk'         => $risk->value,
                    'risk_rank'    => $risk->rank(),
                    'risk_classes' => $risk->badgeClasses(),
                    'reason'       => 'Campaign concept awaiting accept / improve / deny.',
                    'policy_version' => PolicyDecision::POLICY_VERSION,
                    'created_at'   => $c->created_at->toIso8601String(),
                    'age_hours'    => (int) $c->created_at->diffInHours(now()),
                    'expired'      => $c->created_at->addHours(self::EXPIRY_HOURS)->isPast(),
                    'approve_url'  => "/dashboard/api/campaigns/{$c->id}/accept",
                    'detail_url'   => "/dashboard/campaigns/{$c->id}",
                ];
            })
            ->all();
    }

    // ── Bulk action ───────────────────────────────────────────────

    /**
     * Approve several CONTENT items at once.
     *
     * Deliberately limited to content and to low/medium risk: bulk-approving a
     * budget change or a regulated claim is exactly the mistake the risk model
     * exists to prevent, and a campaign concept needs its own screen. High and
     * critical items are reported back as refused rather than silently dropped.
     */
    public function apiBulkApprove(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids'   => 'required|array|min:1|max:100',
            'ids.*' => 'required|string',
        ]);

        $entries = ContentCalendar::whereIn('id', $validated['ids'])
            ->where('moderation_status', 'pending')
            ->with('business')
            ->get();

        $approved = [];
        $refused  = [];

        foreach ($entries as $entry) {
            // Expired items are excluded from BULK approval. Approving a
            // five-day-old "this week only" promo by ticking a box is exactly
            // the mistake the expiry window exists to catch. An operator can
            // still approve one individually, with the expired badge in view.
            if ($entry->created_at->addHours(self::EXPIRY_HOURS)->isPast()) {
                $refused[] = [
                    'id'     => $entry->id,
                    'title'  => $entry->title,
                    'reason' => 'Expired (older than ' . self::EXPIRY_HOURS . 'h) — approve it individually or return it to draft.',
                ];
                continue;
            }

            $risk = RiskLevel::tryFrom($entry->metadata['policy']['risk'] ?? '')
                ?? $this->policy->assessRisk(AutonomyPolicy::ACTION_CONTENT_PUBLISH, [
                    'text' => $entry->draft_content,
                ]);

            if ($risk->rank() > RiskLevel::Medium->rank()) {
                $refused[] = ['id' => $entry->id, 'title' => $entry->title, 'reason' => "{$risk->label()} risk must be approved individually."];
                continue;
            }

            DB::transaction(function () use ($entry) {
                $meta = $entry->metadata ?? [];
                $meta['approved_by'] = [
                    'user' => auth()->user()?->email,
                    'at'   => now()->toIso8601String(),
                    'via'  => 'approval_centre_bulk',
                ];

                $entry->update([
                    'moderation_status' => 'approved',
                    'status'            => 'scheduled',
                    'metadata'          => $meta,
                ]);
            });

            // Journal the decision — goal, evidence, options, who decided.
            // The result is attached later once the ledger knows what happened.
            app(\App\Governance\DecisionJournal::class)->recordApproval(
                entry:         $entry,
                decision:      'Approved for scheduling.',
                operatorEmail: auth()->user()?->email ?? 'operator',
                via:           'approval_centre_bulk',
            );

            $approved[] = $entry->id;
        }

        SystemEvent::emit(
            type:     'approval.bulk',
            message:  count($approved) . ' item(s) approved in bulk by ' . (auth()->user()?->email ?? 'operator')
                      . (count($refused) ? ', ' . count($refused) . ' refused as too risky for bulk' : ''),
            severity: 'info',
            source:   'operator',
            payload:  ['approved' => $approved, 'refused' => array_column($refused, 'id')],
        );

        return response()->json([
            'approved' => count($approved),
            'refused'  => $refused,
        ]);
    }

    /**
     * Dismiss items that have aged past the expiry window.
     * Expired drafts are rejected, not approved — publishing a three-day-old
     * "today only" post is worse than not publishing it.
     */
    public function apiDismissExpired(): JsonResponse
    {
        $cutoff = now()->subHours(self::EXPIRY_HOURS);

        $count = ContentCalendar::where('moderation_status', 'pending')
            ->where('created_at', '<', $cutoff)
            ->update([
                'moderation_status' => 'rejected',
                'moderation_notes'  => 'Expired: sat in the approval queue for more than ' . self::EXPIRY_HOURS . ' hours.',
                'status'            => 'draft',
            ]);

        if ($count > 0) {
            SystemEvent::emit(
                type:     'approval.expired_dismissed',
                message:  "{$count} approval item(s) expired after " . self::EXPIRY_HOURS . 'h and were returned to draft.',
                severity: 'info',
                source:   'operator',
            );
        }

        return response()->json(['dismissed' => $count]);
    }
}
