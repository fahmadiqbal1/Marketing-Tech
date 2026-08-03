<?php

namespace App\Workflows;

use App\Models\AgentJob;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Str;

/**
 * Immutable execution identity for one unit of work.
 *
 * The audit's P0 finding was that tenant identity leaked out of the workflow
 * paths: Workflow had no business_id, WorkflowDispatcher took none, the DAG
 * created AgentJobs without one. Anything downstream — memory retrieval, tool
 * calls, artifacts, publishing — then ran with "whatever the query returns",
 * which across multiple clients is a correctness bug, not a nicety.
 *
 * Every dispatch path now builds an envelope and every record created along the
 * way is stamped from it. Serialisable so it can ride inside queue payloads and
 * `metadata` columns without a schema change per consumer.
 */
final class ExecutionEnvelope implements Arrayable
{
    public function __construct(
        public readonly ?string $businessId = null,
        /** Telegram user id (bigint) — NOT the application user's UUID. */
        public readonly ?int    $userId = null,
        public readonly ?int    $chatId = null,
        public readonly ?string $campaignId = null,
        public readonly ?string $workflowId = null,
        public readonly ?string $taskId = null,
        public readonly ?string $goal = null,
        public readonly ?string $traceId = null,
    ) {}

    // ── Constructors ──────────────────────────────────────────────

    public static function fromWorkflow(Workflow $workflow, ?WorkflowTask $task = null): self
    {
        return new self(
            businessId: $workflow->business_id,
            userId:     $workflow->user_id,
            chatId:     $workflow->chat_id,
            campaignId: $workflow->input_payload['campaign_id'] ?? null,
            workflowId: $workflow->id,
            taskId:     $task?->id,
            goal:       $workflow->input_payload['instruction'] ?? $workflow->name,
            traceId:    $workflow->metadata['trace_id'] ?? $workflow->id,
        );
    }

    public static function fromAgentJob(AgentJob $job): self
    {
        return new self(
            businessId: $job->business_id,
            userId:     $job->user_id,
            chatId:     $job->chat_id,
            campaignId: $job->campaign_id,
            workflowId: $job->workflow_id,
            taskId:     $job->metadata['workflow_task_id'] ?? null,
            goal:       $job->instruction,
            traceId:    $job->metadata['trace_id'] ?? $job->id,
        );
    }

    public static function fromArray(array $data): self
    {
        return new self(
            businessId: $data['business_id'] ?? null,
            userId:     isset($data['user_id']) ? (int) $data['user_id'] : null,
            chatId:     isset($data['chat_id']) ? (int) $data['chat_id'] : null,
            campaignId: $data['campaign_id'] ?? null,
            workflowId: $data['workflow_id'] ?? null,
            taskId:     $data['task_id'] ?? null,
            goal:       $data['goal'] ?? null,
            traceId:    $data['trace_id'] ?? null,
        );
    }

    // ── Derivation ────────────────────────────────────────────────

    public function withTask(?WorkflowTask $task): self
    {
        return new self(
            businessId: $this->businessId,
            userId:     $this->userId,
            chatId:     $this->chatId,
            campaignId: $this->campaignId,
            workflowId: $this->workflowId,
            taskId:     $task?->id,
            goal:       $this->goal,
            traceId:    $this->traceId,
        );
    }

    public function withBusinessId(?string $businessId): self
    {
        return new self(
            businessId: $businessId,
            userId:     $this->userId,
            chatId:     $this->chatId,
            campaignId: $this->campaignId,
            workflowId: $this->workflowId,
            taskId:     $this->taskId,
            goal:       $this->goal,
            traceId:    $this->traceId,
        );
    }

    // ── Guarantees ────────────────────────────────────────────────

    public function hasTenant(): bool
    {
        return ! empty($this->businessId);
    }

    /**
     * Assert a tenant is present before doing anything client-visible.
     * Publishing, spending or writing on behalf of "no client" is never correct.
     */
    public function requireTenant(string $operation): string
    {
        if (empty($this->businessId)) {
            throw new \DomainException(
                "{$operation} requires a tenant (business_id) on the execution envelope. "
                . 'Queue and console contexts have no authenticated user, so the caller must '
                . 'carry business_id explicitly from the originating workflow or agent job.'
            );
        }

        return $this->businessId;
    }

    /**
     * Deterministic idempotency key for an external action.
     *
     * Same envelope + same operation + same discriminators == same key, so a
     * retried queue job claims the receipt that already exists instead of
     * performing the action twice.
     */
    public function idempotencyKey(string $operation, array $parts = []): string
    {
        $material = implode('|', array_filter([
            $operation,
            $this->businessId ?? 'no-tenant',
            $this->workflowId,
            $this->taskId,
            ...array_map(static fn ($p) => (string) $p, $parts),
        ], static fn ($v) => $v !== null && $v !== ''));

        return $operation . ':' . hash('sha256', $material);
    }

    public function traceId(): string
    {
        return $this->traceId ?? (string) Str::uuid();
    }

    // ── Serialisation ─────────────────────────────────────────────

    public function toArray(): array
    {
        return array_filter([
            'business_id' => $this->businessId,
            'user_id'     => $this->userId,
            'chat_id'     => $this->chatId,
            'campaign_id' => $this->campaignId,
            'workflow_id' => $this->workflowId,
            'task_id'     => $this->taskId,
            'goal'        => $this->goal,
            'trace_id'    => $this->traceId,
        ], static fn ($v) => $v !== null);
    }
}
