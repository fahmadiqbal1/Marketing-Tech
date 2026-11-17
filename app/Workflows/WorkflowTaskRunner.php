<?php

namespace App\Workflows;

use App\Agents\AgentOrchestrator;
use App\Jobs\ProcessWorkflowJob;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Services\Media\MediaPipelineService;
use App\Services\Skills\SkillExecutorService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Turns a WorkflowTask into work.
 *
 * Agent tasks are DISPATCHED, never awaited. The previous implementation slept
 * in 3-second increments for up to `timeout_seconds`, holding a Horizon worker
 * hostage for the entire duration of a nested agent run — with a handful of
 * concurrent workflows that deadlocks the queue. Continuation now arrives as an
 * event: RunAgentJob calls recordAsyncCompletion()/recordAsyncFailure(), which
 * re-dispatch ProcessWorkflowJob to advance the state machine.
 */
class WorkflowTaskRunner
{
    /** Task states that still owe the workflow an answer. */
    public const OUTSTANDING_STATES = ['pending', 'running'];

    public function __construct(
        private readonly AgentOrchestrator $orchestrator,
        private readonly SkillExecutorService $skills,
        private readonly MediaPipelineService $mediaPipeline,
    ) {}

    /**
     * Check if a task's dependencies are all met.
     */
    public function canExecute(WorkflowTask $task): bool
    {
        if (! $task->depends_on_task_id) {
            return true;
        }

        $dependency = WorkflowTask::find($task->depends_on_task_id);

        return $dependency && $dependency->status === 'completed';
    }

    /**
     * Whether a task can never run because the thing it waits on is finished
     * unsuccessfully (failed/skipped/cancelled) or missing entirely.
     */
    public function isBlockedForever(WorkflowTask $task): bool
    {
        if (! $task->depends_on_task_id) {
            return false;
        }

        $dependency = WorkflowTask::find($task->depends_on_task_id);

        if (! $dependency) {
            return true;
        }

        return in_array($dependency->status, ['failed', 'skipped', 'cancelled'], true);
    }

    /**
     * Start a single workflow task.
     *
     * @return bool TRUE when the task finished within this call (skill/media),
     *              FALSE when it was handed to the queue and will report back
     *              asynchronously (agent_run).
     */
    public function execute(WorkflowTask $task, Workflow $workflow): bool
    {
        // Atomic claim: only proceed if the row is still 'pending'. Without
        // this conditional, two near-simultaneous ProcessWorkflowJob runs
        // (e.g. triggered by two sibling tasks' recordAsyncCompletion()
        // within the same second) can both load the same pending task
        // before either claims it, both pass canExecute(), and both
        // dispatch a second agent run / skill exec / media job for the
        // exact same task — doubling AI spend, or for a non-idempotent
        // external action, a genuine duplicate side effect.
        // attempt_number increments on every successful claim (ADR-0004
        // decision 1) — the value startAgentTask() below stamps into the
        // dispatched AgentJob so a later async callback can prove it's still
        // reporting for THIS attempt, not one already reaped and retried.
        $claimed = WorkflowTask::where('id', $task->id)
            ->where('status', 'pending')
            ->update([
                'business_id' => $task->business_id ?? $workflow->business_id,
                'status' => 'running',
                'started_at' => now(),
                'attempt_number' => DB::raw('attempt_number + 1'),
            ]);

        if ($claimed === 0) {
            // Lost the claim race to another worker — it already owns this
            // task. Nothing to do here; the state machine will see it as
            // 'running' (or later 'completed') on its next pass.
            Log::info('WorkflowTaskRunner: lost claim race for task', ['task_id' => $task->id]);

            return true;
        }

        $task->refresh();

        try {
            if ($task->type === 'agent_run') {
                $this->startAgentTask($task, $workflow);

                return false; // deferred — completion arrives via RunAgentJob
            }

            $result = match ($task->type) {
                'skill_exec' => $this->runSkillTask($task, $workflow),
                'media_process' => $this->runMediaTask($task, $workflow),
                default => throw new \RuntimeException("Unknown task type: {$task->type}"),
            };

            $this->recordAsyncCompletion(
                $task, is_array($result) ? $result : ['result' => $result], false, $task->attempt_number
            );

            return true;
        } catch (\Throwable $e) {
            $this->handleTaskFailure($task, $workflow, $e, false, $task->attempt_number);

            return true;
        }
    }

