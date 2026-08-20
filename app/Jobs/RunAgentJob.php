<?php
namespace App\Jobs;

use App\Exceptions\RateLimitException;
use App\Models\AgentJob;
use App\Models\WorkflowTask;
use App\Workflows\WorkflowTaskRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class RunAgentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Wall-clock budget for one agent run. WorkflowTask::effectiveTimeoutSeconds()
     * floors an agent_run task's reap threshold to this (+ a margin) so the
     * workflow layer can never reap and retry a task whose agent is still
     * legitimately running — see that method for the full reasoning.
     */
    public const MAX_RUNTIME_SECONDS = 600;

    public int $tries   = 3;
    public int $timeout = self::MAX_RUNTIME_SECONDS;
    public int $backoff = 30;

    public function __construct(public readonly string $agentJobId) {}

    public function handle(): void
    {
        $job = AgentJob::withoutGlobalScopes()->find($this->agentJobId);
        if (! $job) {
            return;
        }

        // ATOMIC CLAIM (adversarial audit, 2026-08-20). This used to be a
        // plain find() + status check — a read-then-act with nothing
        // preventing two workers from both passing it. Queues are
        // at-least-once: a duplicate delivery, a visibility-timeout
        // redelivery, or two Horizon workers racing the same payload could
        // all run the SAME agent job concurrently — two full agent loops,
        // double the token spend, and two sets of tool side effects
        // (including non-idempotent ones like publish_content, which
        // BaseAgent deliberately never retries precisely because a repeat
        // is a duplicate post, not a recovery).
        //
        // Only 'pending' is claimable. A row already 'running' means either
        // a concurrent worker owns it (correct to refuse) or a previous
        // worker died mid-run (also correct to refuse — we cannot know how
        // much spend/side effect already happened, and re-running repeats
        // it; SupervisorService::detectStuckAgentJobs() reaps that case on
        // its own 15-minute staleness sweep and reconciles the WorkflowTask).
        // The rate-limit path below resets status to 'pending' explicitly so
        // its own legitimate redelivery can re-claim.
        $claimed = AgentJob::withoutGlobalScopes()
            ->where('id', $this->agentJobId)
            ->where('status', 'pending')
            ->update(['status' => 'running', 'started_at' => now()]);

        if ($claimed === 0) {
            Log::info('RunAgentJob: refusing duplicate/non-claimable delivery', [
                'job_id' => $this->agentJobId,
                'status' => $job->status,
            ]);
            return;
        }

        $job->refresh();

        $agentClass = $job->agent_class;
        if (! class_exists($agentClass)) {
            $job->update(['status' => 'failed', 'error_message' => "Agent class not found: {$agentClass}"]);
            return;
        }

        try {
            /** @var \App\Agents\BaseAgent $agent */
            $agent = app($agentClass);
            $agent->run($job);

            // Report the outcome back to the workflow either way. An agent can
            // finish non-throwing but unsuccessful (max-steps exhaustion), and
            // that must fail the task instead of leaving the workflow waiting.
            $job->refresh();
            if ($job->workflow_id) {
                if ($job->status === 'completed') {
                    $this->advanceWorkflowDag($job);
                } elseif ($job->status === 'failed') {
                    $task = $this->resolveTask($job);
                    if ($task) {
                        app(WorkflowTaskRunner::class)->recordAsyncFailure(
                            $task,
                            $job->error_message ?: 'Agent job did not complete successfully',
                            expectedAttempt: $this->resolveAttempt($job),
                        );
                    }
                }
            }
        } catch (RateLimitException $e) {
            // Release back to queue after the provider's requested back-off window.
            // This keeps the Horizon worker free to process other jobs immediately.
            Log::info('RunAgentJob: rate limit — releasing job', [
                'job_id'      => $this->agentJobId,
                'retry_after' => $e->getRetryAfter(),
            ]);
            $job->update(['status' => 'pending']);
            $this->release($e->getRetryAfter());
        }
    }

    /**
     * Report this agent job's outcome back to its WorkflowTask.
     *
     * This job no longer schedules dependent steps or declares the workflow
     * complete — that was the second, competing completion path. It records the
     * task outcome and re-queues ProcessWorkflowJob; the state machine decides
     * what runs next and when the workflow is actually done.
     */
    private function advanceWorkflowDag(AgentJob $job): void
    {
        $task = $this->resolveTask($job);
        if (! $task) {
            return;
        }

        app(WorkflowTaskRunner::class)->recordAsyncCompletion(
            $task,
            ['agent_job_id' => $job->id, 'result' => $job->result],
            expectedAttempt: $this->resolveAttempt($job),
        );
    }

    private function resolveTask(AgentJob $job): ?WorkflowTask
    {
        $taskId = $job->metadata['workflow_task_id'] ?? null;

        return $taskId ? WorkflowTask::find($taskId) : null;
    }

    /** ADR-0004 decision 3 — see WorkflowTaskRunner::isCurrentAttempt(). */
    private function resolveAttempt(AgentJob $job): ?int
    {
        return $job->metadata['workflow_task_attempt'] ?? null;
    }

    public function failed(\Throwable $e): void
    {
        Log::error("RunAgentJob failed", ['job_id' => $this->agentJobId, 'error' => $e->getMessage()]);

        $job = AgentJob::find($this->agentJobId);

        AgentJob::where('id', $this->agentJobId)->update([
            'status'        => 'failed',
            'error_message' => substr($e->getMessage(), 0, 1000),
        ]);

        // Without this a workflow whose agent job died sat in task_execution
        // until the supervisor's 30-minute stuck sweep noticed it.
        if ($job && $job->workflow_id) {
            $task = $this->resolveTask($job);
            if ($task) {
                app(WorkflowTaskRunner::class)->recordAsyncFailure(
                    $task,
                    'Agent job failed: ' . substr($e->getMessage(), 0, 500),
                    expectedAttempt: $this->resolveAttempt($job),
                );
            }
        }
    }
}
