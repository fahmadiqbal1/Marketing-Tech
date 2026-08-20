<?php

namespace App\Jobs;

use App\Models\ContentCalendar;
use App\Models\ExecutionReceipt;
use App\Models\Scopes\BusinessScope;
use App\Models\SocialAccount;
use App\Models\SystemEvent;
use App\Services\Social\SocialPlatformService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Compares local publish state with platform truth for every attempt that ended
 * ambiguously (receipt stuck in_flight, or failed after the API call may have
 * landed).
 *
 * Without this, SocialPublisher's safe-by-default behaviour — refuse to retry
 * an unverified publish — would strand posts forever. With it:
 *
 *   found on platform     → settle the receipt, mark the entry published
 *   not found (and aged)  → release the key so the normal retry path resumes
 */
class ReconcileSocialPublishes implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 300;

    /** Give an in-flight attempt this long to settle itself before we judge it. */
    private const STALE_AFTER_MINUTES = 10;

    public function __construct()
    {
        $this->onQueue('social');
    }

    public function handle(SocialPlatformService $social): void
    {
        $unsettled = ExecutionReceipt::where('kind', ExecutionReceipt::KIND_SOCIAL_PUBLISH)
            ->whereIn('status', [ExecutionReceipt::STATUS_IN_FLIGHT, ExecutionReceipt::STATUS_FAILED])
            ->where('updated_at', '<', now()->subMinutes(self::STALE_AFTER_MINUTES))
            ->orderBy('created_at')
            ->limit(50)
            ->get();

        if ($unsettled->isEmpty()) {
            return;
        }

        Log::info("ReconcileSocialPublishes: checking {$unsettled->count()} unsettled receipt(s)");

        foreach ($unsettled as $receipt) {
            try {
                $this->reconcile($receipt, $social);
            } catch (\Throwable $e) {
                Log::warning('ReconcileSocialPublishes: check failed', [
                    'receipt_id' => $receipt->id,
                    'error'      => $e->getMessage(),
                ]);
            }
        }
    }

    private function reconcile(ExecutionReceipt $receipt, SocialPlatformService $social): void
    {
        $entry = ContentCalendar::withoutGlobalScope(BusinessScope::class)
            ->find($receipt->subject_id);

        $account = $receipt->account_id
            ? SocialAccount::withoutGlobalScope(BusinessScope::class)->find($receipt->account_id)
            : null;

        if (! $entry || ! $account) {
            $receipt->fail('Subject or account no longer exists; releasing claim.', releaseKey: true);

            return;
        }

        $match = $this->findOnPlatform($social, $account, $entry);

        if ($match !== null) {
            $receipt->succeed($match['id'] ?? null, $match['url'] ?? null, $match);

            $meta = $entry->metadata ?? [];
            unset($meta['needs_reconciliation']);

            $entry->update([
                'status'           => 'published',
                'published_at'     => $entry->published_at ?? now(),
                'external_post_id' => $match['id'] ?? $entry->external_post_id,
                'last_error'       => null,
                'metadata'         => $meta,
            ]);

            SystemEvent::emit(
                type:       'social.reconciled_published',
                message:    "Reconciliation found \"{$entry->title}\" live on {$entry->platform} — marked published, no duplicate sent.",
                severity:   'info',
                source:     'social',
                entityId:   $entry->id,
                entityType: 'ContentCalendar',
                payload:    ['receipt_id' => $receipt->id],
            );

            return;
        }

        // Not on the platform → the attempt genuinely did not land. Release the
        // idempotency key so DispatchScheduledPosts can try again cleanly —
        // AND restore status='scheduled' (SocialPublisher::releaseForRetry()),
        // or the row can never match scopeScheduledNow() again and stays
        // stuck at 'publishing' forever despite this "retry" decision. Found
        // live via adversarial audit, 2026-08-20.
        $receipt->fail('Reconciliation: post not found on platform; releasing claim for retry.', releaseKey: true);
        app(\App\Services\Social\SocialPublisher::class)->releaseForRetry(
            $entry, 'Reconciliation: post not found on platform; releasing claim for retry.'
        );

        $meta = $entry->metadata ?? [];
        unset($meta['needs_reconciliation']);
        $entry->update(['metadata' => $meta]);

        SystemEvent::emit(
            type:       'social.reconciled_retry',
            message:    "Reconciliation: \"{$entry->title}\" was not published to {$entry->platform}; re-queued for retry.",
            severity:   'warning',
            source:     'social',
            entityId:   $entry->id,
            entityType: 'ContentCalendar',
        );
    }

    /**
     * Look for this entry among the account's recent posts. Matching is by
     * external id when we have one, otherwise by a normalised content prefix —
     * the only signal the platform APIs give us in common.
     */
    private function findOnPlatform(SocialPlatformService $social, SocialAccount $account, ContentCalendar $entry): ?array
    {
        $recent = $social->driver($account->platform)->getRecentPosts($account, 25);

        if (empty($recent)) {
            return null;
        }

        $needleId = $entry->external_post_id;
        $needle   = $this->normalise((string) ($entry->draft_content ?: $entry->title));

        foreach ($recent as $post) {
            $postId = $post['id'] ?? null;

            if ($needleId && $postId && (string) $postId === (string) $needleId) {
                return $post;
            }

            $haystack = $this->normalise((string) ($post['text'] ?? $post['caption'] ?? $post['message'] ?? ''));

            if ($needle !== '' && $haystack !== '' && str_starts_with($haystack, mb_substr($needle, 0, 60))) {
                return $post;
            }
        }

        return null;
    }

    private function normalise(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', mb_strtolower($text)) ?? '');
    }
}
