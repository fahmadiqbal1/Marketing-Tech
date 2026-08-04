<?php

namespace App\Governance;

use App\Models\AgentJob;
use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\DecisionRecord;
use App\Models\ExecutionReceipt;
use App\Models\Scopes\BusinessScope;
use App\Models\SystemEvent;
use Illuminate\Support\Carbon;

/**
 * "Client-specific autonomy: increases autonomy only after observed
 * reliability, and can revoke itself automatically."
 *
 * DriftDetector is the revoking half and acts on its own. This is the earning
 * half, and it deliberately does NOT act on its own: it produces a
 * RECOMMENDATION the operator applies with one click.
 *
 * The asymmetry is the point. Reducing autonomy is always safe — the worst case
 * is a human reviews work they need not have. Raising it means the platform
 * starts publishing to a client's audience unattended, which is exactly the
 * decision an agency owner should make deliberately. Automating the safe
 * direction and recommending the risky one is the honest reading of the audit,
 * not a shortcut around it.
 */
class AutonomyPromoter
{
    /** Reliability must hold for this long before it counts as observed. */
    private const OBSERVATION_DAYS = 21;

    /** Below this many reviewed items there is nothing to have observed. */
    private const MIN_REVIEWED = 15;

    /** Operators must have approved at least this share of what agents produced. */
    private const MAX_REJECTION_RATE = 0.10;

    /** Agent runs must have failed at most this often. */
    private const MAX_FAILURE_RATE = 0.05;

    public function __construct(
        private readonly ClientReadinessService $readiness,
    ) {}

    /**
     * @return array{eligible: bool, from: string, to: ?string, checks: list<array>, blockers: list<string>}
     */
    public function assess(Business $business): array
    {
        $current = $business->autonomyLevel();
        $ceiling = $this->readiness->autonomyCeiling($business);
        $target  = $this->nextLevel($current);

        $checks   = [];
        $blockers = [];

        if ($target === null) {
            $blockers[] = 'Already at the highest autonomy level.';
        } elseif (! $target->isAtMost($ceiling)) {
            $blockers[] = "Readiness caps this client at {$ceiling->label()}; clear the blocking checks first.";
        }

        $since = Carbon::now()->subDays(self::OBSERVATION_DAYS);

        // ── Observed reliability ──────────────────────────────────
        $reviewed = ContentCalendar::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $business->id)
            ->whereIn('moderation_status', ['approved', 'rejected'])
            ->where('updated_at', '>=', $since)
            ->count();

