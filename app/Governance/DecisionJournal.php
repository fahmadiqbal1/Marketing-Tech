<?php

namespace App\Governance;

use App\Models\DecisionRecord;
use App\Models\Scopes\BusinessScope;
use Illuminate\Support\Facades\Log;

/**
 * Records why a material decision was made, and later whether it worked.
 *
 * Every input already existed somewhere — a PolicyDecision in calendar
 * metadata, an approval in another blob, a publish receipt in its own table, an
 * outcome in the ledger. Nothing joined them, so the platform could say what it
 * did but not why, on what evidence, or whether it helped. This is the join.
 *
 * Writing to the journal must never break the thing being journalled: every
 * method degrades to a logged warning rather than throwing.
 */
class DecisionJournal
{
    /**
     * @param array<int, string> $options what else was on the table
     */
    public function record(
        ?string          $businessId,
        string           $subjectType,
        ?string          $subjectId,
        string           $goal,
        string           $decision,
        string           $decidedBy,
        array            $evidence = [],
        array            $options = [],
        ?PolicyDecision  $policy = null,
        array            $approval = [],
        ?string          $decidedByRef = null,
    ): ?DecisionRecord {
        try {
            return DecisionRecord::withoutGlobalScope(BusinessScope::class)->create([
                'business_id'    => $businessId,
                'subject_type'   => $subjectType,
                'subject_id'     => $subjectId,
                'goal'           => $goal,
                'evidence'       => $evidence,
                'options'        => $options,
                'decision'       => $decision,
                'decided_by'     => $decidedBy,
                'decided_by_ref' => $decidedByRef,
                'policy'         => $policy?->toArray() ?? [],
                'approval'       => $approval,
                'occurred_at'    => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('DecisionJournal: could not record decision', [
                'subject_type' => $subjectType,
                'subject_id'   => $subjectId,
                'error'        => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Close the loop: attach what actually happened, and what we learned.
     *
     * Only the most recent OPEN decision for a subject is settled — a subject
     * can be decided about more than once, and an already-reviewed decision is
     * history that must not be rewritten.
     */
    public function attachResult(string $subjectType, string $subjectId, array $result, ?string $lesson = null): ?DecisionRecord
    {
        try {
            $record = DecisionRecord::withoutGlobalScope(BusinessScope::class)
                ->forSubject($subjectType, $subjectId)
                ->open()
                ->latest('occurred_at')
                ->first();

            if (! $record) {
                return null;
            }

            $record->update([
                'result'      => $result,
                'lesson'      => $lesson,
                'reviewed_at' => now(),
            ]);

            return $record->fresh();
        } catch (\Throwable $e) {
            Log::warning('DecisionJournal: could not attach result', [
                'subject_type' => $subjectType,
                'subject_id'   => $subjectId,
                'error'        => $e->getMessage(),
            ]);

            return null;
        }
    }

    // ── Convenience recorders for the decisions that matter ───────

    /** An operator approving (or rejecting) content. */
    public function recordApproval(
        \App\Models\ContentCalendar $entry,
        string                      $decision,
        string                      $operatorEmail,
        string                      $via,
    ): ?DecisionRecord {
        $policy = $entry->metadata['policy'] ?? [];

        return $this->record(
            businessId:   $entry->business_id,
            subjectType:  DecisionRecord::SUBJECT_CONTENT,
            subjectId:    $entry->id,
            goal:         'Publish "' . $entry->title . '" to ' . $entry->platform,
            decision:     $decision,
            decidedBy:    DecisionRecord::BY_OPERATOR,
            decidedByRef: $operatorEmail,
            evidence:     array_filter([
                'risk'            => $policy['risk'] ?? null,
                'policy_reason'   => $policy['reason'] ?? null,
                'age_hours'       => (int) $entry->created_at->diffInHours(now()),
                'campaign_id'     => $entry->campaign_id,
            ]),
            options:      ['approve', 'reject', 'let it expire'],
            approval:     ['by' => $operatorEmail, 'at' => now()->toIso8601String(), 'via' => $via],
        );
    }

    /** A change in how much a client's agents may do unattended. */
    public function recordAutonomyChange(
        \App\Models\Business $business,
        AutonomyLevel        $from,
        AutonomyLevel        $to,
        string               $decidedBy,
        string               $rationale,
        array                $evidence = [],
        ?string              $decidedByRef = null,
    ): ?DecisionRecord {
        return $this->record(
            businessId:   $business->id,
            subjectType:  DecisionRecord::SUBJECT_AUTONOMY,
            subjectId:    $business->id,
            goal:         "Set how much {$business->name}'s agents may do without a person",
            decision:     "{$from->label()} → {$to->label()}: {$rationale}",
            decidedBy:    $decidedBy,
            decidedByRef: $decidedByRef,
            evidence:     $evidence,
            options:      collect(AutonomyLevel::cases())->map(fn ($l) => $l->label())->all(),
        );
    }
}
