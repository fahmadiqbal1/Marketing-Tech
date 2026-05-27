<?php

namespace App\Models;

use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Rich per-business profile used by content agents to write tenant-specific
 * material. Each JSON dimension is a structured slice (services, team, brand
 * voice, etc). overall_confidence is a weighted average — the orchestrator
 * keeps asking questions until it climbs to 90%+.
 *
 * Tenant isolation: BusinessScope global scope + FK to businesses.
 * One row per business.
 */
class BusinessProfile extends Model
{
    use HasUuids;

    protected $fillable = [
        'business_id',
        'identity', 'services', 'team', 'brand_voice', 'visual_identity',
        'target_audience', 'location_hours', 'competitors', 'compliance',
        'content_inspiration',
        'confidence_by_dimension', 'overall_confidence',
        'last_assessed_at', 'assessment_metadata',
    ];

    protected $casts = [
        'identity'                => 'array',
        'services'                => 'array',
        'team'                    => 'array',
        'brand_voice'             => 'array',
        'visual_identity'         => 'array',
        'target_audience'         => 'array',
        'location_hours'          => 'array',
        'competitors'             => 'array',
        'compliance'              => 'array',
        'content_inspiration'     => 'array',
        'confidence_by_dimension' => 'array',
        'assessment_metadata'     => 'array',
        'overall_confidence'      => 'integer',
        'last_assessed_at'        => 'datetime',
    ];

    /** Dimensions and their weight (sum = 100) — drives overall_confidence calc. */
    public const DIMENSION_WEIGHTS = [
        'identity'            => 10,
        'services'            => 15,
        'team'                => 10,
        'brand_voice'         => 15,
        'visual_identity'     => 10,
        'target_audience'     => 10,
        'location_hours'      => 10,
        'competitors'         => 5,
        'compliance'          => 10,
        'content_inspiration' => 5,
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

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function questions(): HasMany
    {
        return $this->hasMany(BusinessQuestion::class, 'business_id', 'business_id');
    }

    public function mediaAssets(): HasMany
    {
        return $this->hasMany(BusinessMediaAsset::class, 'business_id', 'business_id');
    }

    /**
     * Recompute overall_confidence from per-dimension scores using the weight table.
     * Persists the new value. Returns the new score.
     */
    public function recomputeOverallConfidence(): int
    {
        $scores = (array) $this->confidence_by_dimension;
        $sum    = 0;
        $weight = 0;
        foreach (self::DIMENSION_WEIGHTS as $dim => $w) {
            $sum    += ($scores[$dim] ?? 0) * $w;
            $weight += $w;
        }
        $score = $weight > 0 ? (int) round($sum / $weight) : 0;
        $this->overall_confidence = max(0, min(100, $score));
        $this->saveQuietly();
        return $this->overall_confidence;
    }
}
