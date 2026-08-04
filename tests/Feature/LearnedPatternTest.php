<?php

namespace Tests\Feature;

use App\Jobs\DistilLearnedPatterns;
use App\Models\AgentJob;
use App\Models\Business;
use App\Models\LearnedPattern;
use App\Models\User;
use App\Services\Intelligence\PatternDistiller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * "Convert learned patterns into evidence-linked recommendations with expiry,
 * not timeless prompt text."
 */
class LearnedPatternTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private PatternDistiller $distiller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business  = Business::factory()->create();
        User::factory()->create(['business_id' => $this->business->id]);
        $this->distiller = app(PatternDistiller::class);
    }

    /**
     * Seed measured performance: $count variations carrying $meta, each scoring
     * $score, attributed to $business.
     */
    private function seedPerformance(Business $business, array $meta, float $score, int $count, string $source = 'real'): void
    {
        $job = AgentJob::create([
            'business_id' => $business->id,
            'agent_type'  => 'content',
            'agent_class' => \App\Agents\ContentAgent::class,
            'instruction' => 'Write posts',
            'status'      => 'completed',
        ]);

        for ($i = 0; $i < $count; $i++) {
            $variationId = (string) Str::uuid();

            DB::table('content_variations')->insert([
                'id'              => $variationId,
                'agent_job_id'    => $job->id,
                'variation_label' => 'A',
                'content'         => 'Body copy.',
                'metadata'        => json_encode($meta),
                'created_at'      => now()->subDays(3),
            ]);

            DB::table('content_performance')->insert([
                'content_variation_id' => $variationId,
                'impressions'          => 1000,
                'clicks'               => 50,
                'conversions'          => 5,
                'ctr'                  => 5.0,
                'score'                => $score,
                'source'               => $source,
                'recorded_at'          => now()->subDays(2),
            ]);
        }
    }

    // ── Distillation ──────────────────────────────────────────────

    public function test_a_clearly_better_trait_becomes_an_evidence_linked_pattern(): void
    {
        $this->seedPerformance($this->business, ['hook_type' => 'question'], 90.0, 8);
        $this->seedPerformance($this->business, ['hook_type' => 'statement'], 30.0, 8);

        $written = $this->distiller->distil($this->business->id, 'content');

        $this->assertGreaterThan(0, $written);

        $pattern = LearnedPattern::where('business_id', $this->business->id)->firstOrFail();

        $this->assertStringContainsString('question', $pattern->claim);
        $this->assertSame(8, $pattern->evidence['sample_size']);
        $this->assertArrayHasKey('uplift', $pattern->evidence);
        $this->assertNotEmpty($pattern->evidence['variation_ids']);
        $this->assertTrue($pattern->isActive());
    }

    public function test_a_marginal_difference_is_not_claimed(): void
    {
        // 5% apart — inside the noise floor.
        $this->seedPerformance($this->business, ['hook_type' => 'question'], 52.0, 8);
        $this->seedPerformance($this->business, ['hook_type' => 'statement'], 50.0, 8);

        $this->assertSame(0, $this->distiller->distil($this->business->id, 'content'));
        $this->assertSame(0, LearnedPattern::count());
    }

    public function test_too_few_observations_produce_no_pattern(): void
    {
        $this->seedPerformance($this->business, ['hook_type' => 'question'], 95.0, 3);

        $this->assertSame(0, $this->distiller->distil($this->business->id, 'content'));
    }

    public function test_simulated_metrics_are_not_treated_as_evidence(): void
    {
        $this->seedPerformance($this->business, ['hook_type' => 'question'], 95.0, 10, source: 'simulated');
        $this->seedPerformance($this->business, ['hook_type' => 'statement'], 20.0, 10, source: 'simulated');

        $this->assertSame(0, $this->distiller->distil($this->business->id, 'content'));
    }

    // ── Tenant isolation ──────────────────────────────────────────

    public function test_one_clients_patterns_are_never_taught_to_another(): void
    {
        $other = Business::factory()->create();
        User::factory()->create(['business_id' => $other->id]);

        $this->seedPerformance($this->business, ['hook_type' => 'question'], 90.0, 8);
        $this->seedPerformance($this->business, ['hook_type' => 'statement'], 30.0, 8);
        $this->distiller->distil($this->business->id, 'content');

        // This was the leak: patterns were derived by agent_type with no tenant
        // filter, so client A's winning hooks landed in client B's prompts.
        $mine   = $this->distiller->activeFor('content', $this->business->id);
        $theirs = $this->distiller->activeFor('content', $other->id);

        $this->assertStringContainsString('question', $mine);
        $this->assertSame('', $theirs);
    }

    public function test_distillation_is_scoped_to_the_requested_tenant(): void
    {
        $other = Business::factory()->create();
        $this->seedPerformance($other, ['hook_type' => 'question'], 90.0, 8);
        $this->seedPerformance($other, ['hook_type' => 'statement'], 30.0, 8);

        $this->assertSame(0, $this->distiller->distil($this->business->id, 'content'));
    }

    // ── Expiry + renewal ──────────────────────────────────────────

    public function test_an_expired_pattern_is_not_asserted(): void
    {
        $this->seedPerformance($this->business, ['hook_type' => 'question'], 90.0, 8);
        $this->seedPerformance($this->business, ['hook_type' => 'statement'], 30.0, 8);
        $this->distiller->distil($this->business->id, 'content');

        $this->assertNotSame('', $this->distiller->activeFor('content', $this->business->id));

        LearnedPattern::query()->update(['expires_at' => now()->subDay()]);

        $this->assertSame('', $this->distiller->activeFor('content', $this->business->id));
    }

    public function test_expire_stale_supersedes_aged_patterns(): void
    {
        $this->seedPerformance($this->business, ['hook_type' => 'question'], 90.0, 8);
        $this->seedPerformance($this->business, ['hook_type' => 'statement'], 30.0, 8);
        $this->distiller->distil($this->business->id, 'content');

        LearnedPattern::query()->update(['expires_at' => now()->subDay()]);

        $this->assertSame(1, $this->distiller->expireStale());
        $this->assertNotNull(LearnedPattern::first()->superseded_at);
    }

    public function test_fresh_evidence_renews_rather_than_duplicates(): void
    {
        $this->seedPerformance($this->business, ['hook_type' => 'question'], 90.0, 8);
        $this->seedPerformance($this->business, ['hook_type' => 'statement'], 30.0, 8);

        $this->distiller->distil($this->business->id, 'content');
        LearnedPattern::query()->update(['expires_at' => now()->addDay()]);

        $this->distiller->distil($this->business->id, 'content');

        $this->assertSame(1, LearnedPattern::count());
        $this->assertTrue(LearnedPattern::first()->expires_at->gt(now()->addDays(20)));
    }

    // ── Prompt rendering ──────────────────────────────────────────

    public function test_prompt_lines_carry_their_evidence(): void
    {
        $this->seedPerformance($this->business, ['hook_type' => 'question'], 90.0, 8);
        $this->seedPerformance($this->business, ['hook_type' => 'statement'], 30.0, 8);
        $this->distiller->distil($this->business->id, 'content');

        $block = $this->distiller->activeFor('content', $this->business->id);

        // A claim a model cannot weigh is a rule, not evidence.
        $this->assertStringContainsString('n=8', $block);
        $this->assertStringContainsString('confidence', $block);
        $this->assertStringContainsString('vs baseline', $block);
        $this->assertStringContainsString('Treat these as evidence, not rules', $block);
    }

    public function test_no_patterns_yields_an_empty_block_not_a_stale_one(): void
    {
        $this->assertSame('', $this->distiller->activeFor('content', $this->business->id));
    }

    // ── Job ───────────────────────────────────────────────────────

    public function test_job_distils_and_expires(): void
    {
        $this->seedPerformance($this->business, ['hook_type' => 'question'], 90.0, 8);
        $this->seedPerformance($this->business, ['hook_type' => 'statement'], 30.0, 8);

        (new DistilLearnedPatterns)->handle($this->distiller);

        $this->assertGreaterThan(0, LearnedPattern::count());
        $this->assertDatabaseHas('system_events', ['event_type' => 'intelligence.patterns_distilled']);
    }
}
