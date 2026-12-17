<?php

namespace App\Jobs;

use App\Models\ContentCalendar;
use App\Models\SystemEvent;
use App\Services\IterationEngineService;
use App\Services\Social\SocialPlatformService;
use App\Services\Social\SocialPublisher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Every-minute scheduler tick.
 *
 * All tenant resolution, idempotency and receipt handling live in
 * SocialPublisher; this job owns only scheduling policy (ordering, per-platform
 * quota short-circuit, retry accounting and operator events).
 */
class DispatchScheduledPosts implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;

    public function __construct()
    {
        $this->onQueue('social');
    }

    /**
     * One tick at a time. A slow platform can keep a tick running past the next minute; a second
     * tick would re-select the same still-scheduled entries and just collide with the first on
     * the per-entry publish lock (a warning event per entry per minute, and rate limit spent on
     * nothing). The overlapping tick is dropped, not queued behind: the next one picks up
     * whatever is still due. The mutex expires after the job timeout (+margin) so a killed
     * worker cannot wedge the scheduler.
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('dispatch-scheduled-posts'))->dontRelease()->expireAfter($this->timeout + 60)];
    }

    public function handle(SocialPublisher $publisher, IterationEngineService $iteration): void
    {
        $entries = ContentCalendar::scheduledNow()->get()
            ->sortBy(function ($e) {
                // Priority: 0=overdue>30min, 1=due within 5min, 2=normal
                if ($e->scheduled_at->lt(now()->subMinutes(30))) return 0;
                if ($e->scheduled_at->lt(now()->addMinutes(5)))  return 1;
                return 2;
            })
            ->values();

        if ($entries->isEmpty()) {
            return;
        }

        Log::info("DispatchScheduledPosts: processing {$entries->count()} entries");

        // Track which platforms are exhausted this run to avoid redundant checks
        $exhaustedPlatforms = [];
        // Rate limits are per connected account (the local limiter key is platform + account, and
        // an account belongs to one client), so one busy client's limit must not hold back
        // another client's posts. Keyed client + platform. A daily QUOTA is platform-wide and
        // stays in $exhaustedPlatforms.
        $rateLimited = [];

        foreach ($entries as $entry) {
            if (isset($exhaustedPlatforms[$entry->platform]) || isset($rateLimited[$entry->business_id . ':' . $entry->platform])) {
                continue;
            }

            // A rate-limited entry waits out the delay it was given instead of being retried
            // (and re-limited) every minute.
            if ($this->isDeferred($entry)) {
                continue;
            }

            try {
                $outcome = $publisher->publishEntry($entry);

                match ($outcome['outcome']) {
                    SocialPublisher::OUTCOME_PUBLISHED,
                    SocialPublisher::OUTCOME_SIMULATED => $this->onPublished($entry, $outcome, $iteration),

                    SocialPublisher::OUTCOME_DUPLICATE => $this->onDuplicate($entry, $outcome),

                    SocialPublisher::OUTCOME_RATE_LIMIT => $this->onRateLimited($entry, $outcome, $rateLimited),

                    SocialPublisher::OUTCOME_QUOTA => $this->onQuotaExceeded($entry, $exhaustedPlatforms),

                    SocialPublisher::OUTCOME_UNVERIFIED => $this->onUnverified($entry, $outcome),

                    SocialPublisher::OUTCOME_NO_ACCOUNT,
                    SocialPublisher::OUTCOME_POLICY_BLOCKED,
                    SocialPublisher::OUTCOME_NOT_PUBLISHABLE,
                    SocialPublisher::OUTCOME_DISABLED => $this->onSkipped($entry, $outcome),

                    // NO_TENANT / FAILED already recorded by the publisher.
                    default => $this->onFailed($entry, $outcome['reason'] ?? 'unknown error'),
                };
            } catch (\Throwable $e) {
                $this->onFailed($entry, $e->getMessage());
                Log::error("DispatchScheduledPosts failed for entry {$entry->id}", ['error' => $e->getMessage()]);
            }
        }
    }

    // ── Outcome handlers ──────────────────────────────────────────

    private function onPublished(ContentCalendar $entry, array $outcome, IterationEngineService $iteration): void
    {
        $result = $outcome['result'] ?? [];

        // Feed IterationEngine with real metrics only
        if ($entry->content_variation_id) {
            $iteration->recordPerformance(
                $entry->content_variation_id,
                $result['impressions'] ?? 0,
                $result['clicks'] ?? 0,
                $result['conversions'] ?? 0,
                ($result['simulated'] ?? false) ? 'simulated' : 'real'
            );
        }

        SystemEvent::emit(
            type:       'social.published',
            message:    sprintf('Scheduled post published: %s → %s', $entry->platform, $entry->title),
            severity:   'info',
            source:     'social',
            entityId:   $entry->id,
            entityType: 'ContentCalendar',
            payload:    ['receipt_id' => $outcome['receipt_id'] ?? null],
        );
    }

    private function onDuplicate(ContentCalendar $entry, array $outcome): void
    {
        SystemEvent::emit(
            type:       'social.duplicate_suppressed',
            message:    "Duplicate publish suppressed for \"{$entry->title}\" ({$entry->platform}) — {$outcome['reason']}",
            severity:   'warning',
            source:     'social',
            entityId:   $entry->id,
            entityType: 'ContentCalendar',
            payload:    ['receipt_id' => $outcome['receipt_id'] ?? null],
        );
    }

    /**
     * The limiter refuses BEFORE any platform call, so nothing was attempted: it must not use up
     * one of the entry's three retries (three limited minutes used to push it past
     * `retry_count < 3`, so it was never selected again and never marked failed — silently
     * stuck). Instead the entry is deferred for the delay the limiter gave, and the rest of
     * THAT CLIENT's entries on that platform wait this tick (same account, same limit).
     */
    private function onRateLimited(ContentCalendar $entry, array $outcome, array &$rateLimited): void
    {
        $delay = (int) (($outcome['retry_after'] ?? 0) ?: SocialPlatformService::backoffSeconds(1));
        $rateLimited[$entry->business_id . ':' . $entry->platform] = true;

        // Merge into the CURRENT metadata under a row lock: the copy this tick loaded can be stale
        // (an approval or policy stamp may have written metadata since), and a whole-column
        // write from it would silently drop that.
        \Illuminate\Support\Facades\DB::transaction(function () use ($entry, $delay) {
            $current = ContentCalendar::withoutGlobalScope(\App\Models\Scopes\BusinessScope::class)
                ->lockForUpdate()->find($entry->id);
            if (! $current) {
                return;
            }

            $meta = $current->metadata ?? [];
            $meta['publish_not_before'] = now()->addSeconds($delay)->toIso8601String();
            $current->update(['last_error' => 'Rate limited — retry in ' . $delay . 's', 'metadata' => $meta]);
        });

        Log::warning("Rate limited for entry {$entry->id}. Deferred {$delay}s.");

        SystemEvent::emit(
            type:       'social.rate_limited',
            message:    "Rate limited [{$entry->platform}] — \"{$entry->title}\" deferred {$delay}s",
            severity:   'warning',
            source:     'social',
            entityId:   $entry->id,
            entityType: 'ContentCalendar',
        );
    }

    private function isDeferred(ContentCalendar $entry): bool
    {
        $until = $entry->metadata['publish_not_before'] ?? null;
        if (! is_string($until) || $until === '') {
            return false;
        }

        // `metadata` is free-form and writable from the API, so this can be garbage. An
        // unreadable value must affect only its own entry (treated as "not deferred"), never
        // abort the tick for everything queued behind it.
        try {
            return \Illuminate\Support\Carbon::parse($until)->isFuture();
        } catch (\Throwable) {
            return false;
        }
    }

    private function onQuotaExceeded(ContentCalendar $entry, array &$exhaustedPlatforms): void
    {
        $exhaustedPlatforms[$entry->platform] = true;
        $entry->update(['last_error' => 'Daily quota exceeded — will retry tomorrow']);

        SystemEvent::emit(
            type:       'social.quota_exceeded',
            message:    "Daily quota exceeded for {$entry->platform} — skipping remaining entries",
            severity:   'warning',
            source:     'social',
            entityId:   $entry->id,
            entityType: 'ContentCalendar',
        );
    }

    /**
     * A previous attempt may or may not have reached the platform. Never retry
     * blindly — park it for ReconcileSocialPublishes / the operator.
     */
    private function onUnverified(ContentCalendar $entry, array $outcome): void
    {
        SystemEvent::emit(
            type:       'social.publish_unverified',
            message:    "Publish state unverified for \"{$entry->title}\" ({$entry->platform}) — {$outcome['reason']}. "
                        . 'Held for reconciliation to avoid a duplicate post.',
            severity:   'error',
            source:     'social',
            entityId:   $entry->id,
            entityType: 'ContentCalendar',
            payload:    ['receipt_id' => $outcome['receipt_id'] ?? null],
        );
    }

    private function onSkipped(ContentCalendar $entry, array $outcome): void
    {
        $reason = $outcome['reason'] ?? 'skipped';
        Log::info("DispatchScheduledPosts: skipping entry {$entry->id} — {$reason}");

        SystemEvent::emit(
            type:       'social.publish_skipped',
            message:    "Scheduled post skipped: {$entry->platform} → {$entry->title} [{$reason}]",
            severity:   'info',
            source:     'social',
            entityId:   $entry->id,
            entityType: 'ContentCalendar',
        );
    }

    private function onFailed(ContentCalendar $entry, string $error): void
    {
        $entry->increment('retry_count');
        $entry->update(['last_error' => $error]);

        if ($entry->retry_count >= 3) {
            $entry->update(['status' => 'failed']);
            SystemEvent::emit(
                type:       'social.publish_failed',
                message:    "Scheduled post failed after 3 retries: {$entry->title} — {$error}",
                severity:   'error',
                source:     'social',
                entityId:   $entry->id,
                entityType: 'ContentCalendar',
            );

            return;
        }

        SystemEvent::emit(
            type:       'social.publish_retry',
            message:    "Scheduled post retry {$entry->retry_count}/3: {$entry->title} — {$error}",
            severity:   'warning',
            source:     'social',
            entityId:   $entry->id,
            entityType: 'ContentCalendar',
        );
    }
}
