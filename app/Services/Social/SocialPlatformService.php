<?php

namespace App\Services\Social;

use App\Models\ContentCalendar;
use App\Models\SocialAccount;
use App\Services\Social\Contracts\SocialPlatformInterface;
use App\Services\Social\Platforms\BlueskyService;
use App\Services\Social\Platforms\FacebookService;
use App\Services\Social\Platforms\InstagramService;
use App\Services\Social\Platforms\LinkedInService;
use App\Services\Social\Platforms\MastodonService;
use App\Services\Social\Platforms\ThreadsService;
use App\Services\Social\Platforms\TikTokService;
use App\Services\Social\Platforms\TwitterService;
use App\Services\Social\Platforms\YouTubeService;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Log;

class SocialPlatformService
{
    /**
     * Return the real platform driver for a given platform slug.
     * All platforms have full API implementations — no stubs.
     */
    public function driver(string $platform): SocialPlatformInterface
    {
        return match ($platform) {
            'instagram' => new InstagramService(),
            'twitter'   => new TwitterService(),
            'linkedin'  => new LinkedInService(),
            'facebook'  => new FacebookService(),
            'tiktok'    => new TikTokService(),
            'youtube'   => new YouTubeService(),
            'bluesky'   => new BlueskyService(),
            'mastodon'  => new MastodonService(),
            'threads'   => new ThreadsService(),
            default     => throw new \InvalidArgumentException("Unsupported social platform: {$platform}"),
        };
    }

    /**
     * Publish with per-platform rate limiting.
     * Throws \RuntimeException("RATE_LIMITED:{seconds}") on 429 — caller re-queues with backoff.
     *
     * Rate limits (conservative defaults, adjust per platform ToS):
     *  - Instagram: 25 posts/day per user (we limit 10/min locally)
     *  - Twitter:   300 tweets/3h per app (we limit 10/min locally)
     *  - LinkedIn:  150 requests/day per member (we limit 5/min locally)
     *  - Facebook:  200 calls/hour per user token (we limit 10/min locally)
     *  - TikTok:    varies by tier (we limit 5/min locally)
     *  - YouTube:   10,000 units/day quota (we limit 2/min locally — upload = 1600 units)
     */
    public function publishWithRateLimit(SocialAccount $account, ContentCalendar $entry): array
    {
        // Dry-run mode: log intent, return mock result, never call real API
        if (config('services.social.dry_run', false)) {
            $message = "[DRY_RUN] Would publish entry {$entry->id} ({$account->platform}): \"{$entry->title}\"";
            Log::info($message);
            \App\Models\SystemEvent::emit(
                type:       'social.dry_run_publish',
                message:    $message,
                severity:   'info',
                source:     'social',
                entityId:   $entry->id,
                entityType: 'ContentCalendar',
                businessId: $entry->business_id,
            );
            return [
                'post_id'     => 'dry_run_' . \Illuminate\Support\Str::random(8),
                'url'         => '#dry-run',
                'impressions' => 0,
                'clicks'      => 0,
                'conversions' => 0,
                'simulated'   => true,
            ];
        }

        $key      = "social-post:{$account->platform}:{$account->id}";
        $perMin   = $this->rateLimit($account->platform);

        // Check Retry-After key from previous 429 response
        if (Redis::exists("social:retry_after:{$account->platform}")) {
            $wait = (int) Redis::get("social:retry_after:{$account->platform}");
            throw new \RuntimeException("RATE_LIMITED:{$wait}");
        }

        // Check daily quota
        $dailyKey = "social:quota:{$account->platform}:" . now()->toDateString();
        $dailyCount = (int) Redis::get($dailyKey);
        if ($dailyCount >= $this->dailyLimit($account->platform)) {
            throw new \RuntimeException("DAILY_QUOTA_EXCEEDED:{$account->platform}");
        }

        // Laravel's signature is RateLimiter::attempt(string $key, int $maxAttempts,
        // Closure $callback, int $decaySeconds = 60) — the named arg is
        // $maxAttempts, NOT $perMinute. Using the wrong name throws
        // "Unknown named parameter $perMinute" and the publish never runs.
        $executed = RateLimiter::attempt(
            key: $key,
            maxAttempts: $perMin,
            callback: function () use ($account, $entry, $dailyKey) {
                $result = $this->driver($account->platform)->publish($account, $entry);
                // Increment daily quota counter on successful publish
                $count = Redis::incr($dailyKey);
                if ($count === 1) {
                    Redis::expireAt($dailyKey, now()->endOfDay()->timestamp);
                }
                return $result;
            },
            decaySeconds: 60
        );

        if ($executed === false) {
            $seconds = RateLimiter::availableIn($key);
            Log::warning("Rate limit hit for {$account->platform} account {$account->id}. Retry in {$seconds}s.");
            throw new \RuntimeException("RATE_LIMITED:{$seconds}");
        }

        return $executed;
    }

