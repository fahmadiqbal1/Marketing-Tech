<?php

namespace App\Models;

use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ContentCalendar extends Model
{
    use HasUuids, SoftDeletes;

    protected $table = 'content_calendar';

    protected static function booted(): void
    {
        static::addGlobalScope(new BusinessScope());
        static::creating(function (self $model) {
            if (auth()->check() && auth()->user()->business_id) {
                $model->business_id ??= auth()->user()->business_id;
            }
        });

        // ── Empty-draft guard ────────────────────────────────────────────────
        // Registered AFTER the auth-fill closure above so business_id is already
        // resolved by the time we check it. This is the permanent backstop for
        // the "empty draft tasks" bug: ProcessTrends created 363 ownerless rows
        // with draft_content=null and business_id=null that sat in the calendar
        // forever. Fail loud instead of silently producing orphans.
        static::creating(function (self $model) {
            // 1) Every calendar entry MUST belong to a tenant. Queue/console
            //    contexts have no auth, so callers there must set business_id
            //    explicitly (e.g. from the AgentJob's business_id).
            if (empty($model->business_id)) {
                throw new \DomainException(
                    'ContentCalendar requires a business_id. In a queue or console context '
                    . 'there is no authenticated user, so set business_id explicitly (e.g. from '
                    . 'the AgentJob). Orphaned calendar entries (business_id=null) are not permitted.'
                );
            }

            // 2) A draft with no content will never publish and never enrich
            //    unless it is explicitly awaiting enrichment. Callers that
            //    intentionally create an empty-then-enrich row MUST set
            //    metadata['pending_enrichment']=true (EnrichCalendarEntryJob
            //    then fills draft_content from the title). Everything else must
            //    ship real content at creation time.
            if ($model->status === 'draft' && trim((string) $model->draft_content) === '') {
                $pendingEnrichment = (bool) (($model->metadata['pending_enrichment'] ?? false));
                if (! $pendingEnrichment) {
                    throw new \DomainException(
                        'ContentCalendar draft has empty draft_content. Provide real content, or '
                        . "set metadata['pending_enrichment']=true if an enrichment job will populate "
                        . 'it from the title.'
                    );
                }
            }
        });

        // Push an approval card to Telegram when an entry enters 'pending'.
        // Skip when draft_content is still empty — the enrichment job will
        // populate it and re-trigger this hook with the real content.
        // No-op if the business has no allowed chat ids configured.
        static::saved(function (self $model) {
            $changed = $model->wasChanged('moderation_status') || $model->wasRecentlyCreated;
            $hasContent = ! empty(trim((string) $model->draft_content));
            if ($changed && $model->moderation_status === 'pending' && $hasContent) {
                \App\Jobs\SendCalendarApprovalCardJob::dispatch($model->id);
            }
        });
    }

    protected $fillable = [
        'business_id',
        'title', 'platform', 'content_type', 'draft_content',
        'status', 'moderation_status', 'moderation_notes',
        'scheduled_at', 'published_at',
        'agent_job_id', 'content_variation_id', 'campaign_id', 'external_post_id',
        'hashtags', 'metadata',
        'retry_count', 'last_error',
    ];

    protected $casts = [
        'hashtags'      => 'array',
        'metadata'      => 'array',
        'scheduled_at'  => 'datetime',
        'published_at'  => 'datetime',
        'retry_count'   => 'integer',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function agentJob(): BelongsTo
    {
        return $this->belongsTo(AgentJob::class, 'agent_job_id');
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class, 'campaign_id');
    }

    public function scopeScheduledNow($query)
    {
        return $query->where('status', 'scheduled')
            ->whereIn('moderation_status', ['approved', 'auto_approved'])
            ->where('scheduled_at', '<=', now())
            ->where('retry_count', '<', 3);
    }

    public function scopeForPlatform($query, string $platform)
    {
        return $query->where('platform', $platform);
    }
}
