<?php

namespace App\Workflows;

use App\Models\ExecutionReceipt;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Services\AI\AIRouter;
use App\Services\Knowledge\ContextGraphService;
use App\Services\Telegram\TelegramBotService;
use App\Services\Supervisor\SupervisorService;
use App\Workflows\Executors\WorkflowExecutorRegistry;
use Illuminate\Support\Facades\Log;

class WorkflowStateMachine
{
    public function __construct(
        private readonly AIRouter                 $aiRouter,
        private readonly ContextGraphService      $contextGraph,
        private readonly WorkflowTaskRunner       $taskRunner,
        private readonly TelegramBotService       $telegram,
        private readonly SupervisorService        $supervisor,
        private readonly WorkflowExecutorRegistry $executors,
    ) {}

    /**
     * Advance a workflow through its state machine.
     * Called repeatedly by ProcessWorkflowJob until terminal state.
     */
    public function advance(Workflow $workflow): void
    {
        try {
            match ($workflow->status) {
                Workflow::STATUS_INTAKE            => $this->handleIntake($workflow),
                Workflow::STATUS_CONTEXT_RETRIEVAL => $this->handleContextRetrieval($workflow),
                Workflow::STATUS_PLANNING          => $this->handlePlanning($workflow),
                Workflow::STATUS_TASK_EXECUTION    => $this->handleTaskExecution($workflow),
                Workflow::STATUS_REVIEW            => $this->handleReview($workflow),
                Workflow::STATUS_OWNER_APPROVAL    => $this->handleOwnerApproval($workflow),
                Workflow::STATUS_EXECUTION         => $this->handleExecution($workflow),
                Workflow::STATUS_OBSERVATION       => $this->handleObservation($workflow),
                Workflow::STATUS_LEARNING          => $this->handleLearning($workflow),
                default                            => null,
            };
        } catch (\Throwable $e) {
            $this->handleFailure($workflow, $e);
        }
    }

    // ── State handlers ────────────────────────────────────────────

    private function handleIntake(Workflow $workflow): void
    {
        $workflow->log('info', 'state.intake', 'Workflow received and validated');

        // Validate input payload has required fields
        $input = $workflow->input_payload;
        if (empty($input)) {
            throw new \RuntimeException('Workflow input payload is empty');
        }

        $workflow->transitionTo(Workflow::STATUS_CONTEXT_RETRIEVAL);
        $this->advance($workflow->fresh());
    }

    private function handleContextRetrieval(Workflow $workflow): void
    {
        $workflow->log('info', 'state.context_retrieval', 'Retrieving relevant context from knowledge graph');

        $instruction = $workflow->input_payload['instruction'] ?? $workflow->name;

        // Pull semantically relevant nodes from context graph
        $context = $this->contextGraph->retrieveForWorkflow(
            instruction: $instruction,
            workflowType: $workflow->type,
            topK: 8,
        );

        $workflow->update(['context' => $context]);
        $workflow->log('info', 'state.context_retrieved', 'Context retrieved', ['node_count' => count($context['nodes'] ?? [])]);

        $workflow->transitionTo(Workflow::STATUS_PLANNING);
        $this->advance($workflow->fresh());
    }

    private function handlePlanning(Workflow $workflow): void
    {
        $workflow->log('info', 'state.planning', 'Generating task plan');

        $plan = $this->generatePlan($workflow);

        // Dependencies are NAMES in the plan; task ids do not exist yet. Resolve them against the
        // plan itself. A plan whose dependencies do not resolve is refused as a whole: running part
        // of it (or running a step ahead of what it needed) is worse than the single-task fallback.
        try {
            $dependsOn = PlanGraph::fromNamedTasks($plan['tasks']);
        } catch (\InvalidArgumentException $e) {
            $workflow->log('warning', 'state.plan_rejected', 'Planner output rejected, using the single-task fallback: ' . $e->getMessage());
            Log::warning('Workflow plan rejected', ['workflow' => $workflow->id, 'reason' => $e->getMessage()]);

            $plan      = $this->fallbackPlan($workflow);
            $dependsOn = [0 => null];
        }

        // Create WorkflowTask records from plan, then wire dependencies to the real ids.
        $taskIds = [];
        foreach ($plan['tasks'] as $i => $taskDef) {
            $taskIds[$i] = WorkflowTask::create([
                'business_id'  => $workflow->business_id,
                'workflow_id'  => $workflow->id,
                'name'         => $taskDef['name'],
                'type'         => $taskDef['type'],
                'sequence'     => $i,
                'agent_type'   => $taskDef['agent_type'] ?? null,
                'skill_name'   => $taskDef['skill'] ?? null,
                'input'        => $taskDef['input'] ?? [],
                'metadata'     => $taskDef['metadata'] ?? [],
                'timeout_seconds' => $taskDef['timeout'] ?? 300,
            ])->id;
        }

        foreach ($dependsOn as $i => $dependency) {
            if ($dependency !== null) {
                WorkflowTask::where('id', $taskIds[$i])->update(['depends_on_task_id' => $taskIds[$dependency]]);
            }
        }

        $workflow->update(['plan' => $plan]);
        $workflow->log('info', 'state.plan_created', 'Plan created', ['task_count' => count($plan['tasks'])]);

        // Check if this workflow type requires approval before executing
        if ($workflow->requires_approval) {
            $this->requestApproval($workflow, 'Plan ready for approval');
            $workflow->transitionTo(Workflow::STATUS_OWNER_APPROVAL);
        } else {
            $workflow->transitionTo(Workflow::STATUS_TASK_EXECUTION);
            $this->advance($workflow->fresh());
        }
    }

