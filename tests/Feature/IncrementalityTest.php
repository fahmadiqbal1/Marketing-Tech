<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use App\Outcomes\AttributionModel;
use App\Outcomes\IncrementalityAssessor;
use App\Outcomes\OutcomeLedger;
use App\Outcomes\OutcomeStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * "Separates correlation from incremental lift where data permits."
 *
 * Most of these tests are about the REFUSAL path, because for an agency of this
 * size the data usually does not permit a causal claim — and saying so is the
 * feature.
 */
class IncrementalityTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private OutcomeLedger $ledger;
    private IncrementalityAssessor $assessor;
    private Carbon $from;
    private Carbon $to;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::factory()->create();
        User::factory()->create(['business_id' => $this->business->id]);
        $this->ledger   = app(OutcomeLedger::class);
        $this->assessor = app(IncrementalityAssessor::class);

        $this->to   = Carbon::now();
        $this->from = Carbon::now()->subDays(14);
    }

    private function arm(Carbon $at, int $clicks, int $conversions, string $key, ?string $armLabel = null): void
    {
        $this->ledger->record(
            businessId:  $this->business->id,
            stage:       OutcomeStage::Click,
            occurredAt:  $at,
            source:      'platform_api',
            dedupeKey:   "clk-{$key}",
            quantity:    $clicks,
            attribution: AttributionModel::Declared,
            metadata:    $armLabel ? ['arm' => $armLabel] : [],
        );

        if ($conversions > 0) {
            $this->ledger->record(
                businessId:  $this->business->id,
                stage:       OutcomeStage::Conversion,
                occurredAt:  $at,
                source:      'manual',
                dedupeKey:   "conv-{$key}",
                quantity:    $conversions,
                attribution: AttributionModel::Declared,
                metadata:    $armLabel ? ['arm' => $armLabel] : [],
            );
        }
    }

    // ── Refusals ──────────────────────────────────────────────────

    public function test_no_data_yields_insufficient_evidence(): void
    {
        $result = $this->assessor->beforeAfter($this->business, $this->from, $this->to);

        $this->assertSame(IncrementalityAssessor::VERDICT_INSUFFICIENT, $result['verdict']);
        $this->assertNull($result['lift']);
        $this->assertStringContainsString('correlation, not measured lift', $result['statement']);
    }

    public function test_small_samples_are_refused_however_dramatic_the_difference(): void
    {
        // 8/10 vs 1/10 looks overwhelming and means nothing.
        $this->arm($this->to->copy()->subDays(3), 10, 8, 'treat');
        $this->arm($this->from->copy()->subDays(3), 10, 1, 'ctrl');

        $result = $this->assessor->beforeAfter($this->business, $this->from, $this->to);

        $this->assertSame(IncrementalityAssessor::VERDICT_INSUFFICIENT, $result['verdict']);
        $this->assertStringContainsString('at least 100 clicks', implode(' ', $result['caveats']));
    }

    public function test_enough_traffic_but_too_few_conversions_is_refused(): void
    {
        $this->arm($this->to->copy()->subDays(3), 500, 3, 'treat');
        $this->arm($this->from->copy()->subDays(3), 500, 1, 'ctrl');

        $result = $this->assessor->beforeAfter($this->business, $this->from, $this->to);

        $this->assertSame(IncrementalityAssessor::VERDICT_INSUFFICIENT, $result['verdict']);
        $this->assertStringContainsString('conversion(s) across both arms', implode(' ', $result['caveats']));
    }

    // ── Measurement ───────────────────────────────────────────────

    public function test_a_real_difference_at_volume_is_reported_as_lift(): void
    {
        // 12% vs 4% over 500 clicks per arm — comfortably significant.
        $this->arm($this->to->copy()->subDays(3), 500, 60, 'treat');
        $this->arm($this->from->copy()->subDays(3), 500, 20, 'ctrl');

        $result = $this->assessor->beforeAfter($this->business, $this->from, $this->to);

        $this->assertSame(IncrementalityAssessor::VERDICT_LIFT, $result['verdict']);
        $this->assertSame(0.95, $result['confidence']);
        $this->assertEqualsWithDelta(2.0, $result['lift'], 0.05); // 12% vs 4% == +200%
        $this->assertStringContainsString('beyond what chance explains', $result['statement']);
    }

    public function test_a_marginal_difference_at_volume_is_not_lift(): void
    {
        // 10.0% vs 9.6% — a difference, but not a distinguishable one.
        $this->arm($this->to->copy()->subDays(3), 500, 50, 'treat');
        $this->arm($this->from->copy()->subDays(3), 500, 48, 'ctrl');

        $result = $this->assessor->beforeAfter($this->business, $this->from, $this->to);

        $this->assertSame(IncrementalityAssessor::VERDICT_NO_LIFT, $result['verdict']);
        $this->assertNull($result['confidence']);
        $this->assertStringContainsString('within what chance alone would produce', implode(' ', $result['caveats']));
    }

    public function test_before_after_always_carries_its_design_caveat(): void
    {
        $this->arm($this->to->copy()->subDays(3), 500, 60, 'treat');
        $this->arm($this->from->copy()->subDays(3), 500, 20, 'ctrl');

        $result = $this->assessor->beforeAfter($this->business, $this->from, $this->to);

        // Even a significant result must not be sold as clean causality.
        $this->assertStringContainsString('cannot rule out seasonality', implode(' ', $result['caveats']));
    }

    public function test_a_declared_holdout_is_a_stronger_design(): void
    {
        $at = $this->to->copy()->subDays(3);
        $this->arm($at, 500, 60, 'h-treat', armLabel: 'treatment');
        $this->arm($at, 500, 20, 'h-ctrl',  armLabel: 'control');

        $result = $this->assessor->holdout($this->business, $this->from, $this->to);

        $this->assertSame(IncrementalityAssessor::VERDICT_LIFT, $result['verdict']);
        $this->assertSame('declared holdout', $result['design']);
        // No seasonality caveat: both arms ran at the same time.
        $this->assertStringNotContainsString('seasonality', implode(' ', $result['caveats']));
    }

    public function test_identical_arms_are_refused_rather_than_divided_by_zero(): void
    {
        $this->arm($this->to->copy()->subDays(3), 500, 0, 'treat');
        $this->arm($this->from->copy()->subDays(3), 500, 0, 'ctrl');

        $result = $this->assessor->beforeAfter($this->business, $this->from, $this->to);

        $this->assertSame(IncrementalityAssessor::VERDICT_INSUFFICIENT, $result['verdict']);
    }

    public function test_arm_counts_are_reported_so_the_reader_can_check(): void
    {
        $this->arm($this->to->copy()->subDays(3), 500, 60, 'treat');
        $this->arm($this->from->copy()->subDays(3), 500, 20, 'ctrl');

        $result = $this->assessor->beforeAfter($this->business, $this->from, $this->to);

        $this->assertSame(500, $result['arms']['treatment']['exposures']);
        $this->assertSame(60, $result['arms']['treatment']['conversions']);
        $this->assertSame(20, $result['arms']['control']['conversions']);
    }
}