    // ── Task type handlers ────────────────────────────────────────

    /**
     * Dispatch an agent job for this task and return immediately.
     */
    private function startAgentTask(WorkflowTask $task, Workflow $workflow): void
    {
        $agentType = $task->agent_type ?? 'content';
        $instruction = $task->input['instruction'] ?? $workflow->input_payload['instruction'] ?? $task->name;

        // Enrich with workflow context
        if (! empty($workflow->context['nodes'])) {
            $contextText = collect($workflow->context['nodes'])
                ->take(3)
                ->map(fn ($n) => ($n['title'] ?? '').': '.($n['content'] ?? ''))
                ->implode("\n");
            $instruction = $instruction."\n\nRelevant context:\n".$contextText;
        }

        $this->orchestrator->dispatchWorkflowStep(
            workflow: $workflow,
            taskId: $task->id,
            step: ['agent_type' => $agentType, 'instruction' => $instruction],
            attemptNumber: $task->attempt_number,
        );
    }

    private function runSkillTask(WorkflowTask $task, Workflow $workflow): array
    {
        // Enforcement, not convention (MEMORY lesson 77). The legacy
        // executable skills system is retired, but it was reachable: the
        // planner prompt used to OFFER skill_exec to the LLM, and this
        // method would then run it — a second, ungoverned skills system
        // alongside the proven RAG-manifest one. The prompt no longer
        // mentions it; this refuses it even if a task arrives from a stored
        // plan, a legacy row, or any future producer.
        if (! config('agents.executable_skills_enabled', false)) {
            throw new \RuntimeException(
                'skill_exec is disabled: the legacy executable skills system is retired pending a '
                .'governed skill framework (stable ID/version, schemas, validator, eval cases). '
                .'Set EXECUTABLE_SKILLS_ENABLED=true only once that exists.'
            );
        }

        $skillName = $task->skill_name;
        if (! $skillName) {
            throw new \RuntimeException('Skill task missing skill_name');
        }

        return $this->skills->execute($skillName, $task->input ?? [], $workflow->id);
    }

    private function runMediaTask(WorkflowTask $task, Workflow $workflow): array
    {
        $mediaAssetId = $task->input['media_asset_id'] ?? null;
        if (! $mediaAssetId) {
            throw new \RuntimeException('Media task missing media_asset_id');
        }

        return $this->mediaPipeline->processAsset($mediaAssetId, $task->input);
    }

    // ── Async callbacks (called by RunAgentJob) ───────────────────

    /**
     * A task finished successfully. Advances the workflow when $advance.
     *
     * $expectedAttempt (ADR-0004 decision 3): when RunAgentJob reports an
     * async agent_run result, it passes the attempt_number it was dispatched
     * with. If the task has since moved to a NEWER attempt (reaped and
     * retried by reapTimedOutTasks() while this one was still in flight),
     * this is a late callback from a superseded attempt — a no-op, not a
     * state corruption. Synchronous task types (skill_exec/media_process)
     * and reapTimedOutTasks() itself never pass this — they're always
     * acting on the current attempt by construction.
     */
    public function recordAsyncCompletion(WorkflowTask $task, array $output, bool $advance = true, ?int $expectedAttempt = null): void
    {
        // CAS, not check-then-update (adversarial audit, 2026-08-20). The
        // attempt check and the write used to be two separate statements, so
        // a success callback and a concurrent failure callback (or a reap)
        // could BOTH read a matching attempt_number and BOTH write — last
        // writer wins, and a genuinely-completed task could end up recorded
        // as failed (or vice versa). Folding the guard into the UPDATE's own
        // WHERE clause makes the transition atomic: exactly one of the
        // racing writers gets affected-rows=1, the rest no-op.
        //
        // status='running' is part of the guard too — a task already settled
        // (completed/failed/skipped) is never silently re-opened.
        $settled = $this->settleTask($task, $expectedAttempt, [
            'status' => 'completed',
            'output' => json_encode($output),
            'completed_at' => now(),
            'error_message' => null,
        ]);

        if (! $settled) {
            return;
        }

        $task->workflow?->log('info', 'task.completed', "Task '{$task->name}' completed", [
            'task_id' => $task->id,
            'type' => $task->type,
        ]);

        if ($advance) {
            ProcessWorkflowJob::dispatch($task->workflow_id);
        }
    }