    /**
     * Schedule every task whose dependencies are met, then STOP.
     *
     * This is the single scheduler for both workflow paths (the planner's tasks
     * and the fast agent DAG). It never waits: agent tasks are dispatched and
     * report back through WorkflowTaskRunner::recordAsync*(), which re-queues
     * ProcessWorkflowJob and lands us back here. Skill/media tasks complete
     * inline, so the loop below also picks up whatever they unblocked.
     */
    private function handleTaskExecution(Workflow $workflow): void
    {
        $this->reapTimedOutTasks($workflow);

        // A permanently failed task fails the workflow — do not keep scheduling.
        $failed = $workflow->tasks()->where('status', 'failed')->get();
        if ($failed->isNotEmpty()) {
            throw new \RuntimeException('Tasks failed: ' . $failed->pluck('name')->implode(', '));
        }

        // Keep scheduling while inline tasks unblock further work.
        $dispatchedAny = false;

        do {
            $progressed = false;

            foreach ($workflow->tasks()->where('status', 'pending')->get() as $task) {
                if ($this->taskRunner->isBlockedForever($task)) {
                    $task->update([
                        'status'        => 'skipped',
                        'error_message' => 'Dependency did not complete',
                        'completed_at'  => now(),
                    ]);
                    $progressed = true;
                    continue;
                }

                if (! $this->taskRunner->canExecute($task)) {
                    continue;
                }

                $dispatchedAny = true;
                // TRUE == finished inline, so another pass may unblock more.
                $progressed = $this->taskRunner->execute($task, $workflow) || $progressed;
            }
        } while ($progressed);

        $outstanding = $workflow->tasks()
            ->whereIn('status', WorkflowTaskRunner::OUTSTANDING_STATES)
            ->count();

        if ($outstanding === 0) {
            $workflow->log('info', 'state.tasks_complete', 'All tasks completed');
            $workflow->transitionTo(Workflow::STATUS_REVIEW);
            $this->advance($workflow->fresh());

            return;
        }

        // Deadlock guard: work is left but nothing is running and nothing can
        // start. Without this the workflow would sit in task_execution until the
        // supervisor's 30-minute stuck sweep noticed.
        $running = $workflow->tasks()->where('status', 'running')->count();
        if (! $dispatchedAny && $running === 0) {
            throw new \RuntimeException(
                'Workflow deadlocked: ' . $outstanding . ' task(s) pending but none are executable '
                . '(unsatisfiable or circular dependency).'
            );
        }

        // Touch the workflow so stuck-detection measures from last real progress.
        $workflow->forceFill(['updated_at' => now()])->save();
        $workflow->log('debug', 'state.tasks_waiting', "Waiting on {$outstanding} task(s)", [
            'running' => $running,
        ]);
    }

    /**
     * Fail tasks that were dispatched but never reported back within their
     * timeout — the replacement for the old in-worker sleep() timeout.
     */
    private function reapTimedOutTasks(Workflow $workflow): void
    {
        $running = $workflow->tasks()
            ->where('status', 'running')
            ->whereNotNull('started_at')
            ->get();

        foreach ($running as $task) {
            $timeout = (int) ($task->timeout_seconds ?: 300);

            if ($task->started_at->addSeconds($timeout)->isFuture()) {
                continue;
            }

            $workflow->log('warning', 'task.timeout', "Task '{$task->name}' exceeded {$timeout}s", [
                'task_id' => $task->id,
            ]);

            // advance=false — we are already inside the state machine.
            $this->taskRunner->recordAsyncFailure($task, "Task timed out after {$timeout}s", false);
        }
    }

