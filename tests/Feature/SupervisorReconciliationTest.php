<?php

namespace Tests\Feature;

use App\Models\AgentJob;
use App\Models\Business;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Services\Supervisor\SupervisorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Gate 3, G3-6: SupervisorService::detectStuckAgentJobs() force-fails an
 * AgentJob that's been 'running' too long, but never told the WorkflowTask
 * waiting on it — the state machine only advances on
 * recordAsyncCompletion()/recordAsyncFailure(), so a reaped job's task sat
 * ghosted at 'running' forever and the whole workflow silently stalled.
 */
class SupervisorReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = Business::factory()->create();

        // tick() now dispatches ProcessWorkflowJob for every in-flight
        // workflow (nudgeInFlightWorkflows(), G3-2) and recordAsyncFailure()
        // dispatches it again on retry — with the sync queue driver (see
        // phpunit.xml) either would run for real, cascading into
        // WorkflowTaskRunner re-claiming the task and dispatching a REAL
        // RunAgentJob/ContentAgent run. Faked so this test only exercises
        // the reconciliation guard it's actually about.
        Queue::fake();
    }

    private function makeWorkflow(string $status = Workflow::STATUS_TASK_EXECUTION): Workflow
    {
        return Workflow::create([
            'business_id'   => $this->business->id,
            'name'          => 'Test workflow',
            'type'          => 'agent_dag',
            'status'        => $status,
            'user_id'       => 0,
            'chat_id'       => 0,
            'input_payload' => ['instruction' => 'do the thing'],
        ]);
    }

    public function test_reaping_a_stuck_agent_job_reconciles_its_workflow_task(): void
    {
        $workflow = $this->makeWorkflow();
        // started_at recent — UNDER the task's own 300s timeout, so
        // WorkflowStateMachine::reapTimedOutTasks() (fired by tick()'s
        // nudgeInFlightWorkflows() first) does NOT independently reap this
        // task. Isolates what's actually under test: detectStuckAgentJobs()
        // reconciling the WorkflowTask on its own, for the case where the
        // AgentJob itself went stale (e.g. a crashed worker stopped updating
        // it) well before the task's own timeout would have caught it.
        $task = WorkflowTask::create([
            'business_id' => $this->business->id,
            'workflow_id' => $workflow->id,
            'name'        => 'Step',
            'type'        => 'agent_run',
            'status'      => 'running',
            'sequence'    => 0,
            'agent_type'  => 'content',
            'input'       => ['instruction' => 'write'],
            'started_at'  => now()->subMinutes(2),
        ]);

        $job = AgentJob::create([
            'business_id' => $this->business->id,
            'workflow_id' => $workflow->id,
            'agent_type'  => 'content',
            'agent_class' => \App\Agents\ContentAgent::class,
            'instruction' => 'write',
            'status'      => 'running',
            'metadata'    => ['workflow_task_id' => $task->id],
        ]);
        // Stuck-agent-job detection keys off the AgentJob's own updated_at
        // (15-minute threshold), independent of the task's started_at.
        $job->forceFill(['updated_at' => now()->subMinutes(20)])->saveQuietly();

        app(SupervisorService::class)->tick();

        $this->assertSame('failed', $job->fresh()->status);

        // The task must have moved OFF 'running' — ghosted forever was the
        // bug. max_retries defaults to 3, so the first failure retries
        // in-place (status -> pending, retry_count incremented) rather than
        // failing outright; either way it's no longer stuck.
        $freshTask = $task->fresh();
        $this->assertNotSame('running', $freshTask->status);
        $this->assertSame('pending', $freshTask->status);
        $this->assertSame(1, $freshTask->retry_count);
    }

    public function test_reaping_does_not_touch_a_task_that_already_completed(): void
    {
        // A workflow whose only task already completed would normally be
        // picked up by nudgeInFlightWorkflows() and advanced past
        // task_execution — an unrelated side effect this test isn't about.
        // Created past that status entirely so only the reconciliation guard
        // under test runs.
        $workflow = $this->makeWorkflow(Workflow::STATUS_REVIEW);
        $task = WorkflowTask::create([
            'business_id'  => $this->business->id,
            'workflow_id'  => $workflow->id,
            'name'         => 'Step',
            'type'         => 'agent_run',
            'status'       => 'completed',
            'sequence'     => 0,
            'agent_type'   => 'content',
            'input'        => ['instruction' => 'write'],
            'completed_at' => now(),
        ]);

        $job = AgentJob::create([
            'business_id' => $this->business->id,
            'workflow_id' => $workflow->id,
            'agent_type'  => 'content',
            'agent_class' => \App\Agents\ContentAgent::class,
            'instruction' => 'write',
            'status'      => 'running', // stale status update lagging the real outcome
            'metadata'    => ['workflow_task_id' => $task->id],
        ]);
        $job->forceFill(['updated_at' => now()->subMinutes(20)])->saveQuietly();

        app(SupervisorService::class)->tick();

        $this->assertSame('completed', $task->fresh()->status, 'an already-terminal task must never be reopened');
    }
}