    /**
     * A deferred task failed. Applies the retry policy, then advances the
     * workflow so the state machine can re-schedule or fail it. See
     * recordAsyncCompletion() for what $expectedAttempt guards against.
     */
    public function recordAsyncFailure(WorkflowTask $task, string $error, bool $advance = true, ?int $expectedAttempt = null): void
    {
        $workflow = $task->workflow;

        // Same CAS contract as recordAsyncCompletion() — see its comment.
        // retry_count is incremented inside the same atomic UPDATE (via a
        // raw expression) rather than by a separate increment(), so a lost
        // race cannot inflate the retry counter for a transition it did not
        // actually perform.
        $willRetry = $task->retry_count < $task->max_retries;

        $settled = $this->settleTask($task, $expectedAttempt, $willRetry
            ? [
                'status' => 'pending',
                'error_message' => $error,
                'started_at' => null,
                'retry_count' => DB::raw('retry_count + 1'),
            ]
            : [
                'status' => 'failed',
                'error_message' => $error,
                'completed_at' => now(),
            ]);

        if (! $settled) {
            return;
        }

        if ($willRetry) {
            $workflow?->log('warning', 'task.retry', "Task '{$task->name}' retrying ({$task->fresh()?->retry_count}/{$task->max_retries})", [
                'error' => $error,
            ]);
        } else {
            $workflow?->log('error', 'task.failed', "Task '{$task->name}' failed permanently", ['error' => $error]);
            Log::error('WorkflowTask failed permanently', ['task_id' => $task->id, 'error' => $error]);
        }

        if ($advance && $task->workflow_id) {
            ProcessWorkflowJob::dispatch($task->workflow_id);
        }
    }

    // ── Failure handling ──────────────────────────────────────────

    private function handleTaskFailure(
        WorkflowTask $task,
        Workflow $workflow,
        \Throwable $e,
        bool $advance,
        ?int $expectedAttempt = null,
    ): void {
        $this->recordAsyncFailure($task, $e->getMessage(), $advance, $expectedAttempt);
    }

    /**
     * Atomically move a RUNNING task to a settled state, optionally fenced to
     * a specific attempt_number.
     *
     * One conditional UPDATE carries every guard, so concurrent callers
     * cannot all pass a check and then all write:
     *   - status='running'   — a task already settled is never re-opened
     *   - attempt_number=?   — a callback from a superseded (reaped-and-
     *                          retried) attempt is a no-op, not corruption
     *
     * @return bool TRUE if THIS caller performed the transition.
     */
    private function settleTask(WorkflowTask $task, ?int $expectedAttempt, array $values): bool
    {
        $query = WorkflowTask::withoutGlobalScopes()
            ->where('id', $task->id)
            ->where('status', 'running');

        if ($expectedAttempt !== null) {
            $query->where('attempt_number', $expectedAttempt);
        }

        $affected = $query->update($values);

        if ($affected === 0) {
            Log::info('WorkflowTaskRunner: settle skipped — task not running or superseded attempt', [
                'task_id' => $task->id,
                'expected_attempt' => $expectedAttempt,
                'current_attempt' => WorkflowTask::withoutGlobalScopes()->where('id', $task->id)->value('attempt_number'),
                'current_status' => WorkflowTask::withoutGlobalScopes()->where('id', $task->id)->value('status'),
            ]);

            return false;
        }

        $task->refresh();

        return true;
    }
}
