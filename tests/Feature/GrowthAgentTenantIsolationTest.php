<?php

namespace Tests\Feature;

use App\Agents\GrowthAgent;
use App\Models\AiRequest;
use App\Models\Business;
use App\Models\Campaign;
use App\Models\ContentItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Found while building the Gate 6 audit timeline: GrowthAgent's own
 * toolGetMetrics()/toolGenerateReport() ran with zero business_id filter on
 * every query (Campaign, ContentItem, AiRequest, Candidate, Experiment) —
 * inside a queue-worker agent run, where Eloquent's BusinessScope always
 * no-ops (no authenticated session to key off). At n=1 tenant "platform
 * total" and "this client's total" are numerically identical, which is
 * exactly what let this hide — see MEMORY.md lesson 73/81. A Growth agent
 * report for one client would have silently included every other client's
 * numbers the moment a second tenant existed.
 */
class GrowthAgentTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function callPrivate(object $obj, string $method, array $args = []): mixed
    {
        $ref = new \ReflectionMethod($obj, $method);
        $ref->setAccessible(true);
        return $ref->invokeArgs($obj, $args);
    }

    private function agentFor(Business $business): GrowthAgent
    {
        $agent = app(GrowthAgent::class);
        $prop  = new \ReflectionProperty($agent, 'currentBusinessId');
        $prop->setAccessible(true);
        $prop->setValue($agent, $business->id);

        return $agent;
    }

    public function test_get_metrics_counts_only_the_current_tenants_content(): void
    {
        $businessA = Business::factory()->create();
        $businessB = Business::factory()->create();

        ContentItem::create(['business_id' => $businessA->id, 'title' => 'A1', 'body' => 'x', 'type' => 'blog_post']);
        ContentItem::create(['business_id' => $businessA->id, 'title' => 'A2', 'body' => 'x', 'type' => 'blog_post']);
        ContentItem::create(['business_id' => $businessB->id, 'title' => 'B1', 'body' => 'x', 'type' => 'blog_post']);

        $agent  = $this->agentFor($businessA);
        $result = json_decode($this->callPrivate($agent, 'toolGetMetrics', [[
            'metric'    => 'content_created',
            'date_from' => now()->subDay()->toDateString(),
            'date_to'   => now()->addDay()->toDateString(),
        ]]), true);

        $this->assertSame(2, $result['data']['value'], 'Must count only business A\'s content, not business B\'s too.');
    }

    public function test_get_metrics_sums_only_the_current_tenants_ai_spend(): void
    {
        $businessA = Business::factory()->create();
        $businessB = Business::factory()->create();

        AiRequest::create(['business_id' => $businessA->id, 'provider' => 'anthropic', 'model' => 'x', 'request_type' => 'chat', 'cost_usd' => 5.0, 'requested_at' => now()]);
        AiRequest::create(['business_id' => $businessB->id, 'provider' => 'anthropic', 'model' => 'x', 'request_type' => 'chat', 'cost_usd' => 100.0, 'requested_at' => now()]);

        $agent  = $this->agentFor($businessA);
        $result = json_decode($this->callPrivate($agent, 'toolGetMetrics', [[
            'metric'    => 'ai_cost_usd',
            'date_from' => now()->subDay()->toDateString(),
            'date_to'   => now()->addDay()->toDateString(),
        ]]), true);

        $this->assertEquals(5.0, $result['data']['value'], 'Must not include business B\'s $100 spend in business A\'s report.');
    }

    public function test_get_metrics_counts_only_the_current_tenants_campaign_opens(): void
    {
        // toolGenerateReport() applies the identical where('business_id', $bid)
        // fix but also calls the live Anthropic API for a narrative — not
        // something to exercise in a unit-style test. campaigns_opens is the
        // same query shape without that side effect.
        $businessA = Business::factory()->create();
        $businessB = Business::factory()->create();

        Campaign::create(['business_id' => $businessA->id, 'name' => 'A', 'type' => 'email', 'status' => 'active', 'sent_at' => now(), 'open_count' => 3]);
        Campaign::create(['business_id' => $businessB->id, 'name' => 'B', 'type' => 'email', 'status' => 'active', 'sent_at' => now(), 'open_count' => 50]);

        $agent  = $this->agentFor($businessA);
        $result = json_decode($this->callPrivate($agent, 'toolGetMetrics', [[
            'metric'    => 'campaigns_opens',
            'date_from' => now()->subDay()->toDateString(),
            'date_to'   => now()->addDay()->toDateString(),
        ]]), true);

        $this->assertSame(3, $result['data']['value'], 'Must not include business B\'s 50 opens in business A\'s metric.');
    }
}
