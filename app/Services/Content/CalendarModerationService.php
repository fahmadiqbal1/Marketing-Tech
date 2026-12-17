<?php

namespace App\Services\Content;

use App\Governance\DecisionJournal;
use App\Models\ContentCalendar;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The one place a content-calendar entry is approved or rejected.
 *
 * Three surfaces used to do this independently (Telegram button, dashboard
 * endpoint, bulk approve) and each got it differently wrong:
 *  - Telegram set only `moderation_status`, so an entry still in `draft` (every
 *    campaign draft) was "approved" yet never selected by `scheduledNow()`, while
 *    the card promised "Will publish at the scheduled time".
 *  - The dashboard set `status = scheduled` unconditionally, so a stale card or
 *    second tab could pull a `published` / `failed` entry back into the queue.
 *  - Both wrote from a model loaded earlier, so concurrent edits (an enrichment
 *    job stamping `metadata.policy`) could be overwritten by a stale copy.
 *
 * Here the decision is made on the row as it is NOW (locked), only entries that
 * have not been sent anywhere can be approved or rejected, and `metadata` is
 * merged into the current value rather than replaced from a stale copy.
 */
class CalendarModerationService
{
    public const APPROVED          = 'approved';
    public const ALREADY_APPROVED  = 'already_approved';
    public const REJECTED          = 'rejected';
    public const ALREADY_REJECTED  = 'already_rejected';
    public const REFUSED           = 'refused';

    /** Statuses in which nothing has been sent to a platform yet. */
    private const DECIDABLE = ['draft', 'pending_approval', 'scheduled'];

    /** Longer than any publish call can run (platform timeouts + retries). */
    private const PUBLISH_LOCK_SECONDS = 600;

    public function __construct(private readonly DecisionJournal $journal)
    {
    }

    /**
     * Held by every publisher for as long as it is sending an entry. A decision made
     * while a post is on its way out cannot be honoured (it may already be live), so
     * approve/reject refuse instead, and publishers re-check the entry under this lock.
     */
    public static function publishLock(string $entryId): Lock
    {
        return Cache::lock("calendar:publish:{$entryId}", self::PUBLISH_LOCK_SECONDS);
    }

    /**
     * @param  ?array<int,string> $allowedFrom  moderation statuses the entry may currently be in
     *         (checked on the locked row, not the caller's copy). A surface acting on a
     *         snapshot (bulk list, Telegram card) passes the states that snapshot could have
     *         been taken in, so a rejection made since cannot be silently undone. null = any:
     *         the dashboard, where the operator can see the state and deliberately overrides.
     * @return array{outcome: string, reason: ?string, entry: ?ContentCalendar}
     */
    public function approve(ContentCalendar $entry, string $via, ?string $actor = null, ?array $allowedFrom = null): array
    {
        $result = $this->whileNotPublishing($entry, function () use ($entry, $via, $actor, $allowedFrom) {
            $current = $this->lock($entry);
            if (! $current) {
                return $this->result(self::REFUSED, 'This draft no longer exists.', null);
            }

            if (! in_array($current->status, self::DECIDABLE, true)) {
                return $this->result(self::REFUSED, "It is already {$current->status}, so it can no longer be approved.", $current);
            }

            if (trim((string) $current->draft_content) === '') {
                return $this->result(self::REFUSED, 'It has no content yet (still being written).', $current);
            }

            if ($current->status === 'scheduled' && in_array($current->moderation_status, ['approved', 'auto_approved'], true)) {
                return $this->result(self::ALREADY_APPROVED, null, $current);
            }

            if ($allowedFrom !== null && ! in_array($current->moderation_status, $allowedFrom, true)) {
                return $this->result(self::REFUSED, "It was {$current->moderation_status} in the meantime, so it needs a fresh decision.", $current);
            }

            $meta = $current->metadata ?? [];
            $meta['approved_by'] = ['user' => $actor, 'at' => now()->toIso8601String(), 'via' => $via];

            $current->update([
                'moderation_status' => 'approved',
                'status'            => 'scheduled',
                'metadata'          => $meta,
            ]);

            return $this->result(self::APPROVED, null, $current);
        });

        if ($result['outcome'] === self::APPROVED) {
            $this->journal->recordApproval(
                entry:         $result['entry'],
                decision:      'Approved for scheduling.',
                operatorEmail: $actor ?? 'operator',
                via:           $via,
            );
        }

        return $result;
    }

    /**
     * @return array{outcome: string, reason: ?string, entry: ?ContentCalendar}
     */
    public function reject(ContentCalendar $entry, string $via, ?string $actor = null, ?string $reason = null): array
    {
        $result = $this->whileNotPublishing($entry, function () use ($entry, $reason) {
            $current = $this->lock($entry);
            if (! $current) {
                return $this->result(self::REFUSED, 'This draft no longer exists.', null);
            }

            if (! in_array($current->status, self::DECIDABLE, true)) {
                return $this->result(self::REFUSED, "It is already {$current->status}, so it can no longer be rejected.", $current);
            }

            if ($current->moderation_status === 'rejected') {
                return $this->result(self::ALREADY_REJECTED, null, $current);
            }

            $current->update([
                'moderation_status' => 'rejected',
                'moderation_notes'  => $reason,
                'status'            => 'draft',
            ]);

            return $this->result(self::REJECTED, null, $current);
        });

        if ($result['outcome'] === self::REJECTED) {
            // A rejection is the clearest signal the platform gets that output quality slipped.
            $this->journal->recordApproval(
                entry:         $result['entry'],
                decision:      'Rejected: ' . ($reason ?: 'no reason given'),
                operatorEmail: $actor ?? 'operator',
                via:           $via,
            );
        }

        return $result;
    }

    /**
     * Run a decision while holding the publish lock, so no publisher can start between the
     * checks and the commit (and none is mid-send). The lock is released only after the
     * transaction has committed.
     *
     * @param  callable(): array{outcome: string, reason: ?string, entry: ?ContentCalendar} $decide
     */
    private function whileNotPublishing(ContentCalendar $entry, callable $decide): array
    {
        $guard = self::publishLock($entry->id);
        if (! $guard->get()) {
            return $this->result(self::REFUSED, 'It is being published right now, so it can no longer be changed.', $entry);
        }

        try {
            return DB::transaction($decide);
        } finally {
            $guard->release();
        }
    }

    /** Re-read the row under a lock, within the same tenant, never a soft-deleted one. */
    private function lock(ContentCalendar $entry): ?ContentCalendar
    {
        return ContentCalendar::withoutGlobalScope(\App\Models\Scopes\BusinessScope::class)
            ->where('business_id', $entry->business_id)
            ->lockForUpdate()
            ->find($entry->id);
    }

    private function result(string $outcome, ?string $reason, ?ContentCalendar $entry): array
    {
        return ['outcome' => $outcome, 'reason' => $reason, 'entry' => $entry];
    }
}
