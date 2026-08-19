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

    public int $tries   = 3;
    public int $timeout = 600;
    public int $backoff = 30;

    public function __construct(public readonly string $agentJobId) {}

    public function handle(): void
    {
        $job = AgentJob::find($this->agentJobId);
        if (! $job || in_array($job->status, ['completed', 'failed', 'cancelled'])) {
            return;
        }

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
