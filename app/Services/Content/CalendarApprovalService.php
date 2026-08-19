<?php

namespace App\Services\Content;

use App\Governance\AutonomyPolicy;
use App\Governance\DecisionJournal;
use App\Governance\PolicyDecision;
use App\Models\ContentCalendar;
use Illuminate\Support\Facades\DB;

/**
 * The single path for every ContentCalendar state transition (Gate 2, ADR-0002).
 *
 * Before this existed, every caller (Telegram, dashboard, bulk approval,
 * the agent-os approve_draft tool) wrote moderation_status directly. Several
 * of them wrote ONLY moderation_status and never touched status — so an entry
 * could read as "approved" while ContentCalendar::scopeScheduledNow() (which
 * additionally requires status='scheduled') would never match it, and it
 * would never publish. The bot would tell the owner "it will publish at the
 * scheduled time" and it silently never did. Approved must always imply
 * schedulable; this class is what enforces that invariant in one place.
 *
 * Every transition below is a compare-and-swap: the UPDATE is conditioned on
 * the row's CURRENT moderation_status, not the in-memory copy the caller
 * happens to be holding. Two concurrent actions on the same row (a duplicate
 * Telegram callback, or a genuine approve/reject race) can't silently
 * clobber each other — the loser gets a clear DomainException instead of a
 * silently wrong final state. Re-running the SAME transition (e.g. a
 * redelivered "approve" callback) is a safe no-op, not an error.
 */
class CalendarApprovalService
{
    public function __construct(
        private readonly DecisionJournal $journal,
        private readonly AutonomyPolicy  $policy,
    ) {}

    public function approve(ContentCalendar $entry, string $operatorEmail, string $via, array $metaExtra = []): ContentCalendar
    {
        $affected = DB::transaction(function () use ($entry, $metaExtra, $operatorEmail, $via) {
            $meta = array_merge($entry->metadata ?? [], $metaExtra, [
                'approved_by' => [
                    'user' => $operatorEmail,
                    'at'   => now()->toIso8601String(),
                    'via'  => $via,
                ],
            ]);

            // Some creation paths (e.g. CreativeSupplyChain variants) never set
            // a scheduled_at — scopeScheduledNow() requires one, so without
            // this an "approved" entry would still never match the dispatcher.
            //
            // CAS guard: only a pending/already-approved row may become
            // approved. A row already rejected by a concurrent action is left
            // untouched — approving over a rejection is a conflict, not a
            // convenience.
            return ContentCalendar::where('id', $entry->id)
                ->whereIn('moderation_status', ['pending', 'approved', 'auto_approved'])
                ->update([
                    'moderation_status' => 'approved',
                    'status'            => 'scheduled',
                    'scheduled_at'      => $entry->scheduled_at ?? now(),
                    'metadata'          => $meta,
                ]);
        });

        if ($affected === 0) {
            throw new \DomainException(
                "Cannot approve {$entry->id}: it was already rejected by another action. Refresh and check its current status."
            );
        }

        $this->journal->recordApproval(
            entry:         $entry,
            decision:      'Approved for scheduling.',
            operatorEmail: $operatorEmail,
            via:           $via,
        );

        return $entry->fresh();
    }

    public function reject(ContentCalendar $entry, ?string $reason, string $operatorEmail, string $via): ContentCalendar
    {
        $affected = DB::transaction(function () use ($entry, $reason) {
            // CAS guard, mirroring approve() — a row already approved by a
            // concurrent action is left untouched.
            return ContentCalendar::where('id', $entry->id)
                ->whereIn('moderation_status', ['pending', 'rejected', 'auto_approved'])
                ->update([
                    'moderation_status' => 'rejected',
                    'moderation_notes'  => $reason,
                    'status'            => 'draft',
                ]);
        });

        if ($affected === 0) {
            throw new \DomainException(
                "Cannot reject {$entry->id}: it was already approved by another action. Refresh and check its current status."
            );
        }

        $this->journal->recordApproval(
            entry:         $entry,
            decision:      'Rejected: ' . ($reason ?: 'no reason given'),
            operatorEmail: $operatorEmail,
            via:           $via,
        );

        return $entry->fresh();
    }

    /**
     * Apply an automated (policy-driven) moderation decision at creation
     * time — the shared logic previously duplicated across EnrichCalendarEntryJob,
     * apiAcceptCampaign, and CreativeSupplyChain::createVariant, each with its
     * own copy of "if approved/auto_approved, also set status=scheduled".
     * One copy means the invariant can't drift between callers again.
     *
     * $forcePending overrides the policy's own decision to 'pending' — used
     * when a regulated-domain compliance check came back indeterminate (LLM
     * layer unavailable). Indeterminate must never let a draft auto-approve;
     * a human decides instead. A human clicking approve() despite a flagged
     * compliance result is a separate, allowed thing — this only guards the
     * *automatic* path.
     *
     * @return array{0: string, 1: PolicyDecision} [moderationStatus, decision]
     */
    public function applyInitialModeration(ContentCalendar $entry, array $policyContext = [], bool $forcePending = false): array
    {
        [$moderationStatus, $decision] = $this->policy->moderationStatusFor($entry->business, $policyContext);

        if ($forcePending) {
            $moderationStatus = 'pending';
        }

        $entry->moderation_status = $moderationStatus;
        $this->policy->stamp($entry, $decision);

        if (in_array($moderationStatus, ['approved', 'auto_approved'], true)) {
            $entry->status       = 'scheduled';
            $entry->scheduled_at ??= now();
        }

        return [$moderationStatus, $decision];
    }

    /**
     * An edit to already-approved content invalidates that approval (ADR-0002,
     * G2-3) — approving text and then silently swapping it before it ships is
     * a policy violation, not a convenience. Drops the entry back to pending
     * review and clears any stored compliance evidence, since it was
     * evaluated against content that no longer exists.
     */
    public function invalidateApproval(ContentCalendar $entry, string $reason): ContentCalendar
    {
        $meta = $entry->metadata ?? [];
        unset($meta['compliance']);
        $meta['approval_invalidated'] = ['reason' => $reason, 'at' => now()->toIso8601String()];

        $entry->update([
            'moderation_status' => 'pending',
            'status'            => 'draft',
            'metadata'          => $meta,
        ]);

        return $entry->fresh();
    }
}
