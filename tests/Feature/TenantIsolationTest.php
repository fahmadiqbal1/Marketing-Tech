<?php

namespace Tests\Feature;

use App\Agents\AgentOrchestrator;
use App\Models\AgentJob;
use App\Models\Business;
use App\Models\Campaign;
use App\Models\ContentCalendar;
use App\Models\KnowledgeBase;
use App\Models\McpServer;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Services\AI\OpenAIService;
use App\Services\Knowledge\VectorStoreService;
use App\Services\McpToolService;
use App\Services\Memory\ContextAssembler;
use App\Services\Social\SocialPublisher;
use App\Workflows\ExecutionEnvelope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The launch-readiness criterion: "tenant-isolation tests prove no cross-client
 * retrieval, tool use, output, or API leakage".
 *
 * Every assertion here corresponds to a way client A's work could previously
 * touch client B.
 */
class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Business $clientA;
    private Business $clientB;
    private User $userA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clientA = Business::factory()->create(['name' => 'Client A']);
        $this->clientB = Business::factory()->create(['name' => 'Client B']);
        $this->userA   = User::factory()->create(['business_id' => $this->clientA->id]);
    }

    // ── Workflows carry tenant identity ───────────────────────────

    public function test_dag_workflow_stamps_tenant_on_workflow_and_tasks(): void
    {
        Queue::fake();

        $workflow = app(AgentOrchestrator::class)->dispatchWorkflow(
            steps:      [['agent_type' => 'content', 'instruction' => 'Write a post']],
            userId:     0,
            chatId:     0,
            name:       'Tenant test',
            businessId: $this->clientA->id,
        );

        $this->assertSame($this->clientA->id, $workflow->business_id);

        $task = WorkflowTask::where('workflow_id', $workflow->id)->firstOrFail();
        $this->assertSame($this->clientA->id, $task->business_id);
    }

    public function test_agent_job_created_from_a_workflow_step_inherits_the_tenant(): void
    {
        Queue::fake();

        $workflow = Workflow::create([
            'business_id'   => $this->clientA->id,
            'name'          => 'Tenant propagation',
            'type'          => 'agent_dag',
            'status'        => Workflow::STATUS_TASK_EXECUTION,
            // user_id is the Telegram id (bigint); the app user goes in actor_user_id.
            'user_id'       => 0,
            'actor_user_id' => $this->userA->id,
            'chat_id'       => 0,
            'input_payload' => ['instruction' => 'x'],
        ]);

        $task = WorkflowTask::create([
            'business_id' => $workflow->business_id,
            'workflow_id' => $workflow->id,
            'name'        => 'Step 0',
            'type'        => 'agent_run',
            'status'      => 'pending',
            'sequence'    => 0,
            'agent_type'  => 'content',
            'input'       => ['instruction' => 'Write a post'],
        ]);

        $job = app(AgentOrchestrator::class)->dispatchWorkflowStep(
            workflow: $workflow,
            taskId:   $task->id,
            step:     ['agent_type' => 'content', 'instruction' => 'Write a post'],
        );

        // This is the regression the audit flagged: the DAG used to create
        // AgentJobs with no business_id, stripping tenant context from every
        // downstream memory query, tool call and artifact.
        $this->assertSame($this->clientA->id, $job->business_id);
        $this->assertSame($this->clientA->id, $job->metadata['envelope']['business_id']);
    }

    // ── HTTP surface ──────────────────────────────────────────────

    public function test_workflow_api_does_not_leak_another_clients_workflow(): void
    {
        $foreign = Workflow::create([
            'business_id'   => $this->clientB->id,
            'name'          => 'Client B private workflow',
            'type'          => 'marketing',
            'status'        => Workflow::STATUS_INTAKE,
            'input_payload' => ['instruction' => 'secret'],
        ]);

        $this->actingAs($this->userA)
            ->getJson("/api/workflows/{$foreign->id}")
            ->assertNotFound();
    }

    public function test_campaign_endpoints_do_not_leak_across_clients(): void
    {
        $foreign = Campaign::create([
            'business_id' => $this->clientB->id,
            'name'        => 'Client B campaign',
            'type'        => 'social',
            'status'      => 'active',
        ]);

        $this->actingAs($this->userA)
            ->postJson("/dashboard/api/campaigns/{$foreign->id}/pause")
            ->assertNotFound();

        $this->assertDatabaseHas('campaigns', ['id' => $foreign->id, 'status' => 'active']);
    }

    public function test_agent_job_listing_only_returns_own_tenant_rows(): void
    {
        AgentJob::create([
            'business_id'       => $this->clientA->id,
            'agent_type'        => 'content',
            'agent_class'       => \App\Agents\ContentAgent::class,
            'instruction'       => 'Mine',
            'short_description' => 'CLIENT-A-JOB',
            'status'            => 'completed',
        ]);

        AgentJob::create([
            'business_id'       => $this->clientB->id,
            'agent_type'        => 'content',
            'agent_class'       => \App\Agents\ContentAgent::class,
            'instruction'       => 'Not mine',
            'short_description' => 'CLIENT-B-JOB',
            'status'            => 'completed',
        ]);

        $body = $this->actingAs($this->userA)
            ->getJson('/dashboard/api/jobs')
            ->assertSuccessful()
            ->getContent();

        $this->assertStringContainsString('CLIENT-A-JOB', $body);
        $this->assertStringNotContainsString('CLIENT-B-JOB', $body);
    }

    // ── Publishing ────────────────────────────────────────────────

    public function test_publisher_never_uses_another_clients_social_account(): void
    {
        config(['services.social.auto_post_enabled' => true, 'services.social.dry_run' => true]);

        // Client A must be allowed to publish, so that reaching OUTCOME_NO_ACCOUNT
        // proves the account lookup is tenant-scoped rather than the policy gate
        // having stopped us earlier for an unrelated reason.
        $this->makePublishReady($this->clientA);

        // Only client B has a connected Instagram account.
        \App\Models\SocialAccount::create([
            'business_id'  => $this->clientB->id,
            'platform'     => 'instagram',
            'handle'       => 'client_b',
            'access_token' => 'token-b',
            'is_connected' => true,
        ]);

        $entry = ContentCalendar::create([
            'business_id'   => $this->clientA->id,
            'title'         => 'Client A post',
            'platform'      => 'instagram',
            'content_type'  => 'post',
            'draft_content' => 'Hello from client A',
            'status'        => 'scheduled',
            'moderation_status' => 'approved',
            'scheduled_at'  => now()->subMinute(),
        ]);

        $outcome = app(SocialPublisher::class)->publishEntry($entry);

        // Before the fix this published client A's content to client B's account.
        $this->assertSame(SocialPublisher::OUTCOME_NO_ACCOUNT, $outcome['outcome']);
        $this->assertDatabaseMissing('execution_receipts', ['subject_id' => $entry->id]);
        $this->assertNotSame('published', $entry->fresh()->status);
    }

    public function test_publisher_refuses_an_entry_with_no_tenant(): void
    {
        config(['services.social.auto_post_enabled' => true, 'services.social.dry_run' => true]);

        // content_calendar.business_id is NOT NULL at the DB level now (Gate 1,
        // G1-5) — a real "legacy orphan" row can no longer be persisted, so this
        // mutates an in-memory instance instead of writing/re-fetching one.
        // publishEntry()'s null check reads $entry->business_id directly and
        // never re-queries, so this still exercises the same defense-in-depth
        // guard (kept deliberately, in case a pre-migration production row or a
        // future raw-SQL bypass ever produces one).
        $entry = ContentCalendar::create([
            'business_id'   => $this->clientA->id,
            'title'         => 'Legacy orphan',
            'platform'      => 'instagram',
            'content_type'  => 'post',
            'draft_content' => 'orphan',
            'status'        => 'scheduled',
            'moderation_status' => 'approved',
            'scheduled_at'  => now()->subMinute(),
        ]);
        $entry->business_id = null;

        $outcome = app(SocialPublisher::class)->publishEntry($entry);

        $this->assertSame(SocialPublisher::OUTCOME_NO_TENANT, $outcome['outcome']);
    }

    // ── Envelope ──────────────────────────────────────────────────

    public function test_envelope_requires_a_tenant_for_client_visible_operations(): void
    {
        $this->expectException(\DomainException::class);

        (new ExecutionEnvelope())->requireTenant('publish');
    }

    public function test_envelope_idempotency_keys_differ_between_tenants(): void
    {
        $a = new ExecutionEnvelope(businessId: $this->clientA->id);
        $b = new ExecutionEnvelope(businessId: $this->clientB->id);

        $this->assertNotSame(
            $a->idempotencyKey('social.publish', ['entry-1']),
            $b->idempotencyKey('social.publish', ['entry-1']),
        );
    }

    public function test_envelope_idempotency_key_is_stable_for_the_same_inputs(): void
    {
        $a = new ExecutionEnvelope(businessId: $this->clientA->id);

        $this->assertSame(
            $a->idempotencyKey('social.publish', ['entry-1']),
            $a->idempotencyKey('social.publish', ['entry-1']),
        );
    }

    // ── MCP servers ──────────────────────────────────────────────

    public function test_mcp_tool_execution_never_resolves_another_tenants_server(): void
    {
        // Before the fix, resolveServer() matched on `name` alone with no
        // tenant filter — any agent job could execute against any other
        // tenant's registered MCP server (stdio command + env_vars, or an
        // HTTP endpoint + arbitrary params).
        McpServer::create([
            'business_id' => $this->clientB->id,
            'name'        => 'shared-name',
            'transport'   => 'http',
            'url'         => 'https://client-b.example.com/mcp',
            'is_active'   => true,
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("MCP server 'shared-name' not found or inactive.");

        app(McpToolService::class)->execute('shared-name', 'some_tool', [], $this->clientA->id);
    }

    public function test_mcp_tool_execution_prefers_own_server_over_a_platform_wide_one_of_the_same_name(): void
    {
        Http::fake([
            'client-a.example.com/*' => Http::response(['result' => ['from' => 'client-a']]),
            'platform.example.com/*' => Http::response(['result' => ['from' => 'platform']]),
        ]);

        McpServer::create([
            'business_id' => null,
            'name'        => 'shared-name',
            'transport'   => 'http',
            'url'         => 'https://platform.example.com/mcp',
            'is_active'   => true,
        ]);
        McpServer::create([
            'business_id' => $this->clientA->id,
            'name'        => 'shared-name',
            'transport'   => 'http',
            'url'         => 'https://client-a.example.com/mcp',
            'is_active'   => true,
        ]);

        $result = app(McpToolService::class)->execute('shared-name', 'some_tool', [], $this->clientA->id);

        $this->assertSame(['from' => 'client-a'], $result);
    }

    public function test_mcp_tool_execution_falls_back_to_a_platform_wide_server(): void
    {
        Http::fake(['platform.example.com/*' => Http::response(['result' => ['from' => 'platform']])]);

        McpServer::create([
            'business_id' => null,
            'name'        => 'omnivoice',
            'transport'   => 'http',
            'url'         => 'https://platform.example.com/mcp',
            'is_active'   => true,
        ]);

        $result = app(McpToolService::class)->execute('omnivoice', 'generate_speech', [], $this->clientA->id);

        $this->assertSame(['from' => 'platform'], $result);
    }

    public function test_dashboard_mcp_server_list_excludes_another_tenants_servers(): void
    {
        $userA = User::factory()->create(['business_id' => $this->clientA->id]);

        McpServer::create([
            'business_id' => $this->clientA->id, 'name' => 'client-a-server',
            'transport' => 'http', 'url' => 'https://a.example.com', 'is_active' => true,
        ]);
        McpServer::create([
            'business_id' => $this->clientB->id, 'name' => 'client-b-server',
            'transport' => 'http', 'url' => 'https://b.example.com', 'is_active' => true,
        ]);
        McpServer::create([
            'business_id' => null, 'name' => 'platform-server',
            'transport' => 'http', 'url' => 'https://platform.example.com', 'is_active' => true,
        ]);

        $body = $this->actingAs($userA)
            ->getJson('/dashboard/api/mcp-servers')
            ->assertSuccessful()
            ->getContent();

        $this->assertStringContainsString('client-a-server', $body);
        $this->assertStringContainsString('platform-server', $body);
        $this->assertStringNotContainsString('client-b-server', $body);
    }

    public function test_dashboard_cannot_delete_another_tenants_mcp_server(): void
    {
        $userA = User::factory()->create(['business_id' => $this->clientA->id]);

        $server = McpServer::create([
            'business_id' => $this->clientB->id, 'name' => 'client-b-server',
            'transport' => 'http', 'url' => 'https://b.example.com', 'is_active' => true,
        ]);

        $this->actingAs($userA)
            ->deleteJson("/dashboard/api/mcp-servers/{$server->id}")
            ->assertNotFound();

        $this->assertDatabaseHas('mcp_servers', ['id' => $server->id]);
    }

    // ── Knowledge base fallback retrieval ───────────────────────────

    /**
     * Rows with no index_tree (inserted directly, bypassing VectorStoreService's
     * PageIndex build — same shape as "legacy" data the class already handles)
     * skip pageIndexSearch()'s catalog entirely and fall straight through to
     * textFallbackSearch()'s plain ILIKE query, with no AI call involved. That
     * keeps this test deterministic while still exercising the exact query
     * this fix changed.
     */
    public function test_vector_store_search_excludes_another_tenants_knowledge(): void
    {
        KnowledgeBase::create([
            'business_id' => $this->clientA->id,
            'title'       => 'Client A pricing strategy',
            'content'     => 'Our unique-marker-alpha pricing strategy is confidential.',
            'category'    => 'general',
        ]);
        KnowledgeBase::create([
            'business_id' => $this->clientB->id,
            'title'       => 'Client B pricing strategy',
            'content'     => 'Our unique-marker-alpha pricing strategy is also confidential.',
            'category'    => 'general',
        ]);

        $results = app(VectorStoreService::class)->search(
            query: 'unique-marker-alpha',
            topK: 10,
            businessId: $this->clientA->id,
        );

        $titles = array_column($results, 'title');
        $this->assertContains('Client A pricing strategy', $titles);
        $this->assertNotContains('Client B pricing strategy', $titles);
    }

    public function test_vector_store_search_still_returns_platform_wide_shared_knowledge(): void
    {
        KnowledgeBase::create([
            'business_id' => null,
            'title'       => 'Shared playbook',
            'content'     => 'Platform-wide unique-marker-beta best practice.',
            'category'    => 'general',
        ]);

        $results = app(VectorStoreService::class)->search(
            query: 'unique-marker-beta',
            topK: 10,
            businessId: $this->clientA->id,
        );

        $this->assertContains('Shared playbook', array_column($results, 'title'));
    }

    public function test_context_assembler_fallback_never_leaks_another_tenants_knowledge(): void
    {
        KnowledgeBase::create([
            'business_id' => $this->clientB->id,
            'title'       => 'Client B confidential notes',
            'content'     => 'unique-marker-gamma internal notes.',
            'category'    => 'general',
        ]);

        $results = app(ContextAssembler::class)->retrieve($this->clientA->id, 'unique-marker-gamma');

        $this->assertNotContains('Client B confidential notes', array_column($results, 'title'));
    }
}
