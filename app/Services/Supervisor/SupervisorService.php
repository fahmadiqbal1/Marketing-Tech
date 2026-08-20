<?php

namespace App\Services\Supervisor;

use App\Jobs\ProcessWorkflowJob;
use App\Models\Business;
use App\Models\Workflow;
use App\Models\AgentJob;
use App\Models\SystemEvent;
use App\Models\WorkflowTask;
use App\Services\ApiCredentialService;
use App\Services\Telegram\TelegramBotService;
use App\Workflows\WorkflowDispatcher;
use App\Workflows\WorkflowTaskRunner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

class SupervisorService
{
    // Thresholds
    private int $stuckWorkflowMinutes = 30;  // workflows stuck in non-terminal state
    private int $stuckJobMinutes      = 15;  // agent jobs stuck running
    private int $maxRetryAttempts     = 3;

    public function __construct(
        private readonly TelegramBotService  $telegram,
        private readonly WorkflowDispatcher  $dispatcher,
        private readonly ApiCredentialService $credentials,
    ) {}

    /**
     * Main supervisor tick — run every minute from scheduler.
     */
    public function tick(): void
    {
        $this->nudgeInFlightWorkflows();
        $this->detectStuckWorkflows();
        $this->detectStuckAgentJobs();
        $this->sendPendingAlerts();
        $this->updateHealthMetrics();
    }

    /**
     * Gate 3, G3-2: a scheduled reconciler for task-level recovery, replacing
     * reliance on the blunt "restart the whole workflow after 30 minutes"
     * path in detectStuckWorkflows(). WorkflowStateMachine::reapTimedOutTasks()
     * already correctly fails/retries any task whose started_at +
     * timeout_seconds has elapsed — timeout_seconds IS effectively a lease —
     * but it only runs when ProcessWorkflowJob ticks, which was previously
     * only triggered by a SIBLING task completing. A workflow with no other
     * activity (a single hung task, nothing else in flight) had no trigger
     * at all until the 30-minute whole-workflow sweep. This gives every
     * in-flight workflow a chance every minute, so a single dead task gets
     * reaped and retried on its own — not the whole workflow restarted.
     */
    private function nudgeInFlightWorkflows(): void
    {
        Workflow::where('status', Workflow::STATUS_TASK_EXECUTION)
            ->whereNull('deleted_at')
            ->pluck('id')
            ->each(fn (string $id) => ProcessWorkflowJob::dispatch($id));
    }

    /**
     * Called when a workflow transitions to FAILED.
     */
    public function handleWorkflowFailure(Workflow $workflow, string $error): void
    {
        $this->emitEvent('workflow_failed', 'error', 'Workflow', $workflow->id, $error, [
            'workflow_type' => $workflow->type,
            'retry_count'   => $workflow->retry_count,
            'max_retries'   => $workflow->max_retries,
        ]);

        // Auto-retry if within limits
        if ($workflow->retry_count < $workflow->max_retries) {
            $retryIn = pow(2, $workflow->retry_count) * 30; // 30s, 60s, 120s
            Log::info("Scheduling workflow retry", [
                'id'      => $workflow->id,
                'attempt' => $workflow->retry_count + 1,
                'in_s'    => $retryIn,
            ]);

            dispatch(function () use ($workflow) {
                app(WorkflowDispatcher::class)->retry($workflow->id);
            })->delay(now()->addSeconds($retryIn));
        } else {
            // Move to dead-letter queue
            $this->deadLetter('workflow', $workflow->id, $error, $workflow->input_payload ?? []);

            // Notify admin
            $this->alertAdmin(
                "💀 Workflow permanently failed",
                "ID: `{$workflow->id}`\nName: {$workflow->name}\nError: " . substr($error, 0, 200),
                $workflow->chat_id,
                $workflow->business_id,
            );
        }
    }