    private function handleReview(Workflow $workflow): void
    {
        $workflow->log('info', 'state.review', 'Reviewing task outputs');

        $tasks  = $workflow->tasks()->get();
        $failed = $tasks->where('status', 'failed');

        if ($failed->count() > 0) {
            $names = $failed->pluck('name')->implode(', ');
            throw new \RuntimeException("Tasks failed: {$names}");
        }

        // Anything that is not completed is work this workflow did not do. A `skipped` task (its
        // dependency never completed) used to pass straight through here, so a workflow that had
        // dropped part of its plan still reported success.
        $incomplete = $tasks->where('status', '!=', 'completed');
        if ($incomplete->isNotEmpty()) {
            $detail = $incomplete->map(fn ($t) => "{$t->name} ({$t->status})")->implode(', ');
            throw new \RuntimeException("Tasks did not complete: {$detail}");
        }

        // Collect all outputs into workflow output
        $outputs = $tasks->where('status', 'completed')
            ->mapWithKeys(fn($t) => [$t->name => $t->output])
            ->toArray();

        $workflow->update(['output' => $outputs]);

        // High-stakes workflows need human sign-off
        if ($this->requiresPostExecutionApproval($workflow)) {
            $this->requestApproval($workflow, 'Results ready for review');
            $workflow->transitionTo(Workflow::STATUS_OWNER_APPROVAL);
        } else {
            $workflow->transitionTo(Workflow::STATUS_EXECUTION);
            $this->advance($workflow->fresh());
        }
    }

    private function handleOwnerApproval(Workflow $workflow): void
    {
        // Waiting state — nothing to do here
        // Approval comes via WorkflowDispatcher::approve() called from Telegram
        $workflow->log('debug', 'state.awaiting_approval', 'Waiting for owner approval');
    }

    /**
     * Perform the promised external action and record a durable receipt.
     *
     * The workflow may NOT advance to observation without a settled receipt.
     * Previously resolveExecutor() returned null for every type, so this state
     * did nothing at all and the workflow still reported success — a workflow
     * could claim "campaign executed" having sent nothing.
     */
    private function handleExecution(Workflow $workflow): void
    {
        $workflow->log('info', 'state.execution', 'Executing approved output');

        $executor = $this->executors->resolve($workflow->type);
        $receipt  = $executor->execute($workflow, $workflow->envelope());

        if (! $receipt instanceof ExecutionReceipt || ! $receipt->isSettled()) {
            throw new \RuntimeException(sprintf(
                'Executor %s did not settle a receipt for workflow type "%s" (status: %s). '
                . 'Refusing to report execution as complete.',
                $executor::class,
                $workflow->type,
                $receipt instanceof ExecutionReceipt ? $receipt->status : 'none',
            ));
        }

        $output = $workflow->output ?? [];
        $output['execution_receipt'] = [
            'id'          => $receipt->id,
            'kind'        => $receipt->kind,
            'status'      => $receipt->status,
            'external_id' => $receipt->external_id,
            'url'         => $receipt->external_url,
            'executor'    => $executor::class,
            'at'          => optional($receipt->occurred_at)->toIso8601String(),
        ];
        $workflow->update(['output' => $output]);

        $workflow->log('info', 'state.execution_receipt', "Execution settled: {$receipt->status}", [
            'receipt_id' => $receipt->id,
            'kind'       => $receipt->kind,
        ]);

        $workflow->transitionTo(Workflow::STATUS_OBSERVATION);
        $this->advance($workflow->fresh());
    }

    private function handleObservation(Workflow $workflow): void
    {
        $workflow->log('info', 'state.observation', 'Observing execution results');

        // Collect any metrics/signals from the execution
        $observations = [
            'completed_tasks' => $workflow->tasks()->where('status', 'completed')->count(),
            'total_tasks'     => $workflow->tasks()->count(),
            'duration_s'      => $workflow->started_at ? now()->diffInSeconds($workflow->started_at) : 0,
            'output_keys'     => array_keys($workflow->output ?? []),
        ];

        $meta = $workflow->metadata;
        $meta['observations'] = $observations;
        $workflow->update(['metadata' => $meta]);

        $workflow->transitionTo(Workflow::STATUS_LEARNING);
        $this->advance($workflow->fresh());
    }

    private function handleLearning(Workflow $workflow): void
    {
        $workflow->log('info', 'state.learning', 'Storing learnings in context graph');

        // Extract learnings and persist to context graph for future workflows
        $this->contextGraph->learnFromWorkflow($workflow);

        // Notify user
        $summary = $this->buildCompletionSummary($workflow);
        if ($workflow->chat_id) {
            $this->telegram->sendMessage($workflow->chat_id, $summary);
        }

        $workflow->transitionTo(Workflow::STATUS_COMPLETED);
        $workflow->log('info', 'state.completed', 'Workflow completed successfully');
    }

