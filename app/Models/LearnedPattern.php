<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LearnedPattern extends Model
{
    use HasUuids;

    protected $fillable = [
        'business_id', 'agent_type', 'pattern_type',
        'claim', 'claim_hash', 'evidence', 'confidence',
        'expires_at', 'superseded_at',
    ];

    protected $casts = [
        'evidence'      => 'array',
        'confidence'    => 'float',
        'expires_at'    => 'datetime',
        'superseded_at' => 'datetime',
    ];

    // NOTE: deliberately NOT BusinessScope'd. Retrieval is always explicit —
    // "this tenant's patterns plus platform-wide ones" — and a silent global
    // scope would make that intent invisible at the call site. See
    // PatternDistiller::activeFor().

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function isActive(): bool
    {
        return $this->superseded_at === null && $this->expires_at->isFuture();
    }

    public function scopeActive($query)
    {
        return $query->whereNull('superseded_at')->where('expires_at', '>', now());
    }

    /**
     * This tenant's own patterns plus platform-wide ones — never another
     * client's. Learning from client A and teaching it to client B was the leak
     * this replaces.
     */
    public function scopeForTenant($query, ?string $businessId)
    {
        return $query->where(function ($q) use ($businessId) {
            $q->whereNull('business_id');

            if ($businessId) {
                $q->orWhere('business_id', $businessId);
            }
        });
    }

    /** One line, with its evidence, for injection into a prompt. */
    public function toPromptLine(): string
    {
        $n      = (int) ($this->evidence['sample_size'] ?? 0);
        $effect = $this->evidence['effect'] ?? null;

        $support = $n > 0
            ? sprintf(' [n=%d%s, confidence %d%%]', $n, $effect ? ", {$effect}" : '', (int) round($this->confidence * 100))
            : '';

        return "- {$this->claim}{$support}";
    }
}
