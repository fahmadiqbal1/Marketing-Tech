<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Services\AI\AIRouter;
use App\Services\AI\AnthropicService;
use App\Services\AI\OpenAIService;
use App\Services\AiCostTrackerService;
use App\Services\ApiCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Gate 4 (AI economics & token control), ADR-0003: AnthropicService and
 * OpenAIService are container singletons. Before this, neither threaded
 * businessId into their own cost-recording call — AnthropicService::chat()
 * called recordChat() with no businessId at all (defaulting to an
 * Auth-based fallback that's null outside an authenticated HTTP request,
 * i.e. every real queue-job agent run), and OpenAIService recorded no cost
 * at all. A tenant's own saved API key was similarly at risk of being
 * silently ignored in favor of the platform default, since forBusiness()
 * was never called on the hot agent-loop path (AIRouter -> BaseAgent).
 */
class AiCostAttributionTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = Business::factory()->create();
    }

    public function test_anthropic_service_records_cost_against_the_bound_business_not_null(): void
    {
        app(ApiCredentialService::class)->store('anthropic', 'ANTHROPIC_API_KEY', 'sk-ant-test', $this->business->id);

        Http::fake(['api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => 'hi']],
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 500],
        ], 200)]);

        app(AnthropicService::class)
            ->forBusiness($this->business->id)
            ->chat(messages: [['role' => 'user', 'content' => 'hello']], model: 'claude-sonnet-4-6');

        $this->assertDatabaseHas('ai_requests', [
            'business_id' => $this->business->id,
            'provider' => 'anthropic',
        ]);
        $this->assertDatabaseMissing('ai_requests', ['business_id' => null]);
    }

    public function test_openai_service_now_records_cost_at_all(): void
    {
        app(ApiCredentialService::class)->store('openai', 'OPENAI_API_KEY', 'sk-test', $this->business->id);

        Http::fake(['api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => 'hi']]],
            'usage' => ['prompt_tokens' => 800, 'completion_tokens' => 200],
        ], 200)]);

        app(OpenAIService::class)
            ->forBusiness($this->business->id)
            ->chat(messages: [['role' => 'user', 'content' => 'hello']]);

        $this->assertDatabaseHas('ai_requests', [
            'business_id' => $this->business->id,
            'provider' => 'openai',
        ]);
    }

    public function test_ai_router_stamps_business_id_onto_ai_requests(): void
    {
        app(ApiCredentialService::class)->store('anthropic', 'ANTHROPIC_API_KEY', 'sk-ant-test', $this->business->id);

        Http::fake(['api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => 'hi']],
            'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
        ], 200)]);

        app(AIRouter::class)->chat(
            messages: [['role' => 'user', 'content' => 'hello']],
            model: 'claude-sonnet-4-6',
            provider: 'anthropic',
            businessId: $this->business->id,
        );

        $this->assertDatabaseHas('ai_requests', ['business_id' => $this->business->id]);
    }

    // ── Atomic budget reservation (race-condition guard) ─────────────

    public function test_reserve_succeeds_when_well_under_cap(): void
    {
        $this->business->update(['settings' => ['ai_monthly_cap_usd' => 50]]);

        $this->assertTrue(app(AiCostTrackerService::class)->reserve($this->business, 5.00));
    }

    public function test_reserve_refuses_when_it_would_exceed_the_cap(): void
    {
        $this->business->update(['settings' => ['ai_monthly_cap_usd' => 10]]);

        $this->assertFalse(app(AiCostTrackerService::class)->reserve($this->business, 15.00));
    }

    public function test_a_refused_reservation_does_not_leak_and_block_a_later_valid_one(): void
    {
        $this->business->update(['settings' => ['ai_monthly_cap_usd' => 10]]);
        $tracker = app(AiCostTrackerService::class);

        $this->assertFalse($tracker->reserve($this->business, 15.00), 'over cap — refused');
        // The refused reservation must have rolled back its own increment —
        // a small, well-under-cap request right after must still succeed.
        $this->assertTrue($tracker->reserve($this->business, 1.00));
    }

    public function test_concurrent_style_reservations_that_would_jointly_exceed_cap_are_caught(): void
    {
        $this->business->update(['settings' => ['ai_monthly_cap_usd' => 10]]);
        $tracker = app(AiCostTrackerService::class);

        // Neither call alone exceeds the $10 cap, but together they do —
        // this is exactly the check-then-act race canSpend() alone can't
        // catch (both would read $0 spent and both pass).
        $this->assertTrue($tracker->reserve($this->business, 6.00));
        $this->assertFalse($tracker->reserve($this->business, 6.00), 'joint reservations exceed cap');
    }

    public function test_reserve_with_no_business_never_blocks(): void
    {
        $this->assertTrue(app(AiCostTrackerService::class)->reserve(null, 999.00));
    }
}
