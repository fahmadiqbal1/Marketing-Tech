<?php

namespace App\Models;

use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DecisionRecord extends Model
{
    use HasUuids;

    protected $table = 'decision_journal';

    public const SUBJECT_CAMPAIGN   = 'campaign';
    public const SUBJECT_CONTENT    = 'content';
    public const SUBJECT_PUBLISH    = 'publish';
    public const SUBJECT_AUTONOMY   = 'autonomy';
    public const SUBJECT_EXPERIMENT = 'experiment';

    public const BY_AGENT    = 'agent';
    public const BY_OPERATOR = 'operator';
    public const BY_POLICY   = 'policy';
    public const BY_SYSTEM   = 'system';

    protected $fillable = [
        'business_id', 'subject_type', 'subject_id',
        'goal', 'evidence', 'options', 'decision',
        'decided_by', 'decided_by_ref',
        'policy', 'approval', 'result', 'lesson', 'reviewed_at',
        'occurred_at',
    ];

    protected $casts = [
        'evidence'    => 'array',
        'options'     => 'array',
        'policy'      => 'array',
        'approval'    => 'array',
        'result'      => 'array',
        'occurred_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new BusinessScope());
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /** A decision whose outcome is still unknown. */
    public function isOpen(): bool
    {
        return $this->result === null;
    }

    public function scopeOpen($query)
    {
        return $query->whereNull('result');
    }

    public function scopeForSubject($query, string $type, ?string $id = null)
    {
        return $query->where('subject_type', $type)
            ->when($id, fn ($q) => $q->where('subject_id', $id));
    }
}
