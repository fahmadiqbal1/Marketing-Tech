<?php

namespace App\Workflows;

use App\Agents\AgentOrchestrator;
use App\Jobs\ProcessWorkflowJob;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Services\Media\MediaPipelineService;
use App\Services\Skills\SkillExecutorService;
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
        private readonly AgentOrchestrator    $orchestrator,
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
        $claimed = WorkflowTask::where('id', $task->id)
            ->where('status', 'pending')
            ->update([
                'business_id' => $task->business_id ?? $workflow->business_id,
                'status'      => 'running',
                'started_at'  => now(),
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
                'skill_exec'    => $this->runSkillTask($task, $workflow),
                'media_process' => $this->runMediaTask($task, $workflow),
                default         => throw new \RuntimeException("Unknown task type: {$task->type}"),
            };

            $this->recordAsyncCompletion($task, is_array($result) ? $result : ['result' => $result], false);

            return true;
        } catch (\Throwable $e) {
            $this->handleTaskFailure($task, $workflow, $e, false);

            return true;
        }
    }

    // ── Task type handlers ────────────────────────────────────────

    /**
     * Dispatch an agent job for this task and return immediately.
     */
    private function startAgentTask(WorkflowTask $task, Workflow $workflow): void
    {
        $agentType   = $task->agent_type ?? 'content';
        $instruction = $task->input['instruction'] ?? $workflow->input_payload['instruction'] ?? $task->name;

        // Enrich with workflow context
        if (! empty($workflow->context['nodes'])) {
            $contextText = collect($workflow->context['nodes'])
                ->take(3)
                ->map(fn ($n) => ($n['title'] ?? '') . ': ' . ($n['content'] ?? ''))
                ->implode("\n");
            $instruction = $instruction . "\n\nRelevant context:\n" . $contextText;
        }

        $this->orchestrator->dispatchWorkflowStep(
            workflow: $workflow,
            taskId:   $task->id,
            step:     ['agent_type' => $agentType, 'instruction' => $instruction],
        );
    }

    private function runSkillTask(WorkflowTask $task, Workflow $workflow): array
    {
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
     */
    public function recordAsyncCompletion(WorkflowTask $task, array $output, bool $advance = true): void
    {
        $task->update([
            'status'       => 'completed',
            'output'       => $output,
            'completed_at' => now(),
            'error_message' => null,
        ]);

        $task->workflow?->log('info', 'task.completed', "Task '{$task->name}' completed", [
            'task_id' => $task->id,
            'type'    => $task->type,
        ]);

        if ($advance) {
            ProcessWorkflowJob::dispatch($task->workflow_id);
        }
    }

    /**
     * A deferred task failed. Applies the retry policy, then advances the
     * workflow so the state machine can re-schedule or fail it.
     */
    public function recordAsyncFailure(WorkflowTask $task, string $error, bool $advance = true): void
    {
        $workflow = $task->workflow;

        if ($task->retry_count < $task->max_retries) {
            $task->increment('retry_count');
            $task->update([
                'status'        => 'pending',
                'error_message' => $error,
                'started_at'    => null,
            ]);
            $workflow?->log('warning', 'task.retry', "Task '{$task->name}' retrying ({$task->retry_count}/{$task->max_retries})", [
                'error' => $error,
            ]);
        } else {
            $task->update([
                'status'        => 'failed',
                'error_message' => $error,
                'completed_at'  => now(),
            ]);
            $workflow?->log('error', 'task.failed', "Task '{$task->name}' failed permanently", ['error' => $error]);
            Log::error('WorkflowTask failed permanently', ['task_id' => $task->id, 'error' => $error]);
        }

        if ($advance && $task->workflow_id) {
            ProcessWorkflowJob::dispatch($task->workflow_id);
        }
    }

    // ── Failure handling ──────────────────────────────────────────

    private function handleTaskFailure(WorkflowTask $task, Workflow $workflow, \Throwable $e, bool $advance): void
    {
        $this->recordAsyncFailure($task, $e->getMessage(), $advance);
    }
}
