<?php

namespace App\Services\Content;

use App\Governance\DecisionJournal;
use App\Models\ContentCalendar;
use Illuminate\Support\Facades\DB;

/**
 * The single path for approving or rejecting a ContentCalendar entry.
 *
 * Before this existed, every caller (Telegram, dashboard, bulk approval,
 * the agent-os approve_draft tool) wrote moderation_status directly. Several
 * of them wrote ONLY moderation_status and never touched status — so an entry
 * could read as "approved" while ContentCalendar::scopeScheduledNow() (which
 * additionally requires status='scheduled') would never match it, and it
 * would never publish. The bot would tell the owner "it will publish at the
 * scheduled time" and it silently never did. Approved must always imply
 * schedulable; this class is what enforces that invariant in one place.
 */
class CalendarApprovalService
{
    public function __construct(
        private readonly DecisionJournal $journal,
    ) {}

    public function approve(ContentCalendar $entry, string $operatorEmail, string $via, array $metaExtra = []): ContentCalendar
    {
        DB::transaction(function () use ($entry, $operatorEmail, $via, $metaExtra) {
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
            $entry->update([
                'moderation_status' => 'approved',
                'status'            => 'scheduled',
                'scheduled_at'      => $entry->scheduled_at ?? now(),
                'metadata'          => $meta,
            ]);
        });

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
        DB::transaction(function () use ($entry, $reason) {
            $entry->update([
                'moderation_status' => 'rejected',
                'moderation_notes'  => $reason,
                'status'            => 'draft',
            ]);
        });

        $this->journal->recordApproval(
            entry:         $entry,
            decision:      'Rejected: ' . ($reason ?: 'no reason given'),
            operatorEmail: $operatorEmail,
            via:           $via,
        );

        return $entry->fresh();
    }
}
