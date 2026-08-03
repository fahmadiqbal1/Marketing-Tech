<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class Artifact extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = [
        'business_id',
        'workflow_id', 'agent_run_id', 'agent_job_id', 'parent_artifact_id',
        // `kind` is the governed ArtifactKind; `type` is the legacy free-text
        // column, kept in sync by ArtifactWriter for backwards compatibility.
        'kind', 'payload', 'schema_version',
        'type', 'name', 'content',
        'storage_key', 'storage_bucket', 'mime_type', 'file_size_bytes',
        'metadata', 'approved', 'approved_at', 'approved_by',
        'version', 'is_final',
    ];

    protected $casts = [
        'metadata'    => 'array',
        'payload'     => 'array',
        'approved'    => 'boolean',
        'is_final'    => 'boolean',
        'approved_at' => 'datetime',
        'file_size_bytes' => 'integer',
    ];

    public function workflow(): BelongsTo
    {
        return $this->belongsTo(Workflow::class);
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function agentJob(): BelongsTo
    {
        return $this->belongsTo(AgentJob::class, 'agent_job_id');
    }

    public function artifactKind(): ?\App\Artifacts\ArtifactKind
    {
        return $this->kind ? \App\Artifacts\ArtifactKind::tryFrom($this->kind) : null;
    }

    public function scopeOfKind($query, \App\Artifacts\ArtifactKind $kind)
    {
        return $query->where('kind', $kind->value);
    }

    public function agentRun(): BelongsTo
    {
        return $this->belongsTo(AgentRun::class);
    }

    public function children(): HasMany
    {
        return $this->hasMany(Artifact::class, 'parent_artifact_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Artifact::class, 'parent_artifact_id');
    }

    public function getTemporaryUrlAttribute(): ?string
    {
        if (! $this->storage_key) {
            return null;
        }
        try {
            return Storage::disk('minio')->temporaryUrl($this->storage_key, now()->addHours(2));
        } catch (\Throwable) {
            return null;
        }
    }
}
