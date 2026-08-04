<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Campaign;
use App\Models\OutcomeEvent;
use App\Models\PatientEnquiry;
use App\Models\Scopes\BusinessScope;
use App\Models\User;
use App\Outcomes\AttributionModel;
use App\Outcomes\OutcomeLedger;
use App\Outcomes\OutcomeStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * "Connect marketing activity to leads, revenue, CAC, ROAS, and confidence."
 *
 * The behaviour under test is as much about what the ledger REFUSES to claim as
 * what it reports.
 */
class OutcomeLedgerTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $user;
    private OutcomeLedger $ledger;
    private Carbon $from;
    private Carbon $to;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::factory()->create(['settings' => ['onboarding_completed' => true]]);
        $this->user     = User::factory()->create(['business_id' => $this->business->id]);
        $this->ledger   = app(OutcomeLedger::class);
        $this->from     = Carbon::now()->subDays(7)->startOfDay();
        $this->to       = Carbon::now()->endOfDay();
    }

    private function campaign(string $name = 'Autumn push'): Campaign
    {
        return Campaign::create([
            'business_id' => $this->business->id,
            'name'        => $name,
            'type'        => 'social',
            'status'      => 'active',
        ]);
    }

    // ── Recording ─────────────────────────────────────────────────

    public function test_records_an_event_with_attribution_and_confidence(): void
    {
        $campaign = $this->campaign();

        $event = $this->ledger->record(
            businessId:  $this->business->id,
            stage:       OutcomeStage::Conversion,
            occurredAt:  Carbon::now(),
            source:      'manual',
            dedupeKey:   'k1',
            attribution: AttributionModel::Declared,
            campaignId:  $campaign->id,
        );

        $this->assertNotNull($event);
        $this->assertSame(AttributionModel::Declared, $event->attribution());
        $this->assertSame(0.95, $event->confidence);
    }

    public function test_ingestion_is_idempotent(): void
    {
        $args = [
            'businessId' => $this->business->id,
            'stage'      => OutcomeStage::Lead,
            'occurredAt' => Carbon::now(),
            'source'     => 'manual',
            'dedupeKey'  => 'same-key',
        ];

        $this->assertNotNull($this->ledger->record(...$args));
        $this->assertNull($this->ledger->record(...$args), 'a repeat is a no-op, not an error');

        $this->assertSame(1, OutcomeEvent::withoutGlobalScope(BusinessScope::class)->count());
    }

    public function test_an_unattributed_event_can_never_carry_a_campaign_link(): void
    {
        $campaign = $this->campaign();

        // Caller passes a campaign but no attribution — the link must be dropped,
        // or "unattributed" leaks into campaign ROAS through the back door.
        $event = $this->ledger->record(
            businessId:  $this->business->id,
            stage:       OutcomeStage::Lead,
            occurredAt:  Carbon::now(),
            source:      'intake_form',
            dedupeKey:   'k2',
            attribution: AttributionModel::None,
            campaignId:  $campaign->id,
        );

        $this->assertNull($event->campaign_id);
    }

    // ── Ingestion from real sources ───────────────────────────────

    public function test_enquiries_become_lead_events(): void
    {
        PatientEnquiry::create([
            'business_id' => $this->business->id,
            'source'      => 'website',
            'name'        => 'A Patient',
            'phone'       => '0300',
            'status'      => 'new',
        ]);

        $written = $this->ledger->ingestEnquiries($this->business, $this->from, $this->to);

        $this->assertSame(1, $written);

        $event = OutcomeEvent::withoutGlobalScope(BusinessScope::class)->firstOrFail();
        $this->assertSame(OutcomeStage::Lead, $event->outcomeStage());
        // No campaign reference on the enquiry — must NOT be credited to one.
        $this->assertSame(AttributionModel::None, $event->attribution());
        $this->assertNull($event->campaign_id);
    }

    public function test_an_enquiry_naming_a_campaign_is_a_declared_attribution(): void
    {
        $campaign = $this->campaign();

        PatientEnquiry::create([
            'business_id' => $this->business->id,
            'source'      => 'campaign',
            'source_ref'  => $campaign->id,
            'name'        => 'B Patient',
            'phone'       => '0301',
            'status'      => 'new',
        ]);

        $this->ledger->ingestEnquiries($this->business, $this->from, $this->to);

        $event = OutcomeEvent::withoutGlobalScope(BusinessScope::class)->firstOrFail();
        $this->assertSame(AttributionModel::Declared, $event->attribution());
        $this->assertSame($campaign->id, $event->campaign_id);
    }

    public function test_another_clients_campaign_reference_is_not_honoured(): void
    {
        $other = Business::factory()->create();
        $foreignCampaign = Campaign::create([
            'business_id' => $other->id,
            'name'        => 'Theirs',
            'type'        => 'social',
            'status'      => 'active',
        ]);

        PatientEnquiry::create([
            'business_id' => $this->business->id,
            'source'      => 'campaign',
            'source_ref'  => $foreignCampaign->id,
            'name'        => 'C Patient',
            'phone'       => '0302',
            'status'      => 'new',
        ]);

        $this->ledger->ingestEnquiries($this->business, $this->from, $this->to);

        $event = OutcomeEvent::withoutGlobalScope(BusinessScope::class)->firstOrFail();
        $this->assertNull($event->campaign_id);
        $this->assertSame(AttributionModel::None, $event->attribution());
    }

    public function test_converted_enquiries_are_recorded_as_conversions(): void
    {
        PatientEnquiry::create([
            'business_id' => $this->business->id,
            'source'      => 'website',
            'name'        => 'D Patient',
            'phone'       => '0303',
            'status'      => 'converted',
        ]);

        $this->ledger->ingestEnquiries($this->business, $this->from, $this->to);

        $this->assertSame(
            OutcomeStage::Conversion,
            OutcomeEvent::withoutGlobalScope(BusinessScope::class)->firstOrFail()->outcomeStage(),
        );
    }

    public function test_ai_spend_is_ledgered_once_per_window(): void
    {
        // ai_usage has a bigint id and no updated_at — see the table definition.
        \Illuminate\Support\Facades\DB::table('ai_usage')->insert([
            'business_id'   => $this->business->id,
            'provider'      => 'anthropic',
            'input_tokens'  => 1000,
            'output_tokens' => 500,
            'image_count'   => 0,
            'cost_usd'      => 12.50,
            'created_at'    => Carbon::now()->subDay(),
        ]);

        $this->assertSame(1, $this->ledger->ingestAiSpend($this->business, $this->from, $this->to));
        $this->assertSame(0, $this->ledger->ingestAiSpend($this->business, $this->from, $this->to));

        $event = OutcomeEvent::withoutGlobalScope(BusinessScope::class)->firstOrFail();
        $this->assertSame(OutcomeStage::Spend, $event->outcomeStage());
        $this->assertEquals(12.50, (float) $event->value_usd);
    }

    // ── Rollups + honesty ─────────────────────────────────────────

    public function test_rollup_computes_cpl_cac_and_roas(): void
    {
        $campaign = $this->campaign();
        $now      = Carbon::now();

        $this->ledger->record($this->business->id, OutcomeStage::Spend, $now, 'manual', 's1', valueUsd: 100.0);
        $this->ledger->record($this->business->id, OutcomeStage::Lead, $now, 'manual', 'l1', quantity: 10, attribution: AttributionModel::Declared, campaignId: $campaign->id);
        $this->ledger->record($this->business->id, OutcomeStage::Conversion, $now, 'manual', 'c1', quantity: 4, attribution: AttributionModel::Declared, campaignId: $campaign->id);
        $this->ledger->record($this->business->id, OutcomeStage::Revenue, $now, 'manual', 'r1', valueUsd: 400.0, attribution: AttributionModel::Declared, campaignId: $campaign->id);

        $m = $this->ledger->rollup($this->business, $this->from, $this->to)['metrics'];

        $this->assertSame(10.0, $m['cpl_usd']);   // 100 / 10
        $this->assertSame(25.0, $m['cac_usd']);   // 100 / 4
        $this->assertSame(4.0,  $m['roas']);      // 400 / 100
        $this->assertSame(40.0, $m['conversion_rate']);
    }

    public function test_rollup_reports_attribution_coverage(): void
    {
        $campaign = $this->campaign();
        $now      = Carbon::now();

        $this->ledger->record($this->business->id, OutcomeStage::Lead, $now, 'manual', 'a1', quantity: 3, attribution: AttributionModel::Declared, campaignId: $campaign->id);
        $this->ledger->record($this->business->id, OutcomeStage::Lead, $now, 'intake_form', 'a2', quantity: 7, attribution: AttributionModel::None);

        $rollup = $this->ledger->rollup($this->business, $this->from, $this->to);

        $this->assertSame(10, $rollup['metrics']['leads']);
        $this->assertSame(3, $rollup['attribution']['attributed_events']);
        $this->assertSame(0.3, $rollup['attribution']['coverage']);
        $this->assertStringContainsString('30% of outcomes', implode(' ', $rollup['caveats']));
    }

    public function test_rollup_refuses_to_imply_impact_without_outcomes(): void
    {
        $this->ledger->record($this->business->id, OutcomeStage::Impression, Carbon::now(), 'platform_api', 'i1', quantity: 5000);
        $this->ledger->record($this->business->id, OutcomeStage::Click, Carbon::now(), 'platform_api', 'c9', quantity: 120);

        $rollup = $this->ledger->rollup($this->business, $this->from, $this->to);

        $this->assertNull($rollup['metrics']['roas']);
        $this->assertStringContainsString(
            'impressions and clicks alone cannot show business impact',
            implode(' ', $rollup['caveats']),
        );
    }

    public function test_simulated_metrics_are_flagged_as_not_evidence(): void
    {
        $this->ledger->record(
            businessId: $this->business->id,
            stage:      OutcomeStage::Click,
            occurredAt: Carbon::now(),
            source:     'inferred',
            dedupeKey:  'sim1',
            quantity:   40,
            confidence: 0.10,
            metadata:   ['simulated' => true],
        );

        $caveats = $this->ledger->rollup($this->business, $this->from, $this->to)['caveats'];

        $this->assertStringContainsString('simulated metrics', implode(' ', $caveats));
    }

    public function test_by_campaign_ranks_on_business_outcome(): void
    {
        $weak   = $this->campaign('Weak');
        $strong = $this->campaign('Strong');
        $now    = Carbon::now();

        $this->ledger->record($this->business->id, OutcomeStage::Click, $now, 'platform_api', 'w1', quantity: 900, attribution: AttributionModel::Declared, campaignId: $weak->id);
        $this->ledger->record($this->business->id, OutcomeStage::Conversion, $now, 'manual', 's2', quantity: 6, attribution: AttributionModel::Declared, campaignId: $strong->id);

        $ranked = $this->ledger->byCampaign($this->business, $this->from, $this->to);

        // The audit's point: "winner" must not mean "most clicks".
        $this->assertSame('Strong', $ranked[0]['name']);
    }

    // ── HTTP surface ──────────────────────────────────────────────

    public function test_summary_endpoint_returns_metrics_and_caveats(): void
    {
        $this->actingAs($this->user)
            ->getJson('/dashboard/api/outcomes')
            ->assertSuccessful()
            ->assertJsonStructure(['summary' => ['metrics', 'attribution', 'caveats'], 'campaigns']);
    }

    public function test_manual_revenue_entry_is_recorded(): void
    {
        $campaign = $this->campaign();

        $this->actingAs($this->user)
            ->postJson('/dashboard/api/outcomes', [
                'stage'       => 'revenue',
                'value_usd'   => 250,
                'campaign_id' => $campaign->id,
                'note'        => 'Two bookings from the autumn push',
            ])
            ->assertCreated();

        $event = OutcomeEvent::withoutGlobalScope(BusinessScope::class)->firstOrFail();
        $this->assertEquals(250.0, (float) $event->value_usd);
        $this->assertSame(AttributionModel::Declared, $event->attribution());
        $this->assertDatabaseHas('system_events', ['event_type' => 'outcomes.manual_entry']);
    }

    public function test_manual_entry_rejects_another_clients_campaign(): void
    {
        $other = Business::factory()->create();
        $foreign = Campaign::create([
            'business_id' => $other->id,
            'name'        => 'Theirs',
            'type'        => 'social',
            'status'      => 'active',
        ]);

        $this->actingAs($this->user)
            ->postJson('/dashboard/api/outcomes', ['stage' => 'revenue', 'value_usd' => 10, 'campaign_id' => $foreign->id])
            ->assertForbidden();
    }

    public function test_outcome_events_are_tenant_scoped(): void
    {
        $other = Business::factory()->create();
        $this->ledger->record($other->id, OutcomeStage::Lead, Carbon::now(), 'manual', 'other1');
        $this->ledger->record($this->business->id, OutcomeStage::Lead, Carbon::now(), 'manual', 'mine1');

        $this->actingAs($this->user);

        $this->assertSame(1, OutcomeEvent::count(), 'BusinessScope must hide the other client\'s events');
    }
}
