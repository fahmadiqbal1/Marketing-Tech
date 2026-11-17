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

    public function handle(SocialPublisher $publisher, IterationEngineService $iteration): void
    {
        $entries = ContentCalendar::scheduledNow()->get()
            ->sortBy(function ($e) {
                // Priority: 0=overdue>30min, 1=due within 5min, 2=normal
                if ($e->scheduled_at->lt(now()->subMinutes(30))) {
                    return 0;
                }
                if ($e->scheduled_at->lt(now()->addMinutes(5))) {
                    return 1;
                }

                return 2;
            })
            ->values();

        if ($entries->isEmpty()) {
            return;
        }

        Log::info("DispatchScheduledPosts: processing {$entries->count()} entries");

        // Track which platforms are exhausted this run to avoid redundant checks
        $exhaustedPlatforms = [];

        foreach ($entries as $entry) {
            if (isset($exhaustedPlatforms[$entry->platform])) {
                continue;
            }

            try {
                $outcome = $publisher->publishEntry($entry);

                match ($outcome['outcome']) {
                    SocialPublisher::OUTCOME_PUBLISHED,
                    SocialPublisher::OUTCOME_SIMULATED => $this->onPublished($entry, $outcome, $iteration),

                    SocialPublisher::OUTCOME_DUPLICATE => $this->onDuplicate($entry, $outcome),

                    SocialPublisher::OUTCOME_RATE_LIMIT => $this->onRateLimited($entry, $outcome),

                    SocialPublisher::OUTCOME_QUOTA => $this->onQuotaExceeded($entry, $exhaustedPlatforms),

                    SocialPublisher::OUTCOME_UNVERIFIED => $this->onUnverified($entry, $outcome),

                    SocialPublisher::OUTCOME_NO_ACCOUNT,
                    SocialPublisher::OUTCOME_POLICY_BLOCKED,
                    SocialPublisher::OUTCOME_NOT_APPROVED,
                    SocialPublisher::OUTCOME_COMPLIANCE_BLOCKED,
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
        $simulated = $outcome['outcome'] === SocialPublisher::OUTCOME_SIMULATED;

        // Feed IterationEngine with real metrics only
        if ($entry->content_variation_id) {
            $iteration->recordPerformance(
                $entry->content_variation_id,
                $result['impressions'] ?? 0,
                $result['clicks'] ?? 0,
                $result['conversions'] ?? 0,
                $simulated ? 'simulated' : 'real'
            );
        }

        // Type + message must say "simulated" honestly — this event's text
        // surfaces verbatim on the dashboard "recent events" widget and the
        // System Events page (DashboardStatsService), so "published" here
        // when SOCIAL_DRY_RUN produced no live post would be indistinguishable
        // from a real publish to anyone reading the feed. [Gate 6, G6-3]
        SystemEvent::emit(
            type: $simulated ? 'social.simulated' : 'social.published',
            message: $simulated
                ? sprintf('Scheduled post SIMULATED (dry run, not actually posted): %s → %s', $entry->platform, $entry->title)
                : sprintf('Scheduled post published: %s → %s', $entry->platform, $entry->title),
            severity: 'info',
            source: 'social',
            entityId: $entry->id,
            entityType: 'ContentCalendar',
            businessId: $entry->business_id,
            payload: ['receipt_id' => $outcome['receipt_id'] ?? null],
        );
    }

    private function onDuplicate(ContentCalendar $entry, array $outcome): void
    {
        SystemEvent::emit(
            type: 'social.duplicate_suppressed',
            message: "Duplicate publish suppressed for \"{$entry->title}\" ({$entry->platform}) — {$outcome['reason']}",
            severity: 'warning',
            source: 'social',
            entityId: $entry->id,
            entityType: 'ContentCalendar',
            businessId: $entry->business_id,
            payload: ['receipt_id' => $outcome['receipt_id'] ?? null],
        );
    }

    private function onRateLimited(ContentCalendar $entry, array $outcome): void
    {
        $delay = $outcome['retry_after'] ?: SocialPlatformService::backoffSeconds($entry->retry_count + 1);
        // A pre-call platform throttle is not a failed publish attempt. Move
        // the due time forward so the every-minute scheduler honours the
        // Retry-After value instead of burning all three retries while the
        // same throttle is still active.
        $entry->update([
            'scheduled_at' => now()->addSeconds(max(1, (int) $delay)),
            'last_error' => 'Rate limited — retry after '.$delay.'s',
        ]);

        Log::warning("Rate limited for entry {$entry->id}. Retry in {$delay}s.");

        SystemEvent::emit(
            type: 'social.rate_limited',
            message: "Rate limited [{$entry->platform}] — \"{$entry->title}\" rescheduled after {$delay}s",
            severity: 'warning',
            source: 'social',
            entityId: $entry->id,
            entityType: 'ContentCalendar',
            businessId: $entry->business_id,
        );
    }

    private function onQuotaExceeded(ContentCalendar $entry, array &$exhaustedPlatforms): void
    {
        $exhaustedPlatforms[$entry->platform] = true;
        $entry->update([
            'scheduled_at' => now()->addDay()->startOfDay()->addMinutes(5),
            'last_error' => 'Daily quota exceeded — retry scheduled after quota reset',
        ]);

        SystemEvent::emit(
            type: 'social.quota_exceeded',
            message: "Daily quota exceeded for {$entry->platform} — skipping remaining entries",
            severity: 'warning',
            source: 'social',
            entityId: $entry->id,
            entityType: 'ContentCalendar',
            businessId: $entry->business_id,
        );
    }

    /**
     * A previous attempt may or may not have reached the platform. Never retry
     * blindly — park it for ReconcileSocialPublishes / the operator.
     */
    private function onUnverified(ContentCalendar $entry, array $outcome): void
    {
        SystemEvent::emit(
            type: 'social.publish_unverified',
            message: "Publish state unverified for \"{$entry->title}\" ({$entry->platform}) — {$outcome['reason']}. "
                        .'Held for reconciliation to avoid a duplicate post.',
            severity: 'error',
            source: 'social',
            entityId: $entry->id,
            entityType: 'ContentCalendar',
            businessId: $entry->business_id,
            payload: ['receipt_id' => $outcome['receipt_id'] ?? null],
        );
    }

    private function onSkipped(ContentCalendar $entry, array $outcome): void
    {
        $reason = $outcome['reason'] ?? 'skipped';
        Log::info("DispatchScheduledPosts: skipping entry {$entry->id} — {$reason}");

        SystemEvent::emit(
            type: 'social.publish_skipped',
            message: "Scheduled post skipped: {$entry->platform} → {$entry->title} [{$reason}]",
            severity: 'info',
            source: 'social',
            entityId: $entry->id,
            entityType: 'ContentCalendar',
            businessId: $entry->business_id,
        );
    }

    private function onFailed(ContentCalendar $entry, string $error): void
    {
        $entry->increment('retry_count');
        $entry->update(['last_error' => $error]);

        if ($entry->retry_count >= 3) {
            $entry->update(['status' => 'failed']);
            SystemEvent::emit(
                type: 'social.publish_failed',
                message: "Scheduled post failed after 3 retries: {$entry->title} — {$error}",
                severity: 'error',
                source: 'social',
                entityId: $entry->id,
                entityType: 'ContentCalendar',
                businessId: $entry->business_id,
            );

            return;
        }

        SystemEvent::emit(
            type: 'social.publish_retry',
            message: "Scheduled post retry {$entry->retry_count}/3: {$entry->title} — {$error}",
            severity: 'warning',
            source: 'social',
            entityId: $entry->id,
            entityType: 'ContentCalendar',
            businessId: $entry->business_id,
        );
    }
}