    public function dailyLimit(string $platform): int
    {
        return match ($platform) {
            'youtube'   => 6,
            'tiktok'    => 200,
            'linkedin'  => 150,
            'instagram' => 200,
            'twitter'   => 500,
            'facebook'  => 200,
            'bluesky'   => 500,   // No documented hard limit; staying conservative
            'mastodon'  => 300,   // Most instances cap around this
            'threads'   => 250,   // Per Meta's published guidance
            default     => 100,
        };
    }

    public function getQuotaStatus(): array
    {
        $today  = now()->toDateString();
        $result = [];
        foreach (self::platforms() as $platform) {
            $used       = (int) Redis::get("social:quota:{$platform}:{$today}");
            $retryAfter = Redis::get("social:retry_after:{$platform}");
            $result[$platform] = [
                'used'          => $used,
                'limit'         => $this->dailyLimit($platform),
                'resets_at'     => now()->endOfDay()->toIso8601String(),
                'rate_limited'  => (bool) $retryAfter,
                'retry_after_s' => $retryAfter ? (int) $retryAfter : null,
            ];
        }
        return $result;
    }

    /**
     * Per-platform conservative rate limit (posts per minute).
     */
    public function rateLimit(string $platform): int
    {
        return match ($platform) {
            'youtube'  => 2,
            'tiktok'   => 5,
            'linkedin' => 5,
            default    => 10,
        };
    }

    /**
     * Exponential backoff delay: retry 1→60s, 2→120s, 3→240s.
     */
    public static function backoffSeconds(int $retryCount): int
    {
        return 60 * (2 ** max(0, $retryCount - 1));
    }

    /**
     * Whether auto-posting is enabled via feature flag.
     */
    public function autoPostEnabled(): bool
    {
        return (bool) config('services.social.auto_post_enabled', false);
    }

    /**
     * List all supported platforms.
     */
    public static function platforms(): array
    {
        return ['instagram', 'twitter', 'linkedin', 'facebook', 'tiktok', 'youtube', 'bluesky', 'mastodon', 'threads'];
    }

    /**
     * Ensure a media path is a publicly accessible HTTPS URL.
     *
     * If the path is already an http(s) URL it is returned as-is.
     * If it is a local storage path, the file is uploaded to the configured
     * default disk and a 2-hour temporary/signed URL is returned.
     *
     * @throws \RuntimeException if the local file does not exist.
     */
    public static function ensurePublicUrl(string $path): string
    {
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        // Normalise storage/ prefix
        $storagePath = ltrim(preg_replace('#^storage/#', '', $path), '/');

        $disk = \Illuminate\Support\Facades\Storage::disk(config('filesystems.default', 'local'));

        if (! $disk->exists($storagePath)) {
            throw new \RuntimeException("ensurePublicUrl: local file not found: {$storagePath}");
        }

        // S3-compatible disks support temporary URLs; local disk returns a plain URL
        try {
            return $disk->temporaryUrl($storagePath, now()->addHours(2));
        } catch (\RuntimeException) {
            // Local disk doesn't support temporaryUrl — return public URL instead
            return $disk->url($storagePath);
        }
    }
}
