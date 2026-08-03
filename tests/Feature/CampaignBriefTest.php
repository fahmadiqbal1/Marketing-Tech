<?php

namespace Tests\Feature;

use App\Briefs\CampaignBrief;
use App\Models\Business;
use App\Models\Campaign;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "One typed strategic contract shared by campaign, agents, calendar, ads,
 * experiment and reporting modules."
 */
class CampaignBriefTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::factory()->create();
        User::factory()->create(['business_id' => $this->business->id]);
    }

    private function completeBriefArray(): array
    {
        return [
            'objective'   => ['type' => 'leads', 'statement' => 'Fill the autumn calendar', 'target' => '40 consultations by 30 Sept'],
            'audience'    => ['description' => 'Local families', 'insight' => 'They assume the wait is weeks.'],
            'offer'       => ['promise' => 'Same-week appointments', 'proof' => ['3-day average wait'], 'constraints' => ['No clinical outcome claims']],
            'plan'        => ['channels' => ['instagram'], 'funnel_stage' => 'middle', 'key_messages' => ['Same week']],
            'deliverables'=> [
                'items' => [['platform' => 'instagram', 'draft' => 'Book this week.', 'hashtags' => ['clinic']]],
                'creative_hypothesis' => 'Naming the wait time beats generic care messaging.',
            ],
            'commercials' => ['schedule_note' => 'Mondays', 'stop_conditions' => ['Stop above $40 CPL']],
            'measurement' => ['primary_metric' => 'Bookings', 'guardrail_metrics' => ['CPL'], 'source_of_truth' => 'Booking system', 'check_in' => 'Weekly'],
            'rationale'   => 'Wait time is the real objection.',
        ];
    }

    // ── Completeness ──────────────────────────────────────────────

    public function test_a_complete_brief_reports_no_gaps(): void
    {
        $brief = CampaignBrief::fromArray($this->completeBriefArray());

        $this->assertTrue($brief->isComplete(), implode(', ', $brief->gaps()));
        $this->assertSame(CampaignBrief::SCHEMA_VERSION, $brief->schemaVersion);
    }

    public function test_missing_sections_are_reported_by_name(): void
    {
        $data = $this->completeBriefArray();
        unset($data['measurement']['source_of_truth'], $data['commercials']['stop_conditions']);
        $data['objective']['target'] = null;

        $gaps = CampaignBrief::fromArray($data)->gaps();

        $this->assertContains('measurable target', $gaps);
        $this->assertContains('source of truth for the metric', $gaps);
        $this->assertContains('stop conditions', $gaps);
    }

    public function test_an_invalid_objective_type_is_a_gap(): void
    {
        $data = $this->completeBriefArray();
        $data['objective']['type'] = 'vibes';

        $this->assertContains(
            'objective type (awareness/leads/sales/retention)',
            CampaignBrief::fromArray($data)->gaps(),
        );
    }

    // ── Deliverables respect the DB enum ──────────────────────────

    public function test_unsupported_platforms_are_not_publishable(): void
    {
        $data = $this->completeBriefArray();
        $data['deliverables']['items'][] = ['platform' => 'youtube', 'draft' => 'Video script', 'hashtags' => []];

        $publishable = CampaignBrief::fromArray($data)->publishableDeliverables();

        $this->assertCount(1, $publishable);
        $this->assertSame('instagram', $publishable[0]['platform']);
    }

    public function test_empty_copy_is_not_publishable(): void
    {
        $data = $this->completeBriefArray();
        $data['deliverables']['items'] = [['platform' => 'instagram', 'draft' => '   ', 'hashtags' => []]];

        $this->assertSame([], CampaignBrief::fromArray($data)->publishableDeliverables());
    }

    public function test_tiktok_deliverables_default_to_reel(): void
    {
        $data = $this->completeBriefArray();
        $data['deliverables']['items'] = [['platform' => 'tiktok', 'draft' => 'Hook first.', 'hashtags' => []]];

        $this->assertSame('reel', CampaignBrief::fromArray($data)->publishableDeliverables()[0]['content_type']);
    }

    // ── Policy integration ────────────────────────────────────────

    public function test_policy_context_surfaces_budget_and_claims(): void
    {
        $data = $this->completeBriefArray();
        $data['commercials']['budget_usd'] = 750;

        $context = CampaignBrief::fromArray($data)->policyContext();

        $this->assertSame(750.0, $context['spend']);
        $this->assertTrue($context['new_offer']);
        $this->assertStringContainsString('Same-week appointments', $context['text']);
    }

    public function test_a_budgeted_brief_is_high_risk(): void
    {
        $data = $this->completeBriefArray();
        $data['commercials']['budget_usd'] = 750;

        $risk = app(\App\Governance\AutonomyPolicy::class)->assessRisk(
            \App\Governance\AutonomyPolicy::ACTION_CONTENT_APPROVE,
            CampaignBrief::fromArray($data)->policyContext(),
        );

        $this->assertSame(\App\Governance\RiskLevel::High, $risk);
    }

    // ── Legacy adapter ────────────────────────────────────────────

    public function test_a_legacy_concept_campaign_still_yields_a_brief(): void
    {
        $campaign = Campaign::create([
            'business_id' => $this->business->id,
            'name'        => 'Legacy',
            'type'        => 'social',
            'status'      => 'review',
            'concept'     => [
                'objective'    => 'Get more enquiries',
                'kpi'          => 'Enquiries per week',
                'audience'     => 'Local families',
                'channels'     => ['instagram'],
                'key_messages' => ['Open Saturdays'],
                'sample_posts' => [['platform' => 'instagram', 'content' => 'Open Saturdays.', 'hashtags' => ['clinic']]],
                'rationale'    => 'Availability is the differentiator.',
            ],
        ]);

        $brief = $campaign->brief();

        $this->assertNotNull($brief);
        $this->assertTrue($brief->isLegacy(), 'an adapted brief must be identifiable as lossy');
        $this->assertSame('Get more enquiries', $brief->objective['statement']);
        $this->assertCount(1, $brief->publishableDeliverables());

        // The adapter must NOT invent the sections the old concept never had.
        $this->assertFalse($brief->isComplete());
        $this->assertContains('stop conditions', $brief->gaps());
    }

    public function test_a_campaign_with_neither_brief_nor_concept_has_no_brief(): void
    {
        $campaign = Campaign::create([
            'business_id' => $this->business->id,
            'name'        => 'Bare',
            'type'        => 'social',
            'status'      => 'draft',
        ]);

        $this->assertNull($campaign->brief());
    }

    // ── Derived projection ────────────────────────────────────────

    public function test_concept_is_derived_from_the_brief_and_cannot_drift(): void
    {
        $brief   = CampaignBrief::fromArray($this->completeBriefArray());
        $concept = $brief->toConcept();

        $this->assertSame('Fill the autumn calendar', $concept['objective']);
        $this->assertSame('Bookings', $concept['kpi']);
        $this->assertSame('Local families', $concept['audience']);
        $this->assertCount(1, $concept['sample_posts']);
        $this->assertSame('Book this week.', $concept['sample_posts'][0]['content']);
    }

    public function test_round_trips_through_array(): void
    {
        $brief = CampaignBrief::fromArray($this->completeBriefArray());

        $this->assertEquals($brief->toArray(), CampaignBrief::fromArray($brief->toArray())->toArray());
    }

    // ── Schema is usable for structured output ────────────────────

    public function test_json_schema_constrains_platforms_and_objective_types(): void
    {
        $schema = CampaignBrief::jsonSchema();

        $this->assertSame('campaign_brief', $schema['name']);
        $this->assertSame(
            CampaignBrief::OBJECTIVES,
            $schema['schema']['properties']['objective']['properties']['type']['enum'],
        );
        $this->assertSame(
            CampaignBrief::PLATFORMS,
            $schema['schema']['properties']['deliverables']['properties']['items']['items']['properties']['platform']['enum'],
        );
    }
}
