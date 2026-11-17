<?php

namespace App\Models;

use App\Jobs\RunAgentJob;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkflowTask extends Model
{
    use HasUuids;

    protected $attributes = [
        'attempt_number' => 0,
        'workflow_attempt' => 1,
    ];

    protected $fillable = [
        'business_id',
        'workflow_id',
        'name',
        'type',              // agent_run | skill_exec | media_process
        'status',
        'sequence',
        'agent_type',
        'skill_name',
        'input',
        'output',
        'metadata',
        'error_message',
        'retry_count',
        'attempt_number',
        'workflow_attempt',
        'max_retries',
        'timeout_seconds',
        'depends_on_task_id',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'input' => 'array',
        'output' => 'array',
        'metadata' => 'array',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function workflow(): BelongsTo
    {
        return $this->belongsTo(Workflow::class);
    }

    public function dependency(): ?WorkflowTask
    {
        return $this->depends_on_task_id
            ? self::find($this->depends_on_task_id)
            : null;
    }

    /**
     * How long this task may run before the reaper may declare it timed out.
     *
     * For `agent_run` this is FLOORED to RunAgentJob's own wall-clock budget
     * plus a settle margin. The configured/planner-supplied value defaulted
     * to 300s while RunAgentJob::$timeout is 600s, so a still-healthy agent
     * was reaped and retried at the 300s mark while the original run kept
     * going for up to another 300s — burning a second set of tokens and
     * firing a second set of tool side effects (including non-idempotent
     * ones). attempt_number fencing correctly discards the superseded
     * CALLBACK, but nothing stops the superseded RUN itself; the only real
     * fix is to not reap a task whose agent could still legitimately be
     * working. Found via adversarial audit, 2026-08-20.
     *
     * Applied at read time rather than by migrating stored values so it also
     * covers rows already in the database and any future planner that emits
     * a too-small timeout.
     */
    public function effectiveTimeoutSeconds(): int
    {
        $configured = (int) ($this->timeout_seconds ?: 300);

        if ($this->type === 'agent_run') {
            return max($configured, RunAgentJob::MAX_RUNTIME_SECONDS + self::REAP_MARGIN_SECONDS);
        }

        return $configured;
    }

    /** Grace period after an agent's own timeout before the task is reapable. */
    public const REAP_MARGIN_SECONDS = 60;
}
