<?php

namespace App\Governance;

use App\Agents\RunManifest;
use App\Models\AgentJob;
use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\Scopes\BusinessScope;
use App\Models\SystemEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * "Add drift detection and automatic autonomy downgrade."
 *
 * Autonomy is earned per client and must be revocable WITHOUT a human noticing
 * first — otherwise a quality collapse under Guarded Auto publishes for days
 * before anyone looks. This compares a recent window against a baseline window
 * on signals that actually indicate output quality, and drops the client's
 * autonomy one level when they degrade.
 *
 * Deliberately one-way: this service only ever REDUCES autonomy. Restoring it is
 * an operator decision, because the thing that caused the drift usually needs
 * fixing rather than waiting out.
 */
class DriftDetector
{
    /** Compare the last N days against the N days before that. */
    private const WINDOW_DAYS = 7;

    /** Below this many samples the comparison is noise, not signal. */
    private const MIN_SAMPLES = 5;

    /** Rejection rate this much worse than baseline is drift (absolute points). */
    private const REJECTION_DELTA = 0.25;

    /** Agent failure rate above this is drift on its own. */
    private const FAILURE_RATE_CEILING = 0.40;

    public function __construct(
        private readonly ClientReadinessService $readiness,
    ) {}

    /**
     * @return array{drifted: bool, signals: list<array>, changed: array}
     */
    public function evaluate(Business $business, bool $apply = true): array
    {
        $now      = Carbon::now();
        $recent   = [$now->copy()->subDays(self::WINDOW_DAYS), $now];
        $baseline = [$now->copy()->subDays(self::WINDOW_DAYS * 2), $now->copy()->subDays(self::WINDOW_DAYS)];

        $signals = array_values(array_filter([
            $this->rejectionSignal($business, $recent, $baseline),
            $this->failureSignal($business, $recent),
            $this->manifestSignal($business, $recent, $baseline),
        ]));

        $drifted = collect($signals)->contains(fn ($s) => $s['drifted']);

        $changed = [];

        if ($drifted && $apply) {
            $changed = $this->downgrade($business, $signals);
        }

        return ['drifted' => $drifted, 'signals' => $signals, 'changed' => $changed];
    }

    // ── Signals ───────────────────────────────────────────────────

    /**
     * Operators rejecting more drafts than they used to is the most direct
     * quality signal the platform has — a human is telling it the output got worse.
     */
    private function rejectionSignal(Business $business, array $recent, array $baseline): ?array
    {
        $rate = function (array $window) use ($business): ?array {
            $reviewed = ContentCalendar::withoutGlobalScope(BusinessScope::class)
                ->where('business_id', $business->id)
                ->whereIn('moderation_status', ['approved', 'rejected'])
                ->whereBetween('updated_at', $window)
                ->count();

            if ($reviewed < self::MIN_SAMPLES) {
                return null;
            }

            $rejected = ContentCalendar::withoutGlobalScope(BusinessScope::class)
                ->where('business_id', $business->id)
                ->where('moderation_status', 'rejected')
                ->whereBetween('updated_at', $window)
                ->count();

            return ['rate' => $rejected / $reviewed, 'n' => $reviewed];
        };

        $now  = $rate($recent);
        $then = $rate($baseline);

        if (! $now || ! $then) {
            return null; // not enough evidence either side
        }

        $delta = $now['rate'] - $then['rate'];

        return [
            'signal'   => 'content_rejection_rate',
            'drifted'  => $delta >= self::REJECTION_DELTA,
            'recent'   => round($now['rate'], 2),
            'baseline' => round($then['rate'], 2),
            'samples'  => $now['n'],
            'detail'   => sprintf(
                'Operators rejected %d%% of drafts this week vs %d%% previously.',
                (int) round($now['rate'] * 100),
                (int) round($then['rate'] * 100),
            ),
        ];
    }

