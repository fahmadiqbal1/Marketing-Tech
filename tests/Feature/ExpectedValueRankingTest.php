<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\User;
use App\Outcomes\AttributionModel;
use App\Outcomes\ExpectedValueRanker;
use App\Outcomes\OutcomeLedger;
use App\Outcomes\OutcomeStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * "Portfolio strategist: reallocates operator attention by expected value and
 * risk."
 *
 * The constraint under test: a monetary estimate appears only when the client's
 * own ledger supports it. An invented figure would silently reorder the
 * operator's day around a number nobody measured.
 */
class ExpectedValueRankingTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private ExpectedValueRanker $ranker;
    private OutcomeLedger $ledger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::factory()->create();
        User::factory()->create(['business_id' => $this->business->id]);
        $this->ranker = app(ExpectedValueRanker::class);
        $this->ledger = app(OutcomeLedger::class);
    }

    private function measuredClient(): void
    {
        // 10 published posts, 5 conversions, $1,000 revenue
        // → $200/conversion, 0.5 conversions/post → $100 of value per post.
        for ($i = 0; $i < 10; $i++) {
            ContentCalendar::create([
                'business_id'       => $this->business->id,
                'title'             => "Post {$i}",
                'platform'          => 'instagram',
                'content_type'      => 'post',
                'draft_content'     => 'Body.',
                'status'            => 'published',
                'moderation_status' => 'approved',
                'published_at'      => now()->subDays(10),
            ]);
        }

        $this->ledger->record($this->business->id, OutcomeStage::Conversion, Carbon::now()->subDays(5), 'manual', 'c1', quantity: 5, attribution: AttributionModel::Declared);
        $this->ledger->record($this->business->id, OutcomeStage::Revenue, Carbon::now()->subDays(5), 'manual', 'r1', valueUsd: 1000.0, attribution: AttributionModel::Declared);
    }

    // ── Honesty ───────────────────────────────────────────────────

    public function test_an_unmeasured_client_gets_no_dollar_figure(): void
    {
        $stake = $this->ranker->valueAtStake($this->business, 'pending_approvals', 4);

        $this->assertNull($stake['value_usd']);
        $this->assertSame('severity', $stake['basis']);
        $this->assertStringContainsString('ranked by severity, not value', $stake['explanation']);
    }

    public function test_too_few_conversions_is_still_unmeasured(): void
    {
        $this->ledger->record($this->business->id, OutcomeStage::Conversion, Carbon::now()->subDay(), 'manual', 'c1', quantity: 1, attribution: AttributionModel::Declared);
        $this->ledger->record($this->business->id, OutcomeStage::Revenue, Carbon::now()->subDay(), 'manual', 'r1', valueUsd: 500.0, attribution: AttributionModel::Declared);

        $this->assertFalse($this->ranker->economics($this->business)['measured']);
    }

    public function test_revenue_without_conversions_is_unmeasured(): void
    {
        $this->ledger->record($this->business->id, OutcomeStage::Revenue, Carbon::now()->subDay(), 'manual', 'r1', valueUsd: 5000.0, attribution: AttributionModel::Declared);

        $this->assertNull($this->ranker->economics($this->business)['revenue_per_conversion']);
    }

    // ── Measurement ───────────────────────────────────────────────

    public function test_a_measured_client_yields_unit_economics(): void
    {
        $this->measuredClient();

        $econ = $this->ranker->economics($this->business);

        $this->assertTrue($econ['measured']);
        $this->assertEqualsWithDelta(200.0, $econ['revenue_per_conversion'], 0.01);
        $this->assertEqualsWithDelta(0.5, $econ['conversions_per_post'], 0.01);
    }

    public function test_value_at_stake_scales_with_the_number_of_items(): void
    {
        $this->measuredClient();

        $stake = $this->ranker->valueAtStake($this->business, 'pending_approvals', 4);

        // 4 items × 0.5 conversions/post × $200 = $400
        $this->assertEqualsWithDelta(400.0, $stake['value_usd'], 0.01);
        $this->assertSame('measured', $stake['basis']);
        $this->assertStringContainsString('per conversion', $stake['explanation']);
    }

    // ── Ranking ───────────────────────────────────────────────────

    public function test_risk_outranks_value(): void
    {
        $ranked = $this->ranker->rank([
            ['severity' => 'info',  'priority' => 50, 'value_usd' => 5000.0, 'label' => 'lucrative'],
            ['severity' => 'error', 'priority' => 90, 'value_usd' => null,   'label' => 'broken'],
        ]);

        // A broken integration is already costing something; an opportunity is not.
        $this->assertSame('broken', $ranked[0]['label']);
    }

    public function test_within_a_severity_higher_value_comes_first(): void
    {
        $ranked = $this->ranker->rank([
            ['severity' => 'info', 'priority' => 50, 'value_usd' => 100.0,  'label' => 'small'],
            ['severity' => 'info', 'priority' => 50, 'value_usd' => 900.0,  'label' => 'large'],
        ]);

        $this->assertSame('large', $ranked[0]['label']);
    }

    public function test_a_measured_item_beats_an_unmeasured_one_at_equal_severity(): void
    {
        $ranked = $this->ranker->rank([
            ['severity' => 'info', 'priority' => 60, 'value_usd' => null,  'label' => 'unmeasured'],
            ['severity' => 'info', 'priority' => 50, 'value_usd' => 10.0,  'label' => 'measured'],
        ]);

        $this->assertSame('measured', $ranked[0]['label']);
    }

    public function test_unmeasured_items_fall_back_to_severity_priority(): void
    {
        $ranked = $this->ranker->rank([
            ['severity' => 'warning', 'priority' => 60, 'value_usd' => null, 'label' => 'low'],
            ['severity' => 'warning', 'priority' => 80, 'value_usd' => null, 'label' => 'high'],
        ]);

        $this->assertSame('high', $ranked[0]['label']);
    }

    // ── Surfaced on the cockpit ───────────────────────────────────

    public function test_portfolio_attention_carries_the_value_basis(): void
    {
        $hq       = Business::factory()->create(['settings' => ['onboarding_completed' => true]]);
        $operator = User::factory()->create(['business_id' => $hq->id, 'role' => 'superadmin']);

        ContentCalendar::create([
            'business_id'       => $this->business->id,
            'title'             => 'Waiting',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => 'Body.',
            'status'            => 'draft',
            'moderation_status' => 'pending',
        ]);

        $attention = $this->actingAs($operator)
            ->getJson('/admin/portfolio/overview')
            ->assertSuccessful()
            ->json('attention');

        $this->assertNotEmpty($attention);
        $this->assertArrayHasKey('value_basis', $attention[0]);
    }
}