        $rejected = ContentCalendar::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $business->id)
            ->where('moderation_status', 'rejected')
            ->where('updated_at', '>=', $since)
            ->count();

        $rejectionRate = $reviewed > 0 ? $rejected / $reviewed : null;

        $checks[] = $this->check(
            'Enough reviewed work to judge',
            $reviewed >= self::MIN_REVIEWED,
            "{$reviewed} of " . self::MIN_REVIEWED . ' items reviewed in the last ' . self::OBSERVATION_DAYS . ' days',
        );

        $checks[] = $this->check(
            'Operators rarely reject',
            $rejectionRate !== null && $rejectionRate <= self::MAX_REJECTION_RATE,
            $rejectionRate === null
                ? 'no reviewed work yet'
                : (int) round($rejectionRate * 100) . '% rejected (needs ≤ ' . (int) (self::MAX_REJECTION_RATE * 100) . '%)',
        );

        // ── Operational reliability ───────────────────────────────
        $runs = AgentJob::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $business->id)
            ->where('created_at', '>=', $since)
            ->count();

        $failed = AgentJob::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $business->id)
            ->where('status', 'failed')
            ->where('created_at', '>=', $since)
            ->count();

        $failureRate = $runs > 0 ? $failed / $runs : null;

        // No runs in the window is NEUTRAL, not a failure: the volume gate lives
        // in the reviewed-work check above, and content can reach the calendar
        // through paths other than an agent job. Requiring runs here would make
        // those clients permanently unpromotable for no safety benefit.
        $checks[] = $this->check(
            'Agents run without failing',
            $failureRate === null || $failureRate <= self::MAX_FAILURE_RATE,
            $failureRate === null
                ? 'no agent runs in this window (not counted against)'
                : (int) round($failureRate * 100) . '% of runs failed (needs ≤ ' . (int) (self::MAX_FAILURE_RATE * 100) . '%)',
        );

        // ── Nothing unresolved ────────────────────────────────────
        $unverified = ExecutionReceipt::where('business_id', $business->id)
            ->where('kind', ExecutionReceipt::KIND_SOCIAL_PUBLISH)
            ->whereIn('status', [ExecutionReceipt::STATUS_IN_FLIGHT, ExecutionReceipt::STATUS_FAILED])
            ->count();

        $checks[] = $this->check(
            'No unverified publishes outstanding',
            $unverified === 0,
            $unverified === 0 ? 'clear' : "{$unverified} awaiting reconciliation",
        );

        // A client that was demoted for drift must show recovery, not just time.
        $recentDowngrade = DecisionRecord::withoutGlobalScope(BusinessScope::class)
            ->forSubject(DecisionRecord::SUBJECT_AUTONOMY, $business->id)
            ->where('decided_by', DecisionRecord::BY_SYSTEM)
            ->where('occurred_at', '>=', $since)
            ->exists();

        $checks[] = $this->check(
            'No automatic downgrade during the observation window',
            ! $recentDowngrade,
            $recentDowngrade ? 'autonomy was reduced for drift in this window' : 'clear',
        );

        foreach ($checks as $check) {
            if (! $check['ok']) {
                $blockers[] = $check['label'] . ' — ' . $check['detail'];
            }
        }

        return [
            'eligible' => $blockers === [] && $target !== null,
            'from'     => $current->value,
            'to'       => $target?->value,
            'checks'   => $checks,
            'blockers' => $blockers,
        ];
    }

    /**
     * Apply a promotion. Requires an operator — never called by a scheduler.
     */
    public function promote(Business $business, string $operatorEmail): array
    {
        $assessment = $this->assess($business);

        if (! $assessment['eligible']) {
            return ['promoted' => false, 'reason' => implode(' ', $assessment['blockers']), 'assessment' => $assessment];
        }

        $from = $business->autonomyLevel();
        $to   = AutonomyLevel::from($assessment['to']);

        $business->forceFill(['autonomy_level' => $to->value])->save();
        $this->readiness->forget($business);

        app(DecisionJournal::class)->recordAutonomyChange(
            business:     $business,
            from:         $from,
            to:           $to,
            decidedBy:    DecisionRecord::BY_OPERATOR,
            decidedByRef: $operatorEmail,
            rationale:    'Promoted on observed reliability over ' . self::OBSERVATION_DAYS . ' days.',
            evidence:     ['checks' => $assessment['checks']],
        );

        SystemEvent::emit(
            type:       'governance.autonomy_promoted',
            message:    "Autonomy for {$business->name} raised to {$to->label()} by {$operatorEmail} on observed reliability.",
            severity:   'info',
            source:     'governance',
            entityId:   $business->id,
            entityType: 'Business',
            payload:    $assessment,
        );

        return ['promoted' => true, 'from' => $from->value, 'to' => $to->value, 'assessment' => $assessment];
    }

    private function nextLevel(AutonomyLevel $current): ?AutonomyLevel
    {
        return match ($current) {
            AutonomyLevel::DraftOnly        => AutonomyLevel::ApprovalRequired,
            AutonomyLevel::ApprovalRequired => AutonomyLevel::GuardedAuto,
            default                         => null, // Suspended is an operator state; GuardedAuto is the ceiling
        };
    }

    private function check(string $label, bool $ok, string $detail): array
    {
        return ['label' => $label, 'ok' => $ok, 'detail' => $detail];
    }
}