    /** Agents failing outright is drift regardless of what the baseline was. */
    private function failureSignal(Business $business, array $recent): ?array
    {
        $total = AgentJob::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $business->id)
            ->whereBetween('created_at', $recent)
            ->count();

        if ($total < self::MIN_SAMPLES) {
            return null;
        }

        $failed = AgentJob::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $business->id)
            ->where('status', 'failed')
            ->whereBetween('created_at', $recent)
            ->count();

        $rate = $failed / $total;

        return [
            'signal'   => 'agent_failure_rate',
            'drifted'  => $rate >= self::FAILURE_RATE_CEILING,
            'recent'   => round($rate, 2),
            'baseline' => null,
            'samples'  => $total,
            'detail'   => sprintf('%d of %d agent runs failed this week (%d%%).', $failed, $total, (int) round($rate * 100)),
        ];
    }

    /**
     * Did the thing underneath change? This never trips drift on its own — a new
     * model is not a fault — but it names what moved so the operator is not left
     * guessing why quality shifted.
     */
    private function manifestSignal(Business $business, array $recent, array $baseline): ?array
    {
        $fingerprint = function (array $window) use ($business): ?array {
            $job = AgentJob::withoutGlobalScope(BusinessScope::class)
                ->where('business_id', $business->id)
                ->whereNotNull('run_manifest')
                ->whereBetween('created_at', $window)
                ->latest('created_at')
                ->first();

            return $job ? RunManifest::fingerprint($job->run_manifest) : null;
        };

        $now  = $fingerprint($recent);
        $then = $fingerprint($baseline);

        if (! $now || ! $then) {
            return null;
        }

        $changes = array_keys(array_filter(
            $now,
            fn ($v, $k) => ($then[$k] ?? null) !== $v,
            ARRAY_FILTER_USE_BOTH,
        ));

        if ($changes === []) {
            return null;
        }

        return [
            'signal'   => 'run_manifest_change',
            'drifted'  => false, // informational: explains, never accuses
            'recent'   => implode(', ', $changes),
            'baseline' => null,
            'samples'  => null,
            'detail'   => 'Changed since last week: ' . implode(', ', $changes) . '.',
        ];
    }

    // ── Response ──────────────────────────────────────────────────

    /**
     * Drop one level. Never below Approval Required — a drifting client still
     * needs its drafts written, it just stops publishing them unattended.
     */
    private function downgrade(Business $business, array $signals): array
    {
        $current = $business->autonomyLevel();

        $target = match ($current) {
            AutonomyLevel::GuardedAuto => AutonomyLevel::ApprovalRequired,
            default                    => null,
        };

        if ($target === null) {
            return []; // already at or below the floor — nothing to revoke
        }

        $business->forceFill(['autonomy_level' => $target->value])->save();
        $this->readiness->forget($business);

        $reasons = collect($signals)->where('drifted', true)->pluck('detail')->implode(' ');
        $context = collect($signals)->where('signal', 'run_manifest_change')->pluck('detail')->implode(' ');

        app(DecisionJournal::class)->recordAutonomyChange(
            business:     $business,
            from:         $current,
            to:           $target,
            decidedBy:    \App\Models\DecisionRecord::BY_SYSTEM,
            decidedByRef: self::class,
            rationale:    trim($reasons . ' ' . $context),
            evidence:     ['signals' => $signals],
        );

        SystemEvent::emit(
            type:       'governance.autonomy_downgraded',
            message:    "Autonomy for {$business->name} automatically reduced to {$target->label()}: {$reasons} {$context}",
            severity:   'error',
            source:     'governance',
            entityId:   $business->id,
            entityType: 'Business',
            payload:    ['from' => $current->value, 'to' => $target->value, 'signals' => $signals],
        );

        Log::warning('DriftDetector: autonomy downgraded', [
            'business_id' => $business->id,
            'from'        => $current->value,
            'to'          => $target->value,
        ]);

        return ['from' => $current->value, 'to' => $target->value];
    }
}
