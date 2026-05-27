<?php

namespace App\Models;

use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Photo / video / audio the business owner has shared (typically via Telegram).
 * After ingestion, ai_description holds a Claude Vision narrative and
 * extracted_facts holds a structured classification (team photo? interior?
 * service demo?). Content jobs query by tag or linked_dimension to pull
 * relevant assets into post visuals.
 */
class BusinessMediaAsset extends Model
{
    use HasUuids;

    protected $fillable = [
        'business_id', 'storage_key', 'media_type', 'source',
        'owner_caption', 'ai_description', 'extracted_facts', 'tags',
        'linked_dimension', 'linked_question_id',
        'file_size_bytes', 'metadata',
    ];

    protected $casts = [
        'extracted_facts'  => 'array',
        'tags'             => 'array',
        'metadata'         => 'array',
        'file_size_bytes'  => 'integer',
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

    public function question(): BelongsTo
    {
        return $this->belongsTo(BusinessQuestion::class, 'linked_question_id');
    }
}
