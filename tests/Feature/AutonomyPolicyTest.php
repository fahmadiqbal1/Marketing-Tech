<?php

namespace Tests\Feature;

use App\Governance\AutonomyLevel;
use App\Governance\AutonomyPolicy;
use App\Governance\ClientReadinessService;
use App\Governance\PolicyDecision;
use App\Governance\RiskLevel;
use App\Models\Business;
use App\Models\BusinessProfile;
use App\Models\ContentCalendar;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Approvals are policy-driven and auditable."
 *
 * Approval logic used to live in five places with no shared vocabulary and no
 * recorded reason. These tests pin the single decision path.
 */
class AutonomyPolicyTest extends TestCase
{
    use RefreshDatabase;

    private AutonomyPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = app(AutonomyPolicy::class);
    }

    /** A client set up well enough to reach the requested ceiling. */
    private function readyBusiness(AutonomyLevel $level = AutonomyLevel::GuardedAuto): Business
    {
        $business = Business::factory()->create([
            'autonomy_level' => $level->value,
            'settings'       => [
                'onboarding_completed'  => true,
                'objectives'            => ['Book 20 consultations/month'],
                'max_ai_usd_per_month'  => 50,
            ],
        ]);

        User::factory()->create(['business_id' => $business->id]);

        BusinessProfile::create([
            'business_id' => $business->id,
            'identity'    => ['name' => 'Test Clinic'],
            'services'    => ['consultation'],
            'brand_voice' => ['operator_guidance' => 'Warm, plain English.'],
        ]);

        SocialAccount::create([
            'business_id'        => $business->id,
            'platform'           => 'instagram',
            // social_accounts has a GLOBAL unique (platform, handle) — a real
            // handle is unique per platform, so fixtures must be too. Use the
            // whole id: these UUIDs are time-ordered and share a leading chunk.
            'handle'             => 'clinic-' . $business->id,
            'access_token'       => 'token',
            'is_connected'       => true,
            'connection_healthy' => true,
        ]);

        app(ClientReadinessService::class)->forget($business);

        return $business->fresh();
    }

    // ── Autonomy levels ───────────────────────────────────────────

    public function test_guarded_auto_allows_low_risk_content(): void
    {
        $decision = $this->policy->decide(
            $this->readyBusiness(),
            AutonomyPolicy::ACTION_CONTENT_PUBLISH,
            ['text' => 'Open Saturday mornings this month.'],
        );

        $this->assertTrue($decision->isAllowed(), $decision->reason);
        $this->assertSame(RiskLevel::Low, $decision->risk);
        $this->assertSame(PolicyDecision::POLICY_VERSION, $decision->policyVersion);
    }

    public function test_approval_required_never_auto_approves_even_low_risk(): void
    {
        $decision = $this->policy->decide(
            $this->readyBusiness(AutonomyLevel::ApprovalRequired),
            AutonomyPolicy::ACTION_CONTENT_PUBLISH,
            ['text' => 'Open Saturday mornings.'],
        );

        $this->assertTrue($decision->needsApproval(), $decision->reason);
    }

    public function test_draft_only_denies_outbound_actions(): void
    {
        $decision = $this->policy->decide(
            $this->readyBusiness(AutonomyLevel::DraftOnly),
            AutonomyPolicy::ACTION_CONTENT_PUBLISH,
            ['text' => 'Anything at all.'],
        );

        $this->assertTrue($decision->isDenied(), $decision->reason);
    }

    public function test_suspended_business_denies_everything(): void
    {
        $business = $this->readyBusiness();
        $business->forceFill(['is_active' => false])->save();
        app(ClientReadinessService::class)->forget($business);

        $decision = $this->policy->decide($business->fresh(), AutonomyPolicy::ACTION_CONTENT_PUBLISH);

        $this->assertTrue($decision->isDenied());
        $this->assertSame(AutonomyLevel::Suspended, $decision->autonomy);
    }

    public function test_no_business_is_always_denied(): void
    {
        $this->assertTrue(
            $this->policy->decide(null, AutonomyPolicy::ACTION_CONTENT_PUBLISH)->isDenied()
        );
    }

    // ── Risk escalation ───────────────────────────────────────────

    public function test_budget_changes_are_high_risk_and_need_approval(): void
    {
        $decision = $this->policy->decide(
            $this->readyBusiness(),
            AutonomyPolicy::ACTION_ADS_BUDGET_CHANGE,
            ['spend' => 500],
        );

        $this->assertSame(RiskLevel::High, $decision->risk);
        $this->assertTrue($decision->needsApproval(), $decision->reason);
    }

    public function test_regulated_claims_escalate_to_high_risk(): void
    {
        $decision = $this->policy->decide(
            $this->readyBusiness(),
            AutonomyPolicy::ACTION_CONTENT_PUBLISH,
            ['text' => 'Our treatment is clinically proven to cure back pain.'],
        );

        $this->assertSame(RiskLevel::High, $decision->risk);
        $this->assertTrue($decision->needsApproval(), $decision->reason);
    }

    public function test_bulk_actions_escalate_to_high_risk(): void
    {
        $decision = $this->policy->decide(
            $this->readyBusiness(),
            AutonomyPolicy::ACTION_CONTENT_PUBLISH,
            ['text' => 'Routine post.', 'item_count' => 40],
        );

        $this->assertSame(RiskLevel::High, $decision->risk);
        $this->assertTrue($decision->needsApproval());
    }

    public function test_critical_risk_is_never_autonomous(): void
    {
        $decision = $this->policy->decide(
            $this->readyBusiness(),
            AutonomyPolicy::ACTION_DESTRUCTIVE,
            ['destructive' => true],
        );

        $this->assertTrue($decision->isDenied());
        $this->assertSame(RiskLevel::Critical, $decision->risk);
    }

    public function test_unknown_actions_default_to_medium_not_low(): void
    {
        $decision = $this->policy->decide($this->readyBusiness(), 'something.nobody.registered');

        $this->assertSame(RiskLevel::Medium, $decision->risk);
        $this->assertTrue($decision->needsApproval());
    }

    // ── Readiness caps configured autonomy ────────────────────────

    public function test_readiness_caps_autonomy_below_what_is_configured(): void
    {
        // Configured for Guarded Auto but nothing is set up.
        $bare = Business::factory()->create(['autonomy_level' => AutonomyLevel::GuardedAuto->value]);
        app(ClientReadinessService::class)->forget($bare);

        $ceiling = app(ClientReadinessService::class)->autonomyCeiling($bare);

        $this->assertTrue($ceiling->rank() < AutonomyLevel::GuardedAuto->rank());

        $decision = $this->policy->decide($bare, AutonomyPolicy::ACTION_CONTENT_PUBLISH, ['text' => 'Hi']);
        $this->assertFalse($decision->isAllowed(), 'An unready client must not publish autonomously');
    }

    public function test_readiness_reports_blocking_checks(): void
    {
        $bare      = Business::factory()->create();
        $readiness = app(ClientReadinessService::class)->assess($bare, fresh: true);

        $this->assertSame(ClientReadinessService::READINESS_VERSION, $readiness['version']);
        $this->assertNotEmpty($readiness['blocking']);
        $this->assertLessThan(100, $readiness['score']);
    }

    public function test_ready_business_reaches_guarded_auto_ceiling(): void
    {
        $readiness = app(ClientReadinessService::class)->assess($this->readyBusiness(), fresh: true);

        $this->assertSame(AutonomyLevel::GuardedAuto->value, $readiness['ceiling'], json_encode($readiness['blocking']));
    }

    // ── Calendar moderation is a policy decision ──────────────────

    public function test_moderation_status_follows_policy(): void
    {
        [$statusReady] = $this->policy->moderationStatusFor($this->readyBusiness(), ['text' => 'Open Saturdays.']);
        $this->assertSame('auto_approved', $statusReady);

        [$statusManual] = $this->policy->moderationStatusFor(
            $this->readyBusiness(AutonomyLevel::ApprovalRequired),
            ['text' => 'Open Saturdays.'],
        );
        $this->assertSame('pending', $statusManual);
    }

    public function test_decision_is_stamped_onto_the_entry_for_the_approval_ui(): void
    {
        $business = $this->readyBusiness(AutonomyLevel::ApprovalRequired);

        $entry = ContentCalendar::create([
            'business_id'       => $business->id,
            'title'             => 'Test',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => 'Body',
            'status'            => 'draft',
            'moderation_status' => 'pending',
        ]);

        [, $decision] = $this->policy->moderationStatusFor($business, ['text' => 'Body']);
        $this->policy->stamp($entry, $decision);
        $entry->save();

        $stamped = $entry->fresh()->metadata['policy'];
        $this->assertSame(PolicyDecision::REQUIRES_APPROVAL, $stamped['outcome']);
        $this->assertNotEmpty($stamped['reason']);
        $this->assertSame(PolicyDecision::POLICY_VERSION, $stamped['policy_version']);
    }

    public function test_denials_are_recorded_as_system_events(): void
    {
        $this->policy->decideAndRecord(
            $this->readyBusiness(AutonomyLevel::DraftOnly),
            AutonomyPolicy::ACTION_CONTENT_PUBLISH,
            ['text' => 'x'],
        );

        $this->assertDatabaseHas('system_events', [
            'event_type' => 'policy.denied',
            'severity'   => 'warning',
        ]);
    }
}