    /**
     * Detect workflows stuck in non-terminal states.
     */
    private function detectStuckWorkflows(): void
    {
        $nonTerminal = [
            Workflow::STATUS_INTAKE,
            Workflow::STATUS_CONTEXT_RETRIEVAL,
            Workflow::STATUS_PLANNING,
            Workflow::STATUS_TASK_EXECUTION,
            Workflow::STATUS_REVIEW,
            Workflow::STATUS_EXECUTION,
            Workflow::STATUS_OBSERVATION,
            Workflow::STATUS_LEARNING,
        ];

        $stuck = Workflow::whereIn('status', $nonTerminal)
            ->where('updated_at', '<', now()->subMinutes($this->stuckWorkflowMinutes))
            ->whereNull('deleted_at')
            ->get();

        foreach ($stuck as $workflow) {
            Log::warning("Stuck workflow detected", [
                'id'     => $workflow->id,
                'status' => $workflow->status,
                'age_m'  => now()->diffInMinutes($workflow->updated_at),
            ]);

            $this->emitEvent(
                'workflow_stuck', 'warning', 'Workflow', $workflow->id,
                "Workflow stuck in {$workflow->status} for " . now()->diffInMinutes($workflow->updated_at) . " minutes",
                ['status' => $workflow->status],
                businessId: $workflow->business_id,
            );

            if ($workflow->retry_count < $workflow->max_retries) {
                // Re-dispatch if retry budget allows.
                $workflow->update(['status' => Workflow::STATUS_FAILED, 'error_message' => 'Stuck - auto-recovered']);
                app(WorkflowDispatcher::class)->retry($workflow->id);
            } else {
                // Retry budget already exhausted — this used to fall through
                // and do nothing at all (no fail, no dead-letter, no alert),
                // so the same stuck workflow got silently re-logged every
                // minute forever. Terminate it for real.
                $workflow->update(['status' => Workflow::STATUS_FAILED, 'error_message' => 'Stuck - retry budget exhausted']);
                $this->deadLetter('workflow', $workflow->id, 'Stuck in ' . $workflow->status . ' — retry budget exhausted', $workflow->input_payload ?? []);
                $this->emitEvent(
                    'workflow_stuck_terminal', 'error', 'Workflow', $workflow->id,
                    "Workflow \"{$workflow->name}\" stuck and out of retries — needs an operator.",
                    ['status' => $workflow->status],
                    businessId: $workflow->business_id,
                );
            }
        }
    }

    /**
     * Detect agent jobs stuck in 'running' state.
     */
    private function detectStuckAgentJobs(): void
    {
        $stuck = AgentJob::where('status', 'running')
            ->where('updated_at', '<', now()->subMinutes($this->stuckJobMinutes))
            ->get();

        foreach ($stuck as $job) {
            Log::warning("Stuck agent job", ['id' => $job->id, 'type' => $job->agent_type]);

            $job->update([
                'status'        => 'failed',
                'error_message' => 'Timed out — stuck in running state',
            ]);

            // Gate 3, G3-6: force-failing the AgentJob here previously left its
            // WorkflowTask ghosted at 'running' forever — the state machine
            // only advances on recordAsyncCompletion()/recordAsyncFailure(),
            // and this reaping path never called either, so a workflow whose
            // agent job got stuck-reaped sat waiting on a task that would
            // never report back on its own. Guard on status === 'running'
            // specifically (not the wider OUTSTANDING_STATES, which also
            // includes 'pending'): nudgeInFlightWorkflows() may have already
            // reclaimed this exact task via reapTimedOutTasks() earlier in
            // this same tick(), flipping it to 'pending' — reconciling it
            // again here would double-count the retry.
            if ($job->workflow_id) {
                $taskId = $job->metadata['workflow_task_id'] ?? null;
                $task   = $taskId ? WorkflowTask::find($taskId) : null;
                if ($task && $task->status === 'running') {
                    app(WorkflowTaskRunner::class)->recordAsyncFailure(
                        $task,
                        'Agent job timed out — reaped by supervisor:tick',
                    );
                }
            }

            $this->emitEvent(
                'agent_job_stuck', 'error', 'AgentJob', $job->id,
                "Agent job stuck: {$job->agent_type}", [],
                businessId: $job->business_id,
            );

            // The owner's last message was "agent started..." with nothing
            // ever following it — force-failing the AgentJob here bypassed
            // BaseAgent::notifyUser() entirely. Tell them directly, the same
            // way a normal failure would.
            if ($job->chat_id) {
                try {
                    $bot = $job->business_id
                        ? $this->telegram->forBusiness(Business::findOrFail($job->business_id), $this->credentials)
                        : $this->telegram;
                    $bot->sendMessage((int) $job->chat_id, "⚠️ Your {$job->agent_type} request timed out and was stopped.");
                } catch (\Throwable $e) {
                    Log::warning('Failed to notify owner of stuck agent job', ['error' => $e->getMessage()]);
                }
            }
        }
    }

