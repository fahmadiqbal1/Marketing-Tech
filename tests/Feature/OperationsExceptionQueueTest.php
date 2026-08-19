<?php

namespace Tests\Feature;

use App\Jobs\ReconcileSocialPublishes;
use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\ExecutionReceipt;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Services\Reliability\BreakerScope;
use App\Services\Reliability\CircuitBreaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * "Dead letters and partial failures are recoverable from one operator screen."
 */
class OperationsExceptionQueueTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::factory()->create();
        $this->user     = User::factory()->create(['business_id' => $this->business->id]);
    }

    public function test_page_renders(): void
    {
        // EnsureOnboarded redirects page views until the wizard is done.
        $this->business->update(['settings' => ['onboarding_completed' => true]]);

        $this->actingAs($this->user)
            ->get('/dashboard/operations')
            ->assertSuccessful()
            ->assertSee('Exceptions');
    }

    public function test_exceptions_endpoint_returns_every_section(): void
    {
        $this->actingAs($this->user)
            ->getJson('/dashboard/api/exceptions')
            ->assertSuccessful()
            ->assertJsonStructure([
                'breakers', 'unverified_posts', 'stuck_tasks',
                'failed_workflows', 'dead_letters', 'failed_queue_jobs', 'generated_at',
            ]);
    }

    public function test_open_breaker_is_visible_to_its_tenant(): void
    {
        $breaker = app(CircuitBreaker::class);
        $scope   = new BreakerScope('publish_content', $this->business->id, 'instagram');

        for ($i = 0; $i < 5; $i++) {
            $breaker->recordFailure($scope, 'provider down');
        }

        $this->actingAs($this->user)
            ->getJson('/dashboard/api/exceptions')
            ->assertSuccessful()
            ->assertJsonPath('breakers.0.tool', 'publish_content')
            ->assertJsonPath('breakers.0.state', CircuitBreaker::OPEN);
    }

    public function test_another_tenants_breaker_is_not_visible(): void
    {
        $other   = Business::factory()->create();
        $breaker = app(CircuitBreaker::class);
        $scope   = new BreakerScope('publish_content', $other->id, 'instagram');

        for ($i = 0; $i < 5; $i++) {
            $breaker->recordFailure($scope, 'provider down');
        }

        $body = $this->actingAs($this->user)
            ->getJson('/dashboard/api/exceptions')
            ->assertSuccessful()
            ->json('breakers');

        $this->assertSame([], array_values(array_filter($body, fn ($b) => $b['tenant'] === $other->id)));
    }

    public function test_operator_can_reset_own_breaker(): void
    {
        $breaker = app(CircuitBreaker::class);
        $scope   = new BreakerScope('publish_content', $this->business->id, 'instagram');

        for ($i = 0; $i < 5; $i++) {
            $breaker->recordFailure($scope, 'provider down');
        }
        $this->assertTrue($breaker->isOpen($scope));

        $this->actingAs($this->user)
            ->postJson('/dashboard/api/exceptions/breakers/reset', ['scope' => $scope->key()])
            ->assertSuccessful();

        $this->assertFalse($breaker->isOpen($scope));
    }

    public function test_operator_cannot_reset_another_tenants_breaker(): void
    {
        $other = Business::factory()->create();
        $scope = new BreakerScope('publish_content', $other->id, 'instagram');

        $this->actingAs($this->user)
            ->postJson('/dashboard/api/exceptions/breakers/reset', ['scope' => $scope->key()])
            ->assertForbidden();
    }

    public function test_unverified_publish_is_listed_and_releasable(): void
    {
        $entry = ContentCalendar::create([
            'business_id'       => $this->business->id,
            'title'             => 'Held post',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => 'content',
            'status'            => 'scheduled',
            'moderation_status' => 'approved',
            'scheduled_at'      => now()->subMinute(),
        ]);

        $receipt = ExecutionReceipt::claim(
            'held-key',
            ExecutionReceipt::KIND_SOCIAL_PUBLISH,
            $this->business->id,
            ContentCalendar::class,
            $entry->id,
            ['platform' => 'instagram'],
        );

        $this->actingAs($this->user)
            ->getJson('/dashboard/api/exceptions')
            ->assertSuccessful()
            ->assertJsonPath('unverified_posts.0.title', 'Held post');

        $this->actingAs($this->user)
            ->postJson("/dashboard/api/exceptions/receipts/{$receipt->id}/release")
            ->assertSuccessful();

        $this->assertDatabaseMissing('execution_receipts', ['idempotency_key' => 'held-key']);
    }

    public function test_a_settled_receipt_cannot_be_released(): void
    {
        $receipt = ExecutionReceipt::claim('done-key', ExecutionReceipt::KIND_SOCIAL_PUBLISH, $this->business->id);
        $receipt->succeed('post-1', 'https://example.test/p/1');

        $this->actingAs($this->user)
            ->postJson("/dashboard/api/exceptions/receipts/{$receipt->id}/release")
            ->assertStatus(422);
    }

    public function test_stuck_task_past_its_timeout_is_listed(): void
    {
        $workflow = Workflow::create([
            'business_id'   => $this->business->id,
            'name'          => 'Slow flow',
            'type'          => 'agent_dag',
            'status'        => Workflow::STATUS_TASK_EXECUTION,
            'input_payload' => ['instruction' => 'x'],
        ]);

        WorkflowTask::create([
            'business_id'     => $this->business->id,
            'workflow_id'     => $workflow->id,
            'name'            => 'Hung step',
            'type'            => 'agent_run',
            'status'          => 'running',
            'sequence'        => 0,
            'started_at'      => now()->subHour(),
            'timeout_seconds' => 60,
        ]);

        $this->actingAs($this->user)
            ->getJson('/dashboard/api/exceptions')
            ->assertSuccessful()
            ->assertJsonPath('stuck_tasks.0.name', 'Hung step');
    }

    public function test_reconcile_now_queues_the_job(): void
    {
        Queue::fake();

        $this->actingAs($this->user)
            ->postJson('/dashboard/api/exceptions/reconcile')
            ->assertSuccessful();

        Queue::assertPushed(ReconcileSocialPublishes::class);
    }

    // ── Dead-letter inbox (Gate 3, G3-3) ────────────────────────────

    private function insertDeadLetter(array $overrides = []): int
    {
        return \Illuminate\Support\Facades\DB::table('agent_dead_letters')->insertGetId(array_merge([
            'business_id' => $this->business->id,
            'agent_type'  => 'content',
            'reason'      => 'max_steps_exhausted',
            'last_step'   => 10,
            'context'     => json_encode(['instruction' => 'Write a post', 'chat_id' => 1, 'user_id' => 1]),
            'status'      => 'open',
            'created_at'  => now(),
        ], $overrides));
    }

    public function test_dead_letter_is_visible_to_its_tenant(): void
    {
        $this->insertDeadLetter();

        $this->actingAs($this->user)
            ->getJson('/dashboard/api/exceptions')
            ->assertSuccessful()
            ->assertJsonPath('dead_letters.0.instruction', 'Write a post');
    }

    public function test_another_tenants_dead_letter_is_not_visible(): void
    {
        $other = Business::factory()->create();
        $this->insertDeadLetter(['business_id' => $other->id]);

        $this->actingAs($this->user)
            ->getJson('/dashboard/api/exceptions')
            ->assertSuccessful()
            ->assertJsonPath('dead_letters', []);
    }

    public function test_operator_can_retry_a_dead_letter(): void
    {
        Queue::fake();
        $id = $this->insertDeadLetter();

        $this->actingAs($this->user)
            ->postJson("/dashboard/api/exceptions/dead-letters/{$id}/retry")
            ->assertSuccessful()
            ->assertJson(['retried' => true]);

        $this->assertSame('retried', \Illuminate\Support\Facades\DB::table('agent_dead_letters')->find($id)->status);
        $this->assertDatabaseHas('agent_jobs', [
            'business_id' => $this->business->id,
            'agent_type'  => 'content',
            'instruction' => 'Write a post',
        ]);
    }

    public function test_operator_can_resolve_a_dead_letter_with_a_note(): void
    {
        $id = $this->insertDeadLetter();

        $this->actingAs($this->user)
            ->postJson("/dashboard/api/exceptions/dead-letters/{$id}/resolve", ['note' => 'fixed manually'])
            ->assertSuccessful()
            ->assertJson(['resolved' => true]);

        $row = \Illuminate\Support\Facades\DB::table('agent_dead_letters')->find($id);
        $this->assertSame('resolved', $row->status);
        $this->assertSame('fixed manually', $row->resolution_note);
    }

    public function test_operator_can_abandon_a_dead_letter(): void
    {
        $id = $this->insertDeadLetter();

        $this->actingAs($this->user)
            ->postJson("/dashboard/api/exceptions/dead-letters/{$id}/abandon")
            ->assertSuccessful()
            ->assertJson(['abandoned' => true]);

        $this->assertSame('abandoned', \Illuminate\Support\Facades\DB::table('agent_dead_letters')->find($id)->status);
    }

    public function test_already_settled_dead_letter_cannot_be_actioned_again(): void
    {
        $id = $this->insertDeadLetter(['status' => 'resolved']);

        $this->actingAs($this->user)
            ->postJson("/dashboard/api/exceptions/dead-letters/{$id}/retry")
            ->assertStatus(409);
    }

    public function test_operator_cannot_act_on_another_tenants_dead_letter(): void
    {
        $other = Business::factory()->create();
        $id    = $this->insertDeadLetter(['business_id' => $other->id]);

        $this->actingAs($this->user)
            ->postJson("/dashboard/api/exceptions/dead-letters/{$id}/resolve")
            ->assertStatus(404);
    }
}
