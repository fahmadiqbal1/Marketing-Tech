<?php

namespace App\Governance;

use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\SystemEvent;
use Illuminate\Support\Facades\Log;

/**
 * The one place that decides whether an action may run unattended, needs a
 * person, or is refused outright.
 *
 * Inputs: the client's autonomy level, the client's readiness (you cannot be
 * more autonomous than you are ready for), and the risk of the specific action.
 *
 *   effective autonomy = min(configured autonomy, readiness ceiling)
 *   allow              iff risk <= effective autonomy's auto-approve ceiling
 *   deny               iff outbound is not permitted at all, or risk is critical
 *   otherwise          requires approval
 */
class AutonomyPolicy
{
    // Canonical action names. Anything not listed defaults to Medium risk —
    // unknown actions are never treated as routine.
    public const ACTION_CONTENT_PUBLISH   = 'content.publish';
    public const ACTION_CONTENT_APPROVE   = 'content.auto_approve';
    public const ACTION_CAMPAIGN_LAUNCH   = 'campaign.launch';
    public const ACTION_ADS_BUDGET_CHANGE = 'ads.budget_change';
    public const ACTION_JOB_POST          = 'job.post';
    public const ACTION_OUTREACH_SEND     = 'outreach.send';
    public const ACTION_ACCOUNT_PERMS     = 'account.permissions';
    public const ACTION_DESTRUCTIVE       = 'tenant.destructive';

    /** Baseline risk per action, before per-request escalation. */
    private const BASE_RISK = [
        self::ACTION_CONTENT_PUBLISH   => RiskLevel::Low,
        self::ACTION_CONTENT_APPROVE   => RiskLevel::Low,
        self::ACTION_CAMPAIGN_LAUNCH   => RiskLevel::Medium,
        self::ACTION_JOB_POST          => RiskLevel::Medium,
        self::ACTION_OUTREACH_SEND     => RiskLevel::Medium,
        self::ACTION_ADS_BUDGET_CHANGE => RiskLevel::High,
        self::ACTION_ACCOUNT_PERMS     => RiskLevel::High,
        self::ACTION_DESTRUCTIVE       => RiskLevel::Critical,
    ];

    public function __construct(
        private readonly ClientReadinessService $readiness,
    ) {}

    // ── Main entry point ──────────────────────────────────────────

    public function decide(?Business $business, string $action, array $context = []): PolicyDecision
    {
        $risk = $this->assessRisk($action, $context);

        // No tenant == no client to act on behalf of. Never allowed.
        if (! $business) {
            return PolicyDecision::deny(
                $action,
                $risk,
                AutonomyLevel::Suspended,
                'No client is attached to this action, so there is no policy to apply.',
                $context,
            );
        }

        $configured = $business->autonomyLevel();
        $ceiling    = $this->readiness->autonomyCeiling($business);
        $effective  = $configured->isAtMost($ceiling) ? $configured : $ceiling;

        $downgraded = $effective !== $configured;

        // Hard stops first.
        if (! $effective->allowsAgentWork()) {
            return PolicyDecision::deny($action, $risk, $effective,
                'This client is suspended; no agent work or publishing runs.', $context);
        }

        if ($risk === RiskLevel::Critical) {
            return PolicyDecision::deny($action, $risk, $effective,
                'Critical-risk actions are never autonomous. Perform this manually with a second person present.',
                $context);
        }

        if ($this->isOutbound($action) && ! $effective->allowsOutbound()) {
            return PolicyDecision::deny($action, $risk, $effective,
                $downgraded
                    ? "Outbound actions are blocked: readiness limits this client to {$effective->label()} (configured: {$configured->label()})."
                    : "This client is set to {$effective->label()}, so nothing is published.",
                $context + ['downgraded_from' => $configured->value],
            );
        }

        // Auto-approve only within the level's ceiling.
        if ($risk->isAtMost($effective->autoApproveCeiling())) {
            return PolicyDecision::allow($action, $risk, $effective,
                "{$risk->label()}-risk {$action} is inside the guardrails for {$effective->label()}.",
                $context);
        }

        return PolicyDecision::requiresApproval($action, $risk, $effective,
            $this->approvalReason($risk, $effective, $configured, $downgraded),
            $context + ($downgraded ? ['downgraded_from' => $configured->value] : []),
        );
    }

    /**
     * Decide, and record the decision where an operator can find it later.
     * Denials are surfaced as SystemEvents so they show up in the exception feed.
     */
    public function decideAndRecord(?Business $business, string $action, array $context = [], ?string $entityId = null, ?string $entityType = null): PolicyDecision
    {
        $decision = $this->decide($business, $action, $context);

        if ($decision->isDenied()) {
            SystemEvent::emit(
                type:       'policy.denied',
                message:    "Policy denied {$action}: {$decision->reason}",
                severity:   'warning',
                source:     'policy',
                entityId:   $entityId,
                entityType: $entityType,
                payload:    $decision->toArray(),
            );

            Log::info('AutonomyPolicy: denied', [
                'action'      => $action,
                'business_id' => $business?->id,
                'reason'      => $decision->reason,
            ]);
        }

        return $decision;
    }

