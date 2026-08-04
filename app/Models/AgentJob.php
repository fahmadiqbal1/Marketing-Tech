<?php

namespace App\Models;

use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AgentJob extends Model
{
    use HasUuids;

    protected $fillable = [
        'business_id',
        'workflow_id', 'campaign_id', 'agent_type', 'agent_class', 'task_type', 'ai_provider', 'model',
        'instruction', 'short_description', 'status',
        'result', 'error_message', 'steps_taken', 'total_tokens', 'last_tool', 'metadata',
        // chat_id / user_id are TELEGRAM ids (bigint). actor_user_id is the
        // authenticated application user (uuid) — never mix the two.
        'chat_id', 'user_id', 'actor_user_id', 'started_at', 'completed_at',
        // What this run ran with (model, prompt hash, tools, schema versions).
        'run_manifest',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new BusinessScope());
        static::creating(function (self $model) {
            if (auth()->check() && auth()->user()->business_id) {
                $model->business_id ??= auth()->user()->business_id;
            }
        });
    }

    protected $casts = [
        'metadata'     => 'array',
        'run_manifest' => 'array',
        'started_at'   => 'datetime',
        'completed_at' => 'datetime',
        'total_tokens' => 'integer',
        'steps_taken'  => 'integer',
    ];

    public function business(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function agentSteps(): HasMany
    {
        return $this->hasMany(AgentStep::class, 'agent_job_id')->orderBy('step_number');
    }

    public function contentVariations(): HasMany
    {
        return $this->hasMany(ContentVariation::class, 'agent_job_id');
    }

    public function generatedOutputs(): HasMany
    {
        return $this->hasMany(GeneratedOutput::class, 'agent_job_id');
    }
}
