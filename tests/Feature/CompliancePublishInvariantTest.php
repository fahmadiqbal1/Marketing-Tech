<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\ContentComplianceAssessment;
use App\Models\SocialAccount;
use App\Services\ComplianceFilterService;
use App\Services\Social\SocialPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Compliance as a PUBLISH-TIME INVARIANT (adversarial audit, 2026-08-20 —
 * roadmap item 6).
 *
 * ContentComplianceAssessment recorded evidence (ADR-0002/G2-4) but nothing
 * ever read it back before publishing. An entry could reach a live platform
 * with a failed assessment, a stale one covering different text, or none at
 * all — the approval gate proves a human said yes to the COPY, not that the
 * regulated-claims check passed on the text actually going out.
 *
 * Enforced only for tenants on a real regulated rule pack: the 'general'
 * domain has empty regex lists, so demanding an assessment there would block
 * existing entries while proving nothing.
 */
class CompliancePublishInvariantTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = $this->makePublishReady(Business::factory()->create());
        $this->business->update([
            'settings' => array_merge($this->business->settings ?? [], [
                'compliance_domain' => 'healthcare_pk',
            ]),
        ]);
        $this->business->refresh();

        config([
            'services.social.auto_post_enabled' => true,
            'services.social.dry_run'           => true,
        ]);

        SocialAccount::create([
            'business_id'  => $this->business->id,
            'platform'     => 'instagram',
            'handle'       => 'clinic',
            'access_token' => 'token',
            'is_connected' => true,
        ]);
    }

    private function makeEntry(string $content = 'Book your dental check-up today.'): ContentCalendar
    {
        return ContentCalendar::create([
            'business_id'       => $this->business->id,
            'title'             => 'Clinic post',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => $content,
            'status'            => 'scheduled',
            'moderation_status' => 'approved',
            'scheduled_at'      => now()->subMinute(),
        ]);
    }

    private function recordAssessment(ContentCalendar $entry, array $overrides = []): ContentComplianceAssessment
    {
        return ContentComplianceAssessment::create(array_merge([
            'business_id'         => $this->business->id,
            'content_calendar_id' => $entry->id,
            'content_hash'        => hash('sha256', (string) $entry->draft_content),
            'rule_pack_version'   => ComplianceFilterService::RULE_PACK_VERSION,
            'domain'              => 'healthcare_pk',
            'severity'            => 'none',
            'passed'              => true,
            'indeterminate'       => false,
            'used_llm'            => false,
            'issues'              => [],
        ], $overrides));
    }

    public function test_regulated_content_with_no_compliance_assessment_is_refused(): void
    {
        $entry   = $this->makeEntry();
        $outcome = app(SocialPublisher::class)->publishEntry($entry);

        $this->assertSame(SocialPublisher::OUTCOME_COMPLIANCE_BLOCKED, $outcome['outcome']);
        $this->assertStringContainsString('no compliance assessment', $outcome['reason']);
    }

    public function test_regulated_content_with_a_passing_assessment_publishes(): void
    {
        $entry = $this->makeEntry();
        $this->recordAssessment($entry);

        $outcome = app(SocialPublisher::class)->publishEntry($entry);

        $this->assertSame(SocialPublisher::OUTCOME_SIMULATED, $outcome['outcome']);
    }

    public function test_regulated_content_with_a_failed_assessment_is_refused(): void
    {
        $entry = $this->makeEntry();
        $this->recordAssessment($entry, ['passed' => false, 'severity' => 'high']);

        $outcome = app(SocialPublisher::class)->publishEntry($entry);

        $this->assertSame(SocialPublisher::OUTCOME_COMPLIANCE_BLOCKED, $outcome['outcome']);
        $this->assertStringContainsString('failed', $outcome['reason']);
    }

    public function test_an_indeterminate_assessment_fails_closed(): void
    {
        // ComplianceFilterService deliberately surfaces an LLM outage on a
        // regulated domain as indeterminate rather than silently degrading to
        // regex-only. Publishing must respect that, not treat it as a pass.
        $entry = $this->makeEntry();
        $this->recordAssessment($entry, ['indeterminate' => true, 'passed' => false]);

        $outcome = app(SocialPublisher::class)->publishEntry($entry);

        $this->assertSame(SocialPublisher::OUTCOME_COMPLIANCE_BLOCKED, $outcome['outcome']);
        $this->assertStringContainsString('indeterminate', $outcome['reason']);
    }

    public function test_an_assessment_for_different_text_does_not_authorise_the_current_text(): void
    {
        // The real hazard: assessed clean, then the copy changed. The hash
        // binds the proof to the exact text going out.
        $entry = $this->makeEntry('Original safe copy.');
        $this->recordAssessment($entry);

        $entry->forceFill(['draft_content' => 'We guarantee a complete cure, no side effects.'])->save();

        $outcome = app(SocialPublisher::class)->publishEntry($entry->fresh());

        $this->assertSame(SocialPublisher::OUTCOME_COMPLIANCE_BLOCKED, $outcome['outcome']);
    }

    public function test_a_general_domain_tenant_is_not_blocked_by_the_regulated_invariant(): void
    {
        // 'general' has empty rule lists — requiring an assessment there would
        // block every pre-existing entry while proving nothing about safety.
        $this->business->update([
            'settings' => array_merge($this->business->settings ?? [], [
                'compliance_domain' => 'general',
            ]),
        ]);

        $entry   = $this->makeEntry();
        $outcome = app(SocialPublisher::class)->publishEntry($entry->fresh());

        $this->assertSame(SocialPublisher::OUTCOME_SIMULATED, $outcome['outcome']);
    }
}