    /**
     * Send pending Telegram notifications for error/critical events.
     *
     * SystemEvent::emit()'s $chatId was never passed a non-null value
     * anywhere in the codebase — this query used to filter on it and
     * therefore always returned nothing. business_id is the field that
     * actually gets set by callers (publish failures, compliance blocks,
     * circuit breaker opens, ...); resolve THAT business's own bot
     * (forBusiness()) and broadcast to every chat id it has configured,
     * matching the pattern SendCalendarApprovalCardJob already uses.
     */
    private function sendPendingAlerts(): void
    {
        $pendingEvents = SystemEvent::whereIn('severity', ['error', 'critical'])
            ->where('notified', false)
            ->where('occurred_at', '<', now()->subMinutes(2)) // slight delay to batch
            ->whereNotNull('business_id')
            ->limit(20)
            ->get()
            ->groupBy('business_id');

        foreach ($pendingEvents as $businessId => $events) {
            $business = Business::find($businessId);

            if (! $business) {
                // Tenant no longer exists — nothing to route to; stop retrying.
                SystemEvent::whereIn('id', $events->pluck('id'))->update(['notified' => true]);
                continue;
            }

            $allowed = (array) ($business->settings['telegram_allowed_chat_ids'] ?? []);
            if (empty($allowed)) {
                // No configured chat to send to — leaving notified=false would
                // just re-select these every tick forever with nowhere to go.
                // The event row itself still exists for the dashboard/API.
                SystemEvent::whereIn('id', $events->pluck('id'))->update(['notified' => true]);
                continue;
            }

            // No bot binding here any more: TelegramOutboxService resolves the
            // tenant bot at DELIVERY time. Binding up front meant a business
            // whose token was temporarily unreadable had its alerts skipped
            // entirely (and, since the events stayed notified=false, re-tried
            // from scratch every tick with no durable record). Enqueueing
            // regardless means a token problem becomes a recorded, retried
            // outbox failure instead of a silent skip.

            // Enqueue rather than send directly (adversarial audit roadmap,
            // Gate 3 — "no critical notification is considered delivered
            // merely because an API call did not throw").
            //
            // The previous loop called sendMessage() and set $sentAny = true
            // on anything that didn't throw — but sendMessage() RETURNS
            // ['ok' => false, ...] for a Telegram API rejection rather than
            // throwing, so a refused send counted as delivered and the event
            // was permanently marked notified. A transient outage lost the
            // alert outright, with no retry. This is the generic error ->
            // owner bridge, so a silently dropped message here is exactly the
            // failure mode the whole supervisor exists to prevent.
            //
            // The outbox validates the response, retries with backoff, and
            // records a durable failure state; marking notified now means
            // "handed to durable delivery", which is a claim we can actually
            // stand behind.
            $outbox = app(\App\Services\Telegram\TelegramOutboxService::class);

            foreach ($events as $event) {
                $enqueuedAny = false;

                foreach ($allowed as $chatId) {
                    try {
                        $outbox->enqueue(
                            businessId:     (string) $business->id,
                            chatId:         (int) $chatId,
                            kind:           'text',
                            payload:        ['text' => "⚠️ *System Event*\n`{$event->event_type}`\n{$event->message}"],
                            idempotencyKey: "system_event:{$event->id}:{$chatId}",
                        );
                        $enqueuedAny = true;
                    } catch (\Throwable $e) {
                        Log::warning('Failed to enqueue alert notification', [
                            'event_id' => $event->id,
                            'error'    => $e->getMessage(),
                        ]);
                    }
                }

                if ($enqueuedAny) {
                    $event->update(['notified' => true]);
                }
            }
        }
    }