    // ── Failure handling ──────────────────────────────────────────

    private function handleFailure(Workflow $workflow, \Throwable $e): void
    {
        $message = $e->getMessage();
        Log::error("Workflow failure", ['id' => $workflow->id, 'error' => $message, 'state' => $workflow->status]);

        $workflow->log('error', 'state.failed', $message, ['exception' => get_class($e)]);
        $workflow->transitionTo(Workflow::STATUS_FAILED, $message);

        // Emit system event for supervisor
        $this->supervisor->handleWorkflowFailure($workflow, $message);

        // Notify user
        if ($workflow->chat_id) {
            $this->telegram->sendMessage(
                $workflow->chat_id,
                "❌ Workflow `{$workflow->id}` failed\n*{$workflow->name}*\nError: " . substr($message, 0, 200)
                . "\n\nAttempts: {$workflow->retry_count}/{$workflow->max_retries}"
            );
        }
    }

    // ── Helpers ───────────────────────────────────────────────────

    private function generatePlan(Workflow $workflow): array
    {
        $instruction = $workflow->input_payload['instruction'] ?? $workflow->name;
        $type        = $workflow->type;
        $context     = json_encode($workflow->context ?? []);

        $prompt = <<<PROMPT
You are a workflow planner. Generate a task execution plan for this {$type} workflow.

Instruction: {$instruction}
Available context: {$context}

Available task types:
- agent_run: run an AI agent (specify agent_type: marketing|content|hiring|growth|media|knowledge)
- skill_exec: execute a registered skill (specify skill: skill_name)
- media_process: process media through the pipeline

Return ONLY valid JSON:
{
  "tasks": [
    {
      "name": "task_name",
      "type": "agent_run|skill_exec|media_process",
      "agent_type": "agent_name_if_agent_run",
      "skill": "skill_name_if_skill_exec",
      "input": {"key": "value"},
      "timeout": 300,
      "depends_on": null
    }
  ],
  "estimated_duration_minutes": 5,
  "requires_approval": false
}

Rules:
- Every task "name" must be unique.
- "depends_on" is null, or the exact "name" of ANOTHER task in this plan that must finish first. Never reference anything else.
- Keep it simple — 1-5 tasks maximum. Each task must directly contribute to fulfilling the instruction.
PROMPT;

        $raw  = $this->aiRouter->complete($prompt, 'gpt-4o', 1024, 0.2);
        $plan = json_decode($raw, true);

        if (! is_array($plan) || empty($plan['tasks']) || ! is_array($plan['tasks'])) {
            return $this->fallbackPlan($workflow);
        }

        return $plan;
    }

    /** One task that carries out the whole instruction. */
    private function fallbackPlan(Workflow $workflow): array
    {
        return [
            'tasks' => [[
                'name'       => 'execute_instruction',
                'type'       => 'agent_run',
                'agent_type' => $workflow->type,
                'input'      => ['instruction' => $workflow->input_payload['instruction'] ?? $workflow->name],
                'timeout'    => 300,
            ]],
            'estimated_duration_minutes' => 3,
            'requires_approval' => false,
        ];
    }

    private function requiresPostExecutionApproval(Workflow $workflow): bool
    {
        // Campaign sends and job postings need human approval
        return in_array($workflow->type, ['marketing', 'hiring'])
            && ! $workflow->approval_granted;
    }

    private function requestApproval(Workflow $workflow, string $reason): void
    {
        if (! $workflow->chat_id) {
            return;
        }

        $this->telegram->sendMessage(
            $workflow->chat_id,
            "⏳ *Approval required*\n\nWorkflow: `{$workflow->id}`\n{$workflow->name}\n\nReason: {$reason}\n\nReply with `/approve {$workflow->id}` to proceed.",
            $this->telegram->inlineKeyboard([[
                ['text' => 'Approve', 'callback_data' => "confirm_run:" . base64_encode($workflow->id)],
                ['text' => 'Cancel',  'callback_data' => "cancel_job:{$workflow->id}"],
            ]])
        );
    }

    private function buildCompletionSummary(Workflow $workflow): string
    {
        $duration = $workflow->started_at
            ? now()->diffInSeconds($workflow->started_at) . 's'
            : 'unknown';

        return "✅ *Workflow completed*\n"
             . "`{$workflow->id}`\n"
             . "*{$workflow->name}*\n"
             . "Duration: {$duration}\n"
             . "Tasks: {$workflow->tasks()->where('status','completed')->count()} completed";
    }

}
