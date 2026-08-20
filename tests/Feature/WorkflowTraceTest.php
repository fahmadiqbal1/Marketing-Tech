<?php

namespace Tests\Feature;

use App\Models\AgentJob;
use App\Models\AiRequest;
use App\Models\Business;
use App\Models\User;
use App\Models\Workflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Gate 7, G7-2: "distributed tracing connecting operator action → workflow →
 * agent run → provider call" turned out to already exist as real, populated
 * foreign keys — agent_jobs.workflow_id, and ai_requests.workflow_id /
 * agent_run_id threaded through AIRouter::chat() from BaseAgent::callAI().
 * Nothing had ever queried that chain and presented it as one trace.
 * GET /dashboard/api/workflows/{id} now includes it.
 */
class WorkflowTraceTest extends TestCase
{
    use RefreshDatabase;

    private function makeWorkflow(Business $business): Workflow
    {
        return Workflow::create([
            'business_id'   => $business->id,
            'name'          => 'Test workflow',
            'type'          => 'agent_dag',
            'status'        => Workflow::STATUS_TASK_EXECUTION,
            'user_id'       => 0,
            'chat_id'       => 0,
            'input_payload' => ['instruction' => 'do the thing'],
        ]);
    }

    public function test_workflow_detail_includes_its_agent_runs_and_provider_calls(): void
    {
        $business = Business::factory()->create();
        $user     = User::factory()->create(['business_id' => $business->id]);
        $workflow = $this->makeWorkflow($business);

        $job = AgentJob::create([
            'business_id' => $business->id,
            'workflow_id' => $workflow->id,
            'agent_type'  => 'content',
            'agent_class' => \App\Agents\ContentAgent::class,
            'instruction' => 'Write a post',
            'status'      => 'completed',
        ]);

        AiRequest::create([
            'business_id'  => $business->id,
            'workflow_id'  => $workflow->id,
            'agent_run_id' => $job->id,
            'provider'     => 'anthropic',
            'model'        => 'claude-sonnet-4-6',
            'request_type' => 'chat',
            'cost_usd'     => 0.0123,
            'requested_at' => now(),
        ]);

        $response = $this->actingAs($user)->getJson("/dashboard/api/workflows/{$workflow->id}");

        $response->assertSuccessful();
        $response->assertJsonCount(1, 'agent_jobs');
        $response->assertJsonCount(1, 'ai_requests');
        $this->assertSame('content', $response->json('agent_jobs.0.agent_type'));
        $this->assertSame('anthropic', $response->json('ai_requests.0.provider'));
    }

    public function test_a_business_cannot_fetch_another_businesss_workflow_trace_by_id(): void
    {
        // The trace's real tenant boundary is Workflow::findOrFail() itself
        // (Workflow carries BusinessScope) — a cross-tenant id request never
        // reaches the agent_jobs/ai_requests query at all. Confirms that,
        // rather than re-testing that a plain where('workflow_id', $id)
        // scopes correctly (trivially true by construction).
        $businessA = Business::factory()->create();
        $userA     = User::factory()->create(['business_id' => $businessA->id]);

        $businessB = Business::factory()->create();
        $workflowB = $this->makeWorkflow($businessB);

        $response = $this->actingAs($userA)->getJson("/dashboard/api/workflows/{$workflowB->id}");

        // rescueArray() catches the ModelNotFoundException findOrFail()
        // throws and degrades to the empty fallback rather than a 404/500 —
        // either way, business B's workflow/trace must never come back.
        $response->assertSuccessful();
        $this->assertNull($response->json('workflow'));
    }
}
