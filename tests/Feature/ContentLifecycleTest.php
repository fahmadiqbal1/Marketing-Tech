<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\ContentComplianceAssessment;
use App\Services\AI\AnthropicService;
use App\Services\ComplianceFilterService;
use App\Services\Content\CalendarApprovalService;
use App\Services\Social\SocialPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Gate 2 (publication governance), ADR-0002 — the content lifecycle state
 * machine's behavioral acceptance list: publishing an entry that was never
 * approved, a stale approval after an edit, duplicate approve/reject
 * callbacks, a compliance-service outage on a regulated domain, manual
 * publish while auto-post is disabled, and generic CRUD no longer being able
 * to set publication state directly.
 */
class ContentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = $this->makePublishReady(Business::factory()->create());
    }

    private function draftEntry(array $overrides = []): ContentCalendar
    {
        return ContentCalendar::create(array_merge([
            'business_id'       => $this->business->id,
            'title'             => 'Test post',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => 'Original content',
            'status'            => 'draft',
            'moderation_status' => 'pending',
        ], $overrides));
    }

    // ── Publishing an entry that was never approved ─────────────────

    public function test_publishing_a_draft_entry_is_refused(): void
    {
        config(['services.social.auto_post_enabled' => true, 'services.social.dry_run' => true]);
        \App\Models\SocialAccount::create([
            'business_id' => $this->business->id, 'platform' => 'instagram',
            'handle' => 'x', 'access_token' => 't', 'is_connected' => true,
        ]);

        $entry = $this->draftEntry(['status' => 'draft', 'moderation_status' => 'pending']);

        $outcome = app(SocialPublisher::class)->publishEntry($entry, manual: true);

        // Never claims a receipt for content nobody approved.
        $this->assertDatabaseMissing('execution_receipts', ['subject_id' => $entry->id]);
        $this->assertNotSame(SocialPublisher::OUTCOME_PUBLISHED, $outcome['outcome']);
        $this->assertNotSame(SocialPublisher::OUTCOME_SIMULATED, $outcome['outcome']);
    }

    public function test_publishing_a_rejected_entry_is_refused(): void
    {
        config(['services.social.auto_post_enabled' => true, 'services.social.dry_run' => true]);
        \App\Models\SocialAccount::create([
            'business_id' => $this->business->id, 'platform' => 'instagram',
            'handle' => 'x', 'access_token' => 't', 'is_connected' => true,
        ]);

        $entry = $this->draftEntry(['status' => 'draft', 'moderation_status' => 'rejected']);

        $outcome = app(SocialPublisher::class)->publishEntry($entry, manual: true);

        $this->assertDatabaseMissing('execution_receipts', ['subject_id' => $entry->id]);
        $this->assertNotSame(SocialPublisher::OUTCOME_PUBLISHED, $outcome['outcome']);
        $this->assertNotSame(SocialPublisher::OUTCOME_SIMULATED, $outcome['outcome']);
    }

    // ── Stale approval after an edit ─────────────────────────────────

    public function test_editing_content_after_approval_invalidates_it(): void
    {
        $entry = $this->draftEntry();
        app(CalendarApprovalService::class)->approve($entry, 'op@example.com', 'test');

        $this->assertSame('approved', $entry->fresh()->moderation_status);

        $this->actingAs(\App\Models\User::factory()->create(['business_id' => $this->business->id]))
            ->putJson("/dashboard/api/content-calendar/{$entry->id}", [
                'draft_content' => 'A materially different message',
            ])
            ->assertSuccessful();

        $fresh = $entry->fresh();
        $this->assertSame('pending', $fresh->moderation_status);
        $this->assertSame('draft', $fresh->status);
        $this->assertArrayHasKey('approval_invalidated', $fresh->metadata);
    }

    public function test_editing_metadata_only_does_not_invalidate_approval(): void
    {
        $entry = $this->draftEntry();
        app(CalendarApprovalService::class)->approve($entry, 'op@example.com', 'test');

        $this->actingAs(\App\Models\User::factory()->create(['business_id' => $this->business->id]))
            ->putJson("/dashboard/api/content-calendar/{$entry->id}", [
                'hashtags' => ['#unchanged'],
            ])
            ->assertSuccessful();

        $this->assertSame('approved', $entry->fresh()->moderation_status);
    }

    // ── Generic CRUD can no longer set publication state directly ───

    public function test_generic_update_cannot_set_moderation_status_directly(): void
    {
        $entry = $this->draftEntry();

        $this->actingAs(\App\Models\User::factory()->create(['business_id' => $this->business->id]))
            ->putJson("/dashboard/api/content-calendar/{$entry->id}", [
                'moderation_status' => 'approved',
                'status'            => 'scheduled',
            ])
            ->assertSuccessful();

        $fresh = $entry->fresh();
        // The request is accepted (unknown keys are simply not in $validated),
        // but the values are never touched — approve() is the only path.
        $this->assertSame('pending', $fresh->moderation_status);
        $this->assertSame('draft', $fresh->status);
    }

    // ── Duplicate / conflicting approve-reject callbacks ─────────────

    public function test_re_approving_an_already_approved_entry_is_a_safe_no_op(): void
    {
        $entry = $this->draftEntry();
        $service = app(CalendarApprovalService::class);

        $service->approve($entry, 'op@example.com', 'first');
        $service->approve($entry->fresh(), 'op@example.com', 'duplicate_callback');

        $this->assertSame('approved', $entry->fresh()->moderation_status);
    }

    public function test_approving_an_already_rejected_entry_throws_instead_of_clobbering(): void
    {
        $entry = $this->draftEntry();
        $service = app(CalendarApprovalService::class);

        $service->reject($entry, 'not on brand', 'op@example.com', 'test');

        $this->expectException(\DomainException::class);
        $service->approve($entry, 'op2@example.com', 'racing_action');
    }

    public function test_rejecting_an_already_approved_entry_throws_instead_of_clobbering(): void
    {
        $entry = $this->draftEntry();
        $service = app(CalendarApprovalService::class);

        $service->approve($entry, 'op@example.com', 'test');

        $this->expectException(\DomainException::class);
        $service->reject($entry, 'changed my mind', 'op2@example.com', 'racing_action');
    }

    public function test_dashboard_approve_returns_409_on_conflict_not_a_500(): void
    {
        $entry = $this->draftEntry();
        app(CalendarApprovalService::class)->reject($entry, 'no', 'op@example.com', 'test');

        $this->actingAs(\App\Models\User::factory()->create(['business_id' => $this->business->id]))
            ->postJson("/dashboard/api/content-calendar/{$entry->id}/approve")
            ->assertStatus(409);
    }

    // ── Regulated-domain compliance outage is indeterminate, not a pass ─

    public function test_regulated_domain_llm_outage_is_indeterminate_and_blocks(): void
    {
        $this->business->update(['settings' => array_merge($this->business->settings ?? [], [
            'compliance_domain' => 'healthcare_pk',
        ])]);

        $this->mock(AnthropicService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('chat')->andThrow(new \RuntimeException('provider unavailable'));
        });

        $result = app(ComplianceFilterService::class)->evaluate(
            'A perfectly clean, compliant caption with no red flags.',
            $this->business,
            'instagram',
        );

        $this->assertTrue($result['indeterminate']);
        $this->assertFalse($result['passed'], 'indeterminate must block the same way a hard fail does');
    }

    public function test_general_domain_llm_outage_still_degrades_to_regex_only(): void
    {
        // compliance_domain left unset -> 'general', which carries no
        // regulatory stakes on the LLM layer.
        $this->mock(AnthropicService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('chat')->andThrow(new \RuntimeException('provider unavailable'));
        });

        $result = app(ComplianceFilterService::class)->evaluate(
            'A perfectly clean caption.',
            $this->business,
            'instagram',
        );

        $this->assertFalse($result['indeterminate']);
        $this->assertTrue($result['passed']);
    }

    public function test_indeterminate_compliance_forces_pending_even_when_policy_would_auto_approve(): void
    {
        $entry = $this->draftEntry(['moderation_status' => 'pending', 'status' => 'draft']);

        [$status] = app(CalendarApprovalService::class)->applyInitialModeration(
            $entry,
            ['text' => $entry->draft_content, 'platform' => 'instagram'],
            forcePending: true,
        );

        $this->assertSame('pending', $status);
        $this->assertSame('pending', $entry->moderation_status);
        $this->assertSame('draft', $entry->status, 'a forced-pending entry must not also be scheduled');
    }

    // ── Compliance evidence trail (G2-4) ─────────────────────────────

    public function test_evaluate_and_record_stores_a_queryable_assessment(): void
    {
        $this->mock(AnthropicService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('chat')->andReturn(['issues' => []]);
        });

        $entry = $this->draftEntry();

        app(ComplianceFilterService::class)->evaluateAndRecord('Some caption text', $this->business, 'instagram', $entry);

        $this->assertDatabaseHas('content_compliance_assessments', [
            'business_id'         => $this->business->id,
            'content_calendar_id' => $entry->id,
            'content_hash'        => hash('sha256', 'Some caption text'),
        ]);
    }

    // ── Manual publish bypasses the scheduler's auto-post flag ───────

    public function test_manual_publish_works_even_when_auto_post_is_disabled(): void
    {
        config(['services.social.auto_post_enabled' => false, 'services.social.dry_run' => true]);
        \App\Models\SocialAccount::create([
            'business_id' => $this->business->id, 'platform' => 'instagram',
            'handle' => 'x', 'access_token' => 't', 'is_connected' => true,
        ]);

        $entry = $this->draftEntry();
        app(CalendarApprovalService::class)->approve($entry, 'op@example.com', 'test');

        $outcome = app(SocialPublisher::class)->publishEntry($entry->fresh(), manual: true);

        $this->assertSame(SocialPublisher::OUTCOME_SIMULATED, $outcome['outcome']);
    }

    public function test_scheduler_publish_stays_blocked_when_auto_post_is_disabled(): void
    {
        config(['services.social.auto_post_enabled' => false, 'services.social.dry_run' => true]);

        $entry = $this->draftEntry();
        app(CalendarApprovalService::class)->approve($entry, 'op@example.com', 'test');

        $outcome = app(SocialPublisher::class)->publishEntry($entry->fresh());

        $this->assertSame(SocialPublisher::OUTCOME_DISABLED, $outcome['outcome']);
    }
}
