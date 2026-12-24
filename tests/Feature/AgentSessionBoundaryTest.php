<?php

namespace Tests\Feature;

use App\Models\AgentJob;
use App\Models\ApiCredential;
use App\Models\Business;
use App\Models\Campaign;
use App\Models\User;
use App\Models\Workflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AgentSessionBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private Business $clientA;
    private Business $clientB;
    private User $userA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clientA = Business::factory()->create();
        $this->clientB = Business::factory()->create();
        $this->userA = User::factory()->create(['business_id' => $this->clientA->id]);
    }

    private function agentJob(Business $business, string $label): AgentJob
    {
        return AgentJob::create([
            'business_id'       => $business->id,
            'agent_type'        => 'content',
            'agent_class'       => \App\Agents\ContentAgent::class,
            'instruction'       => "{$label} instruction",
            'short_description' => $label,
            'status'            => 'completed',
            'result'            => json_encode(['answer' => "{$label} result"]),
        ]);
    }

    /** @return array<string, array{string}> */
    public static function agentReadUrls(): array
    {
        return [
            'page'     => ['/agent'],
            'tasks'    => ['/agent/tasks'],
            'config'   => ['/agent/config'],
            'status'   => ['/agent/status/00000000-0000-0000-0000-000000000001'],
            'workflow' => ['/agent/workflows/00000000-0000-0000-0000-000000000001'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('agentReadUrls')]
    public function test_guests_cannot_read_agent_data_with_or_without_a_configured_token(string $url): void
    {
        $job = $this->agentJob($this->clientA, 'CLIENT-A-SECRET');

        foreach (['', 'configured-shared-token'] as $token) {
            config(['agent_system.access_token' => $token]);

            $response = $this->getJson($url)->assertUnauthorized();
            $this->assertStringNotContainsString('CLIENT-A-SECRET', $response->getContent());

            // A shared platform token is not tenant identity either.
            $this->withHeaders(['X-Agent-Token' => 'configured-shared-token'])->getJson($url)->assertUnauthorized();
        }

        $this->get("/agent/status/{$job->id}")->assertRedirect('/login');
        $this->getJson("/agent/status/{$job->id}")->assertUnauthorized();
    }

    public function test_tenant_cannot_list_or_fetch_another_tenants_agent_jobs(): void
    {
        // The HTML page sits behind EnsureOnboarded; set this before the user's
        // business relation is first loaded (and cached) by a request.
        $this->clientA->update(['settings' => ['onboarding_completed' => true]]);
        $mine    = $this->agentJob($this->clientA, 'CLIENT-A-JOB');
        $foreign = $this->agentJob($this->clientB, 'CLIENT-B-JOB');

        $list = $this->actingAs($this->userA)->getJson('/agent/tasks')->assertOk()->getContent();
        $this->assertStringContainsString('CLIENT-A-JOB', $list);
        $this->assertStringNotContainsString('CLIENT-B-JOB', $list);

        $this->actingAs($this->userA)->getJson("/agent/status/{$mine->id}")->assertOk();
        $this->actingAs($this->userA)->getJson("/agent/status/{$foreign->id}")->assertNotFound();

        $page = $this->actingAs($this->userA)->get('/agent')->assertOk()->getContent();
        $this->assertStringContainsString('CLIENT-A-JOB', $page);
        $this->assertStringNotContainsString('CLIENT-B-JOB', $page);
    }

    public function test_tenant_cannot_read_another_tenants_workflow_or_steps(): void
    {
        $foreign = Workflow::create([
            'business_id'   => $this->clientB->id,
            'name'          => 'CLIENT-B-WORKFLOW',
            'type'          => 'marketing',
            'status'        => Workflow::STATUS_INTAKE,
            'input_payload' => ['instruction' => 'secret'],
        ]);
        $own = Workflow::create([
            'business_id'   => $this->clientA->id,
            'name'          => 'CLIENT-A-WORKFLOW',
            'type'          => 'marketing',
            'status'        => Workflow::STATUS_INTAKE,
            'input_payload' => ['instruction' => 'mine'],
        ]);

        $this->actingAs($this->userA)->getJson("/agent/workflows/{$foreign->id}")->assertNotFound();
        $this->actingAs($this->userA)->getJson("/agent/workflows/{$own->id}")->assertOk()
            ->assertJsonPath('name', 'CLIENT-A-WORKFLOW');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('agentReadUrls')]
    public function test_a_login_with_no_tenant_fails_closed_on_the_agent_api(string $url): void
    {
        $this->agentJob($this->clientA, 'CLIENT-A-JOB');
        $this->agentJob($this->clientB, 'CLIENT-B-JOB');

        // role=admin but business_id=null: BusinessScope adds NO filter for this user.
        $tenantless = User::factory()->create(['business_id' => null, 'role' => 'admin']);

        $response = $this->actingAs($tenantless)->getJson($url)->assertForbidden();
        $this->assertStringNotContainsString('-JOB', $response->getContent());
    }

    public function test_operator_keeps_cross_tenant_support_access_to_the_agent_api(): void
    {
        $this->agentJob($this->clientA, 'CLIENT-A-JOB');
        $this->agentJob($this->clientB, 'CLIENT-B-JOB');

        $body = $this->actingAs(User::factory()->superadmin()->create())
            ->getJson('/agent/tasks')->assertOk()->getContent();

        $this->assertStringContainsString('CLIENT-A-JOB', $body);
        $this->assertStringContainsString('CLIENT-B-JOB', $body);
    }

    public function test_agent_idempotency_keys_are_not_shared_across_tenants(): void
    {
        Queue::fake();
        $userB = User::factory()->create(['business_id' => $this->clientB->id]);
        foreach ([$this->clientA, $this->clientB] as $business) {
            app(\App\Services\ApiCredentialService::class)->store('openai', 'OPENAI_API_KEY', 'sk-test-' . $business->id, $business->id);
        }

        $a = $this->actingAs($this->userA)
            ->postJson('/agent/run', ['prompt' => 'A task', 'idempotency_key' => 'same-key'])
            ->assertStatus(202)->json('task_id');
        $b = $this->actingAs($userB)
            ->postJson('/agent/run', ['prompt' => 'B task', 'idempotency_key' => 'same-key'])
            ->assertStatus(202)->json('task_id');

        $this->assertNotSame($a, $b, 'tenant B must not be handed tenant A\'s task id');
        $this->assertSame($this->clientB->id, AgentJob::withoutGlobalScopes()->find($b)->business_id);
    }

    /** @return array<string, array{string, string}> */
    public static function agentWrites(): array
    {
        $id = '00000000-0000-0000-0000-000000000001';

        return [
            'run'             => ['POST', '/agent/run'],
            'pause'           => ['POST', "/agent/pause/{$id}"],
            'resume'          => ['POST', "/agent/resume/{$id}"],
            'create workflow' => ['POST', '/agent/workflows'],
        ];
    }

    #[DataProvider('agentWrites')]
    public function test_guests_cannot_write_through_the_agent_api_whatever_the_token_config(string $method, string $uri): void
    {
        Queue::fake();

        foreach (['', 'configured-shared-token'] as $token) {
            config(['agent_system.access_token' => $token]);

            $this->json($method, $uri, ['prompt' => 'x', 'steps' => [['agent_type' => 'content', 'instruction' => 'x']]])
                ->assertUnauthorized();
            $this->withHeaders(['X-Agent-Token' => 'configured-shared-token'])
                ->json($method, $uri, ['prompt' => 'x'])
                ->assertUnauthorized();
        }

        Queue::assertNothingPushed();
        $this->assertSame(0, AgentJob::withoutGlobalScopes()->count());
    }

    public function test_anonymous_request_cannot_store_a_platform_credential(): void
    {
        foreach (['', 'configured-shared-token'] as $token) {
            config(['agent_system.access_token' => $token]);

            $response = $this->postJson('/agent/update-api', ['api_key' => 'sk-attacker-chosen-key', 'provider' => 'openai']);
            $this->assertFalse($response->isSuccessful(), 'anonymous credential write must never succeed');
        }

        $this->assertSame(0, ApiCredential::count());
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('agent.update-api'),
            'credential changes belong to the owner-only settings endpoint, not a second handler');
    }

    public function test_browser_guest_is_redirected_without_showing_private_tasks(): void
    {
        $this->agentJob($this->clientA, 'PRIVATE-BROWSER-JOB');
        foreach (['/agent', '/agent/tasks'] as $path) {
            $this->get($path)->assertRedirect('/login')->assertDontSee('PRIVATE-BROWSER-JOB');
        }
    }

    public function test_test_environment_overrides_inherited_provider_keys(): void
    {
        foreach (['OPENAI_API_KEY', 'ANTHROPIC_API_KEY', 'GEMINI_API_KEY', 'XAI_API_KEY'] as $name) {
            $this->assertSame('', getenv($name));
            $this->assertSame('', env($name));
        }
    }

    public function test_staff_cannot_change_provider_credentials_but_owner_can(): void
    {
        $staff = User::factory()->create(['business_id' => $this->clientA->id, 'role' => 'user']);
        $this->clientA->update(['settings' => ['onboarding_completed' => true]]);
        $this->actingAs($staff)->get('/agent')->assertOk()->assertDontSee('Save Key')->assertSee('Ask your account owner');
        $this->actingAs($staff)->postJson('/agent/update-api', ['api_key' => 'sk-test-staff-only', 'provider' => 'openai'])->assertNotFound();
        $this->actingAs($staff)->postJson('/dashboard/api/settings', ['OPENAI_API_KEY' => 'sk-test-staff-only'])->assertForbidden();
        $this->assertSame(0, ApiCredential::count());
        $this->actingAs($this->userA)->get('/agent')->assertOk()->assertSee('Save Key');
        $this->postJson('/dashboard/api/settings', ['OPENAI_API_KEY' => 'sk-test-owner-only'])->assertOk()->assertJson(['saved' => true, 'warnings' => []]);
        $this->assertDatabaseHas('api_credentials', ['business_id' => $this->clientA->id, 'env_key' => 'OPENAI_API_KEY']);
        $this->assertDatabaseMissing('api_credentials', ['business_id' => null, 'env_key' => 'OPENAI_API_KEY']);
    }

    public function test_authenticated_staff_can_run_agent_without_shared_token_but_cannot_mutate_foreign_jobs(): void
    {
        Queue::fake();
        config(['agent_system.access_token' => 'legacy-configured-token']);
        $staff = User::factory()->create(['business_id' => $this->clientA->id, 'role' => 'user']);
        app(\App\Services\ApiCredentialService::class)->store('openai', 'OPENAI_API_KEY', 'sk-test-owned-only', $this->clientA->id);
        $foreign = $this->agentJob($this->clientB, 'FOREIGN');
        $foreign->update(['status' => 'running']);
        $this->actingAs($staff)->postJson("/agent/pause/{$foreign->id}")->assertNotFound();
        $this->assertSame('running', $foreign->fresh()->status);
        $foreign->update(['status' => 'paused']);
        $this->postJson("/agent/resume/{$foreign->id}")->assertNotFound();
        $this->assertSame('paused', $foreign->fresh()->status);
        Queue::assertNothingPushed();
        $job = $this->postJson('/agent/run', ['prompt' => 'Own task'])->assertStatus(202)->json('task_id');
        $this->assertDatabaseHas('agent_jobs', ['id' => $job, 'business_id' => $this->clientA->id, 'actor_user_id' => $staff->id]);
    }

    public function test_agent_run_refuses_foreign_campaign(): void
    {
        Queue::fake();
        app(\App\Services\ApiCredentialService::class)->store('openai', 'OPENAI_API_KEY', 'sk-test-owned-only', $this->clientA->id);
        $foreign = Campaign::create(['business_id' => $this->clientB->id, 'name' => 'Foreign', 'type' => 'social', 'status' => 'active']);
        $own = Campaign::create(['business_id' => $this->clientA->id, 'name' => 'Own', 'type' => 'social', 'status' => 'active']);
        $this->actingAs($this->userA)->postJson('/agent/run', ['prompt' => 'Foreign task', 'campaign_id' => $foreign->id])->assertNotFound();
        Queue::assertNothingPushed();
        $job = $this->postJson('/agent/run', ['prompt' => 'Own task', 'campaign_id' => $own->id])->assertStatus(202)->json('task_id');
        $this->assertDatabaseHas('agent_jobs', ['id' => $job, 'business_id' => $this->clientA->id, 'campaign_id' => $own->id]);
    }
}
