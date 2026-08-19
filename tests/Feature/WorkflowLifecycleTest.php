<?php

namespace Tests\Feature;

use App\Agents\AgentOrchestrator;
use App\Jobs\ProcessWorkflowJob;
use App\Jobs\RunAgentJob;
use App\Models\Business;
use App\Models\ExecutionReceipt;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Workflows\Executors\NoExternalActionExecutor;
use App\Workflows\Executors\WorkflowExecutor;
use App\Workflows\Executors\WorkflowExecutorRegistry;
use App\Workflows\ExecutionEnvelope;
use App\Workflows\WorkflowStateMachine;
use App\Workflows\WorkflowTaskRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * One workflow engine owns every lifecycle transition and completion rule, and
 * a workflow cannot claim completion without a settled execution receipt.
 */
class WorkflowLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = Business::factory()->create();
        User::factory()->create(['business_id' => $this->business->id]);
    }

    private function makeWorkflow(string $status = Workflow::STATUS_TASK_EXECUTION, string $type = 'agent_dag'): Workflow
    {
        return Workflow::create([
            'business_id'   => $this->business->id,
            'name'          => 'Test workflow',
            'type'          => $type,
            'status'        => $status,
            'user_id'       => 0,
            'chat_id'       => 0,
            'input_payload' => ['instruction' => 'do the thing'],
        ]);
    }

    private function makeTask(Workflow $w, array $attrs = []): WorkflowTask
    {
        return WorkflowTask::create(array_merge([
            'business_id' => $w->business_id,
            'workflow_id' => $w->id,
            'name'        => 'Step',
            'type'        => 'agent_run',
            'status'      => 'pending',
            'sequence'    => 0,
            'agent_type'  => 'content',
            'input'       => ['instruction' => 'write'],
        ], $attrs));
    }

    // ── Workflow creation actually works ──────────────────────────

    public function test_workflow_creation_succeeds(): void
    {
        // Regression: workflows.instruction was NOT NULL and unset by every
        // caller, so this threw SQLSTATE[23502] and the engine never ran.
        $workflow = $this->makeWorkflow();

        $this->assertDatabaseHas('workflows', ['id' => $workflow->id]);
        $this->assertSame('do the thing', $workflow->fresh()->instruction);
    }

    public function test_create_workflow_endpoint_returns_201(): void
    {
        Queue::fake();

        $user = User::factory()->create(['business_id' => $this->business->id]);

        $this->actingAs($user)
            ->postJson('/agent/workflows', [
                'name'  => 'API workflow',
                'steps' => [['agent_type' => 'content', 'instruction' => 'Write a post']],
            ])
            ->assertCreated()
            ->assertJsonStructure(['workflow_id', 'status', 'steps']);
    }

    // ── The DAG no longer completes workflows on its own ──────────

    public function test_dag_dispatch_hands_off_to_the_state_machine_not_direct_steps(): void
    {
        Queue::fake();

        app(AgentOrchestrator::class)->dispatchWorkflow(
            steps:      [['agent_type' => 'content', 'instruction' => 'a']],
            userId:     0,
            businessId: $this->business->id,
        );

        // Scheduling belongs to the state machine now — dispatchWorkflow() must
        // not push agent jobs itself (that was the second orchestrator).
        Queue::assertPushed(ProcessWorkflowJob::class, 1);
        Queue::assertNotPushed(RunAgentJob::class);
    }

    public function test_agent_task_is_dispatched_not_awaited(): void
    {
        Queue::fake();

        $workflow = $this->makeWorkflow();
        $task     = $this->makeTask($workflow);

        $deferred = app(WorkflowTaskRunner::class)->execute($task, $workflow);

        // FALSE == deferred. The old runner slept in 3s increments until the
        // nested agent job finished, pinning a queue worker the whole time.
        $this->assertFalse($deferred);
        $this->assertSame('running', $task->fresh()->status);
        Queue::assertPushed(RunAgentJob::class, 1);
    }

    public function test_losing_the_claim_race_does_not_double_dispatch(): void
    {
        Queue::fake();

        $workflow = $this->makeWorkflow();
        $task     = $this->makeTask($workflow); // status: pending in the DB and in-memory

        // Simulate a second worker's ProcessWorkflowJob having already
        // claimed this exact row between when THIS worker's query loaded it
        // as 'pending' and when it reaches execute() — the race
        // handleTaskExecution()'s query-then-execute loop makes possible
        // when two sibling tasks complete within the same second. $task's
        // in-memory copy is deliberately left stale at 'pending' to model
        // exactly that: this worker doesn't know it lost.
        WorkflowTask::where('id', $task->id)->update(['status' => 'running', 'started_at' => now()]);

        $handled = app(WorkflowTaskRunner::class)->execute($task, $workflow);

        // Before the atomic-claim fix, this unconditionally forceFill()'d
        // status=running and dispatched a second RunAgentJob for the same
        // task — doubling AI spend, or for a non-idempotent tool, a genuine
        // duplicate side effect. The conditional claim now affects 0 rows
        // (already 'running'), so this worker backs off instead.
        $this->assertTrue($handled);
        Queue::assertNotPushed(RunAgentJob::class);
    }

    public function test_completing_a_task_requeues_the_state_machine(): void
    {
        Queue::fake();

        $workflow = $this->makeWorkflow();
        $task     = $this->makeTask($workflow, ['status' => 'running']);

        app(WorkflowTaskRunner::class)->recordAsyncCompletion($task, ['result' => 'ok']);

        $this->assertSame('completed', $task->fresh()->status);
        Queue::assertPushed(ProcessWorkflowJob::class, 1);
    }

    // ── Dependencies, deadlock and timeouts ───────────────────────

    public function test_dependent_task_is_skipped_when_its_dependency_fails(): void
    {
        Queue::fake();

        $workflow = $this->makeWorkflow();
        $first    = $this->makeTask($workflow, ['name' => 'first', 'status' => 'failed']);
        $second   = $this->makeTask($workflow, ['name' => 'second', 'sequence' => 1, 'depends_on_task_id' => $first->id]);

        $this->assertTrue(app(WorkflowTaskRunner::class)->isBlockedForever($second));
    }

    public function test_workflow_fails_when_a_task_has_failed_permanently(): void
    {
        Queue::fake();

        $workflow = $this->makeWorkflow();
        $this->makeTask($workflow, ['status' => 'failed', 'error_message' => 'boom']);

        app(WorkflowStateMachine::class)->advance($workflow);

        $this->assertSame(Workflow::STATUS_FAILED, $workflow->fresh()->status);
    }

    public function test_timed_out_running_task_is_reaped_rather_than_waited_on(): void
    {
        Queue::fake();

        $workflow = $this->makeWorkflow();
        $this->makeTask($workflow, [
            'status'          => 'running',
            'started_at'      => now()->subMinutes(30),
            'timeout_seconds' => 60,
            'max_retries'     => 0,
        ]);

        app(WorkflowStateMachine::class)->advance($workflow);

        $this->assertSame(Workflow::STATUS_FAILED, $workflow->fresh()->status);
    }

    // ── Execution requires a settled receipt ──────────────────────

    public function test_execution_records_a_settled_receipt_and_advances(): void
    {
        Queue::fake();

        $workflow = $this->makeWorkflow(Workflow::STATUS_EXECUTION, 'agent_dag');

        app(WorkflowStateMachine::class)->advance($workflow);

        $workflow->refresh();

        // No executor is registered for agent_dag, so the NoExternalAction
        // executor must record an explicit receipt — the old resolveExecutor()
        // returned null and the workflow silently claimed success.
        $this->assertDatabaseHas('execution_receipts', [
            'subject_id' => $workflow->id,
            'kind'       => ExecutionReceipt::KIND_NO_EXTERNAL_ACTION,
            'status'     => ExecutionReceipt::STATUS_SKIPPED,
        ]);
        $this->assertNotNull($workflow->output['execution_receipt'] ?? null);
        $this->assertSame(Workflow::STATUS_COMPLETED, $workflow->status);
    }

    public function test_workflow_fails_when_an_executor_does_not_settle_a_receipt(): void
    {
        Queue::fake();

        app(WorkflowExecutorRegistry::class)->register('agent_dag', UnsettledExecutorStub::class);

        $workflow = $this->makeWorkflow(Workflow::STATUS_EXECUTION, 'agent_dag');

        app(WorkflowStateMachine::class)->advance($workflow);

        $this->assertSame(Workflow::STATUS_FAILED, $workflow->fresh()->status);
        $this->assertStringContainsString('did not settle a receipt', (string) $workflow->fresh()->error_message);
    }

    public function test_registry_always_resolves_an_executor(): void
    {
        $this->assertInstanceOf(
            NoExternalActionExecutor::class,
            app(WorkflowExecutorRegistry::class)->resolve('a_type_nobody_registered'),
        );
    }

    public function test_execution_is_idempotent_across_replays(): void
    {
        Queue::fake();

        $workflow = $this->makeWorkflow(Workflow::STATUS_EXECUTION, 'agent_dag');
        $executor = new NoExternalActionExecutor();

        $first  = $executor->execute($workflow, $workflow->envelope());
        $second = $executor->execute($workflow, $workflow->envelope());

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, ExecutionReceipt::where('subject_id', $workflow->id)->count());
    }
}

/** Executor that returns an unsettled receipt — must not be accepted. */
class UnsettledExecutorStub implements WorkflowExecutor
{
    public function execute(Workflow $workflow, ExecutionEnvelope $envelope): ExecutionReceipt
    {
        return ExecutionReceipt::create([
            'business_id'     => $envelope->businessId,
            'kind'            => ExecutionReceipt::KIND_WORKFLOW_EXECUTION,
            'idempotency_key' => 'stub:' . $workflow->id,
            'subject_type'    => Workflow::class,
            'subject_id'      => $workflow->id,
            'status'          => ExecutionReceipt::STATUS_IN_FLIGHT,
        ]);
    }
}
