<?php
namespace App\Models;
use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\SoftDeletes;
class ContentItem extends Model {
    use HasUuids, SoftDeletes;
    protected $fillable = [
        'business_id',
        'title', 'body', 'type', 'platform', 'status', 'tags',
        'scheduled_at', 'word_count', 'agent_run_id',
        'char_count', 'seo_analysis', 'performance_metrics',
        'published_at', 'agent_job_id',
    ];
    protected $casts = [
        'tags'                => 'array',
        'scheduled_at'        => 'datetime',
        'published_at'        => 'datetime',
        'seo_analysis'        => 'array',
        'performance_metrics' => 'array',
        'char_count'          => 'integer',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new BusinessScope());
    }
}
