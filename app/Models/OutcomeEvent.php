<?php

namespace App\Models;

use App\Models\Scopes\BusinessScope;
use App\Outcomes\AttributionModel;
use App\Outcomes\OutcomeStage;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OutcomeEvent extends Model
{
    use HasUuids;

    protected $fillable = [
        'business_id', 'stage',
        'campaign_id', 'content_calendar_id', 'content_variation_id',
        'platform', 'external_post_id',
        'quantity', 'value_usd',
        'attribution_model', 'confidence',
        'source', 'source_ref',
        'occurred_at', 'metadata', 'dedupe_key',
    ];

    protected $casts = [
        'metadata'    => 'array',
        'quantity'    => 'integer',
        'value_usd'   => 'decimal:2',
        'confidence'  => 'float',
        'occurred_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new BusinessScope());
    }

    public function outcomeStage(): ?OutcomeStage
    {
        return OutcomeStage::tryFrom($this->stage);
    }

    public function attribution(): AttributionModel
    {
        return AttributionModel::tryFrom($this->attribution_model) ?? AttributionModel::None;
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function scopeStage($query, OutcomeStage $stage)
    {
        return $query->where('stage', $stage->value);
    }

    public function scopeBetween($query, $from, $to)
    {
        return $query->whereBetween('occurred_at', [$from, $to]);
    }

    /** Only events whose attribution is good enough to credit a campaign. */
    public function scopeAttributable($query, float $minConfidence = 0.5)
    {
        return $query->where('attribution_model', '!=', AttributionModel::None->value)
            ->where('confidence', '>=', $minConfidence);
    }
}