    /**
     * Update system health metrics in Redis for monitoring dashboard.
     */
    private function updateHealthMetrics(): void
    {
        try {
            $metrics = [
                'workflows_running'  => Workflow::whereIn('status', [Workflow::STATUS_TASK_EXECUTION, Workflow::STATUS_EXECUTION])->count(),
                'workflows_pending'  => Workflow::where('status', Workflow::STATUS_INTAKE)->count(),
                'workflows_failed_24h' => Workflow::where('status', Workflow::STATUS_FAILED)->where('updated_at', '>=', now()->subDay())->count(),
                'agent_jobs_running' => AgentJob::where('status', 'running')->count(),
                'updated_at'         => now()->toIso8601String(),
            ];

            Cache::put('ops:health_metrics', $metrics, now()->addMinutes(5));
        } catch (\Throwable $e) {
            Log::warning("Health metrics update failed", ['error' => $e->getMessage()]);
        }
    }

    /**
     * Send an alert to the admin Telegram chat, and optionally to the owning
     * tenant's own chat (via their own bot, not the platform default —
     * a BYO-bot tenant's chat id is meaningless to the global bot token).
     */
    private function alertAdmin(string $title, string $body, ?int $userChatId = null, ?string $businessId = null): void
    {
        $adminChatId = (int) config('agents.telegram.admin_chat_id');

        $message = "*{$title}*\n{$body}";

        if ($adminChatId) {
            try {
                $this->telegram->sendMessage($adminChatId, $message);
            } catch (\Throwable $e) {
                Log::error("Failed to alert admin", ['error' => $e->getMessage()]);
            }
        }

        if ($userChatId && $userChatId !== $adminChatId) {
            try {
                $bot = $businessId
                    ? $this->telegram->forBusiness(Business::findOrFail($businessId), $this->credentials)
                    : $this->telegram;
                $bot->sendMessage($userChatId, $message);
            } catch (\Throwable $e) {
                // Silent — user chat may be stale, or business has no bot configured.
            }
        }
    }

    /**
     * Persist a permanently-failed item's payload for 7 days (audit trail /
     * future replay — see the remediation plan's dead-letter recovery work).
     * Write-only: the reader this used to have (`processDeadLetterQueue`)
     * keyed by a 0-9 index while this writes a timestamp-suffixed key, so it
     * could never read back anything it wrote. Notification for these two
     * call sites already happens synchronously via alertAdmin() at the same
     * point, so removing the dead reader lost no owner-visible behavior.
     */
    private function deadLetter(string $entityType, string $entityId, string $error, array $payload): void
    {
        $item = json_encode([
            'entity_type' => $entityType,
            'entity_id'   => $entityId,
            'error'       => $error,
            'payload'     => $payload,
            'at'          => now()->toIso8601String(),
        ]);

        $key = 'ops:dead_letter_queue:' . now()->timestamp;
        Cache::put($key, $item, now()->addDays(7));

        Log::error("Item moved to dead-letter queue", ['type' => $entityType, 'id' => $entityId]);
    }

    /**
     * Emit a system event record.
     */
    private function emitEvent(
        string  $type,
        string  $severity,
        string  $entityType,
        string  $entityId,
        string  $message,
        array   $payload,
        ?int    $chatId = null,
        ?string $businessId = null,
    ): void {
        try {
            SystemEvent::create([
                'event_type'  => $type,
                'severity'    => $severity,
                'source'      => 'supervisor',
                'entity_type' => $entityType,
                'entity_id'   => $entityId,
                'message'     => $message,
                'payload'     => $payload,
                'chat_id'     => $chatId,
                'business_id' => $businessId,
            ]);
        } catch (\Throwable $e) {
            Log::warning("Failed to emit system event", ['error' => $e->getMessage()]);
        }
    }

    /**
     * Return current health status summary.
     */
    public function getHealthStatus(): array
    {
        return Cache::get('ops:health_metrics', [
            'workflows_running'    => 0,
            'workflows_pending'    => 0,
            'workflows_failed_24h' => 0,
            'agent_jobs_running'   => 0,
            'updated_at'           => null,
        ]);
    }
}
