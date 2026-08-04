<?php

namespace Tests\Feature;

use App\Governance\AutonomyLevel;
use App\Governance\AutonomyPromoter;
use App\Governance\ClientReadinessService;
use App\Governance\DecisionJournal;
use App\Jobs\SettleDecisionOutcomes;
use App\Models\AgentJob;
use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\DecisionRecord;
use App\Models\Scopes\BusinessScope;
use App\Models\User;
use App\Outcomes\AttributionModel;
use App\Outcomes\OutcomeLedger;
use App\Outcomes\OutcomeStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * "Decision journal: records the goal, evidence, options, decision, approval,
 * result, and lesson for every material marketing decision."
 */
class DecisionJournalTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $user;
    private DecisionJournal $journal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = $this->makePublishReady(Business::factory()->create([
            'settings' => ['onboarding_completed' => true],
        ]));
        $this->user    = User::where('business_id', $this->business->id)->first();
        $this->journal = app(DecisionJournal::class);
    }

    private function entry(array $attrs = []): ContentCalendar
    {
        return ContentCalendar::create(array_merge([
            'business_id'       => $this->business->id,
            'title'             => 'Saturday hours',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => 'We are open Saturday mornings.',
            'status'            => 'draft',
            'moderation_status' => 'pending',
        ], $attrs));
    }

    // ── Recording ─────────────────────────────────────────────────

    public function test_an_approval_is_journalled_with_goal_evidence_and_options(): void
    {
        $entry = $this->entry();

        $this->actingAs($this->user)
            ->postJson("/dashboard/api/content-calendar/{$entry->id}/approve")
            ->assertSuccessful();

        $record = DecisionRecord::withoutGlobalScope(BusinessScope::class)->firstOrFail();

        $this->assertSame(DecisionRecord::SUBJECT_CONTENT, $record->subject_type);
        $this->assertSame($entry->id, $record->subject_id);
        $this->assertStringContainsString('Saturday hours', $record->goal);
        $this->assertStringContainsString('Approved', $record->decision);
        $this->assertSame(DecisionRecord::BY_OPERATOR, $record->decided_by);
        $this->assertSame($this->user->email, $record->decided_by_ref);
        $this->assertContains('reject', $record->options);
        $this->assertSame($this->user->email, $record->approval['by']);
        $this->assertTrue($record->isOpen(), 'result is unknown at decision time');
    }

    public function test_a_rejection_is_journalled_too(): void
    {
        $entry = $this->entry();

        $this->actingAs($this->user)
            ->postJson("/dashboard/api/content-calendar/{$entry->id}/reject", ['reason' => 'Off brand'])
            ->assertSuccessful();

        $record = DecisionRecord::withoutGlobalScope(BusinessScope::class)->firstOrFail();

        $this->assertStringContainsString('Off brand', $record->decision);
    }

    public function test_bulk_approval_journals_each_decision(): void
    {
        $a = $this->entry(['title' => 'A']);
        $b = $this->entry(['title' => 'B']);

        $this->actingAs($this->user)
            ->postJson('/dashboard/api/approvals/bulk-approve', ['ids' => [$a->id, $b->id]])
            ->assertSuccessful();

        $this->assertSame(2, DecisionRecord::withoutGlobalScope(BusinessScope::class)->count());
    }

    public function test_an_autonomy_change_is_journalled(): void
    {
        $this->journal->recordAutonomyChange(
            business:  $this->business,
            from:      AutonomyLevel::ApprovalRequired,
            to:        AutonomyLevel::GuardedAuto,
            decidedBy: DecisionRecord::BY_OPERATOR,
            rationale: 'Earned it.',
        );

        $record = DecisionRecord::withoutGlobalScope(BusinessScope::class)
            ->forSubject(DecisionRecord::SUBJECT_AUTONOMY, $this->business->id)
            ->firstOrFail();

        $this->assertStringContainsString('Approval required → Guarded auto', $record->decision);
    }

    public function test_journal_never_breaks_the_thing_it_journals(): void
    {
        // A subject_type longer than the column can hold would throw on insert.
        $result = $this->journal->record(
            businessId:  $this->business->id,
            subjectType: str_repeat('x', 500),
            subjectId:   null,
            goal:        'g',
            decision:    'd',
            decidedBy:   DecisionRecord::BY_SYSTEM,
        );

        $this->assertNull($result, 'a failed journal write degrades instead of throwing');
    }

    public function test_records_are_tenant_scoped(): void
    {
        $other = Business::factory()->create();
        $this->journal->record($other->id, DecisionRecord::SUBJECT_CONTENT, null, 'theirs', 'd', DecisionRecord::BY_SYSTEM);
        $this->journal->record($this->business->id, DecisionRecord::SUBJECT_CONTENT, null, 'mine', 'd', DecisionRecord::BY_SYSTEM);

        $this->actingAs($this->user);

        $this->assertSame(1, DecisionRecord::count());
    }

    // ── Closing the loop ──────────────────────────────────────────

    public function test_result_and_lesson_are_attached_when_the_outcome_is_known(): void
    {
        $entry = $this->entry(['status' => 'published', 'moderation_status' => 'approved', 'published_at' => now()->subDays(8)]);

        $this->journal->record(
            businessId:  $this->business->id,
            subjectType: DecisionRecord::SUBJECT_CONTENT,
            subjectId:   $entry->id,
            goal:        'Publish it',
            decision:    'Approved',
            decidedBy:   DecisionRecord::BY_OPERATOR,
        );

        DecisionRecord::withoutGlobalScope(BusinessScope::class)
            ->first()->forceFill(['occurred_at' => now()->subDays(9)])->saveQuietly();

        app(OutcomeLedger::class)->record(
            businessId:        $this->business->id,
            stage:             OutcomeStage::Conversion,
            occurredAt:        Carbon::now()->subDays(3),
            source:            'manual',
            dedupeKey:         'conv-1',
            quantity:          3,
            attribution:       AttributionModel::Declared,
            contentCalendarId: $entry->id,
        );

        (new SettleDecisionOutcomes)->handle($this->journal);

        $record = DecisionRecord::withoutGlobalScope(BusinessScope::class)->firstOrFail();

        $this->assertFalse($record->isOpen());
        $this->assertSame(3, $record->result['conversions']);
        $this->assertStringContainsString('Worth repeating', $record->lesson);
        $this->assertNotNull($record->reviewed_at);
    }

    public function test_a_published_post_with_no_metrics_is_reported_as_unjudgeable(): void
    {
        $entry = $this->entry(['status' => 'published', 'moderation_status' => 'approved', 'published_at' => now()->subDays(8)]);

        $this->journal->record($this->business->id, DecisionRecord::SUBJECT_CONTENT, $entry->id, 'g', 'Approved', DecisionRecord::BY_OPERATOR);
        DecisionRecord::withoutGlobalScope(BusinessScope::class)
            ->first()->forceFill(['occurred_at' => now()->subDays(9)])->saveQuietly();

        (new SettleDecisionOutcomes)->handle($this->journal);

        // Honest: no data means the decision cannot be judged, not that it failed.
        $this->assertStringContainsString(
            'cannot be judged',
            DecisionRecord::withoutGlobalScope(BusinessScope::class)->first()->lesson,
        );
    }

    public function test_an_approved_post_that_never_shipped_says_so(): void
    {
        $entry = $this->entry(['status' => 'failed', 'moderation_status' => 'approved']);

        $this->journal->record($this->business->id, DecisionRecord::SUBJECT_CONTENT, $entry->id, 'g', 'Approved', DecisionRecord::BY_OPERATOR);
        DecisionRecord::withoutGlobalScope(BusinessScope::class)
            ->first()->forceFill(['occurred_at' => now()->subDays(9)])->saveQuietly();

        (new SettleDecisionOutcomes)->handle($this->journal);

        $this->assertStringContainsString(
            'Approval was not the constraint',
            DecisionRecord::withoutGlobalScope(BusinessScope::class)->first()->lesson,
        );
    }

    public function test_recent_decisions_are_left_open(): void
    {
        $entry = $this->entry(['status' => 'published', 'moderation_status' => 'approved']);
        $this->journal->record($this->business->id, DecisionRecord::SUBJECT_CONTENT, $entry->id, 'g', 'Approved', DecisionRecord::BY_OPERATOR);

        (new SettleDecisionOutcomes)->handle($this->journal);

        // Settling early would record "no result" as the result.
        $this->assertTrue(DecisionRecord::withoutGlobalScope(BusinessScope::class)->first()->isOpen());
    }

    public function test_an_already_settled_decision_is_not_rewritten(): void
    {
        $entry = $this->entry();

        $this->journal->record($this->business->id, DecisionRecord::SUBJECT_CONTENT, $entry->id, 'g', 'Approved', DecisionRecord::BY_OPERATOR);
        $this->journal->attachResult(DecisionRecord::SUBJECT_CONTENT, $entry->id, ['status' => 'first'], 'first lesson');

        $this->assertNull(
            $this->journal->attachResult(DecisionRecord::SUBJECT_CONTENT, $entry->id, ['status' => 'second'], 'second lesson'),
        );

        $this->assertSame('first', DecisionRecord::withoutGlobalScope(BusinessScope::class)->first()->result['status']);
    }
}