    // ── Calendar helper ───────────────────────────────────────────

    /**
     * The moderation status a newly created calendar entry should carry.
     *
     * Previously the column simply defaulted to `auto_approved`, so whether a
     * draft needed a human depended on which code path happened to create it.
     * Now it is a policy decision with a recorded reason.
     *
     * @return array{0: string, 1: PolicyDecision}
     */
    public function moderationStatusFor(?Business $business, array $context = []): array
    {
        $decision = $this->decide($business, self::ACTION_CONTENT_APPROVE, $context);

        return [$decision->isAllowed() ? 'auto_approved' : 'pending', $decision];
    }

    /** Stamp the decision onto a calendar entry's metadata for the approval UI. */
    public function stamp(ContentCalendar $entry, PolicyDecision $decision): void
    {
        $meta = $entry->metadata ?? [];
        $meta['policy'] = $decision->toArray();
        $entry->metadata = $meta;
    }

    // ── Risk assessment ───────────────────────────────────────────

    /**
     * Baseline risk for the action, escalated by what the request actually contains.
     */
    public function assessRisk(string $action, array $context = []): RiskLevel
    {
        $risk = self::BASE_RISK[$action] ?? RiskLevel::Medium;

        // An explicit caller-supplied floor (e.g. a bulk action) can only raise it.
        if (isset($context['risk']) && ($explicit = RiskLevel::tryFrom((string) $context['risk']))) {
            $risk = $explicit->rank() > $risk->rank() ? $explicit : $risk;
        }

        foreach ($this->escalations($context) as $escalated) {
            if ($escalated->rank() > $risk->rank()) {
                $risk = $escalated;
            }
        }

        return $risk;
    }

    /** @return list<RiskLevel> */
    private function escalations(array $context): array
    {
        $out = [];

        // Money moving is always high.
        if (! empty($context['spend']) || ! empty($context['budget_change'])) {
            $out[] = RiskLevel::High;
        }

        // Bulk fan-out multiplies the blast radius of a mistake.
        if ((int) ($context['item_count'] ?? 1) > 10) {
            $out[] = RiskLevel::High;
        }

        // Anything novel is at least medium: a new offer/audience/creative is
        // exactly what the audit says a human should see once.
        if (! empty($context['new_offer']) || ! empty($context['new_audience']) || ! empty($context['new_creative'])) {
            $out[] = RiskLevel::Medium;
        }

        // Regulated or unverifiable claims. This platform's first client is a
        // healthcare clinic, so this is not hypothetical.
        if (! empty($context['regulated_claim']) || $this->looksRegulated($context['text'] ?? null)) {
            $out[] = RiskLevel::High;
        }

        if (! empty($context['irreversible']) || ! empty($context['destructive'])) {
            $out[] = RiskLevel::Critical;
        }

        return $out;
    }

    /**
     * Cheap, deliberately conservative check for claim language that a regulator
     * would care about. False positives cost one approval click; false negatives
     * cost a compliance incident.
     */
    private function looksRegulated(?string $text): bool
    {
        if (! $text) {
            return false;
        }

        $patterns = [
            'cure', 'cures', 'guaranteed', 'guarantee', 'clinically proven',
            'no risk', 'miracle', '100% effective', 'FDA', 'treats ',
            'prevents ', 'diagnose', 'side-effect free', 'side effect free',
        ];

        $haystack = mb_strtolower($text);

        foreach ($patterns as $needle) {
            if (str_contains($haystack, mb_strtolower($needle))) {
                return true;
            }
        }

        return false;
    }

    private function isOutbound(string $action): bool
    {
        return in_array($action, [
            self::ACTION_CONTENT_PUBLISH,
            self::ACTION_CAMPAIGN_LAUNCH,
            self::ACTION_JOB_POST,
            self::ACTION_OUTREACH_SEND,
            self::ACTION_ADS_BUDGET_CHANGE,
        ], true);
    }

    private function approvalReason(RiskLevel $risk, AutonomyLevel $effective, AutonomyLevel $configured, bool $downgraded): string
    {
        if ($downgraded) {
            return "Needs approval: readiness limits this client to {$effective->label()} "
                 . "(configured: {$configured->label()}), and this is {$risk->label()} risk.";
        }

        return match ($effective) {
            AutonomyLevel::GuardedAuto => "Needs approval: {$risk->label()} risk is above the auto-approve ceiling for {$effective->label()}.",
            default                    => "Needs approval: this client is set to {$effective->label()}.",
        };
    }
}
