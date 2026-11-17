<?php

namespace Tests\Feature;

use App\Agents\ContentAgent;
use App\Jobs\RunAgentJob;
use App\Models\AgentJob;
use App\Models\Business;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Workflows\WorkflowDispatcher;
use App\Workflows\WorkflowTaskRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Orchestrator concurrency correctness (adversarial audit, 2026-08-20 — the
 * audit's lowest-scored area, and it explicitly called out that no
 * concurrency tests existed at all).
 *
 * These exercise the races directly against a real database rather than
 * asserting on happy-path sequencing: duplicate queue delivery of the same
 * agent job, and two callbacks settling the same task.
 */
class OrchestratorConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->business = Business::factory()->create();
    }

    private function makeWorkflow(): Workflow
    {
        return Workflow::create([
            'business_id' => $this->business->id,
            'name' => 'Concurrency workflow',
            'type' => 'agent_dag',
            'status' => Workflow::STATUS_TASK_EXECUTION,
            'user_id' => 0,
            'chat_id' => 0,
            'input_payload' => ['instruction' => 'do the thing'],
        ]);
    }

    private function makeTask(Workflow $workflow, array $overrides = []): WorkflowTask
    {
        return WorkflowTask::create(array_merge([
            'business_id' => $this->business->id,
            'workflow_id' => $workflow->id,
            'name' => 'Task A',
            'type' => 'agent_run',
            'status' => 'running',
            'sequence' => 0,
            'agent_type' => 'content',
            'attempt_number' => 1,
            'max_retries' => 2,
            'started_at' => now(),
        ], $overrides));
    }

    // ── Duplicate agent-job delivery ─────────────────────────────────

    public function test_only_one_of_two_duplicate_deliveries_can_claim_an_agent_job(): void
    {
        $job = AgentJob::create([
            'business_id' => $this->business->id,
            'agent_type' => 'content',
            'agent_class' => ContentAgent::class,
            'instruction' => 'Write a post',
            'status' => 'pending',
        ]);

        // The claim is a conditional UPDATE — simulate the race by running it
        // twice, exactly as two workers each holding a copy of the payload
        // would.
        $first = AgentJob::withoutGlobalScopes()
            ->where('id', $job->id)->where('status', 'pending')
            ->update(['status' => 'running', 'started_at' => now()]);

        $second = AgentJob::withoutGlobalScopes()
            ->where('id', $job->id)->where('status', 'pending')
            ->update(['status' => 'running', 'started_at' => now()]);

        $this->assertSame(1, $first, 'first delivery must win the claim');
        $this->assertSame(0, $second, 'second delivery must find nothing to claim');
    }

    public function test_a_running_agent_job_is_not_re_executed_by_a_duplicate_delivery(): void
    {
        // A job already 'running' (a concurrent worker owns it, or a previous
        // worker died mid-run) must never be picked up again — re-running
        // repeats token spend and any non-idempotent tool side effects.
        $job = AgentJob::create([
            'business_id' => $this->business->id,
            'agent_type' => 'content',
            'agent_class' => ContentAgent::class,
            'instruction' => 'Write a post',
            'status' => 'running',
            'started_at' => now(),
        ]);

        // handle() must return without invoking the agent. If it did invoke
        // it, ContentAgent would attempt real AI calls and this would blow up
        // rather than returning quietly.
        (new RunAgentJob($job->id))->handle();

        $this->assertSame('running', $job->fresh()->status);
        $this->assertSame(0, $job->fresh()->steps_taken, 'agent must not have run');
    }

    // ── Racing task callbacks ────────────────────────────────────────

    public function test_success_and_failure_callbacks_cannot_both_settle_the_same_task(): void
    {
        $workflow = $this->makeWorkflow();
        $task = $this->makeTask($workflow);
        $runner = app(WorkflowTaskRunner::class);

        // Both callbacks believe they are reporting for attempt 1.
        $runner->recordAsyncCompletion($task, ['ok' => true], false, 1);
        $runner->recordAsyncFailure($task, 'late failure callback', false, 1);

        // First writer wins; the second finds status != 'running' and no-ops.
        // Without the CAS the failure would have overwritten the completion.
        $this->assertSame('completed', $task->fresh()->status);
        $this->assertNull($task->fresh()->error_message);
    }

    public function test_a_callback_from_a_superseded_attempt_is_ignored(): void
    {
        $workflow = $this->makeWorkflow();
        $task = $this->makeTask($workflow, ['attempt_number' => 2]);
        $runner = app(WorkflowTaskRunner::class);

        // A late callback from attempt 1 — the task was reaped and retried
        // while that run was still in flight.
        $runner->recordAsyncCompletion($task, ['stale' => true], false, 1);

        $this->assertSame('running', $task->fresh()->status, 'superseded attempt must not settle the current one');

        // The current attempt still settles normally.
        $runner->recordAsyncCompletion($task, ['fresh' => true], false, 2);
        $this->assertSame('completed', $task->fresh()->status);
    }

    public function test_a_lost_failure_race_does_not_inflate_retry_count(): void
    {
        $workflow = $this->makeWorkflow();
        $task = $this->makeTask($workflow, ['retry_count' => 0]);
        $runner = app(WorkflowTaskRunner::class);

        // Two failure callbacks race. retry_count is incremented inside the
        // same atomic UPDATE, so the loser cannot bump the counter for a
        // transition it never performed.
        $runner->recordAsyncFailure($task, 'first', false, 1);
        $runner->recordAsyncFailure($task, 'second', false, 1);

        $this->assertSame(1, $task->fresh()->retry_count);
    }

    public function test_an_already_settled_task_is_never_reopened(): void
    {
        $workflow = $this->makeWorkflow();
        $task = $this->makeTask($workflow, ['status' => 'failed', 'completed_at' => now()]);

        app(WorkflowTaskRunner::class)->recordAsyncCompletion($task, ['ok' => true], false, 1);

        $this->assertSame('failed', $task->fresh()->status);
    }

    // ── Timeout alignment ────────────────────────────────────────────

    public function test_an_agent_task_is_not_reapable_while_its_agent_could_still_be_running(): void
    {
        $workflow = $this->makeWorkflow();
        // The planner's default — smaller than RunAgentJob's own 600s budget.
        $task = $this->makeTask($workflow, ['timeout_seconds' => 300]);

        $this->assertGreaterThan(
            RunAgentJob::MAX_RUNTIME_SECONDS,
            $task->effectiveTimeoutSeconds(),
            'an agent_run task must outlive the agent job it dispatched'
        );
    }

    public function test_a_non_agent_task_keeps_its_configured_timeout(): void
    {
        $workflow = $this->makeWorkflow();
        $task = $this->makeTask($workflow, ['type' => 'skill_exec', 'timeout_seconds' => 120]);

        $this->assertSame(120, $task->effectiveTimeoutSeconds());
    }

    public function test_workflow_transition_is_version_fenced(): void
    {
        $workflow = $this->makeWorkflow();
        $stale = Workflow::withoutGlobalScopes()->findOrFail($workflow->id);

        $this->assertTrue($workflow->transitionTo(Workflow::STATUS_REVIEW));
        $this->assertFalse(
            $stale->transitionTo(Workflow::STATUS_REVIEW),
            'a stale in-memory workflow must lose the version CAS'
        );
        $this->assertSame(1, $workflow->fresh()->version);
    }

    public function test_retry_archives_old_tasks_and_starts_a_new_workflow_attempt(): void
    {
        $workflow = $this->makeWorkflow();
        $workflow->forceFill(['status' => Workflow::STATUS_FAILED])->save();
        $oldTask = $this->makeTask($workflow, ['workflow_attempt' => 1]);

        $this->assertTrue(app(WorkflowDispatcher::class)->retry($workflow->id));

        $workflow->refresh();
        $this->assertSame(2, $workflow->current_attempt);
        $this->assertSame('cancelled', $oldTask->fresh()->status);
        $this->assertSame(0, $workflow->currentTasks()->count());
    }
}
