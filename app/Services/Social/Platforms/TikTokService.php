<?php

namespace App\Services\Social\Platforms;

use App\Models\ContentCalendar;
use App\Models\SocialAccount;
use App\Services\Social\Contracts\SocialPlatformInterface;
use App\Jobs\PollTikTokPublishStatus;
use App\Services\Social\SocialPlatformService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * TikTok for Developers — Content Posting API v2.
 *
 * OAuth 2.0 Authorization Code flow (PKCE optional but recommended).
 * Posting: POST /v2/post/publish/video/init/ → upload → confirm
 *          POST /v2/post/publish/content/init/ for photo/text posts
 * Metrics: GET /v2/video/list/ (creator's own videos) — basic stats
 *          GET /v2/research/video/query/ requires Research API access
 * Token refresh: POST /v2/oauth/token/ (refresh_token grant)
 *
 * Note: TikTok's Content Posting API requires video uploads via file URL or
 *       direct_post. For text/photo we use PHOTO_STORY. Video upload is a
 *       two-phase flow: init → upload chunks → confirm.
 */
class TikTokService implements SocialPlatformInterface
{
    // open.tiktok.com is the user-facing OAuth consent host; all API + token
    // endpoints live on open.tiktokapis.com. Mixing them up returns 404 from
    // TikTok's load balancer with no useful body.
    private const BASE_URL  = 'https://open.tiktokapis.com';
    private const OAUTH_URL = 'https://www.tiktok.com/v2/auth/authorize/';
    private const TOKEN_URL = 'https://open.tiktokapis.com/v2/oauth/token/';

    public function isConfigured(): bool
    {
        return ! empty(config('services.tiktok.client_key'))
            && ! empty(config('services.tiktok.client_secret'));
    }

    public function getAuthorizationUrl(string $codeVerifier): array
    {
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
        $csrfState     = bin2hex(random_bytes(16));

        $url = self::OAUTH_URL . '?' . http_build_query([
            'client_key'            => config('services.tiktok.client_key'),
            'response_type'         => 'code',
            'scope'                 => 'user.info.basic,video.upload,video.publish,video.list',
            'redirect_uri'          => config('services.tiktok.redirect_uri'),
            'state'                 => $csrfState,
            'code_challenge'        => $codeChallenge,
            'code_challenge_method' => 'S256',
        ]);

        return ['url' => $url, 'state' => $csrfState, 'code_verifier' => $codeVerifier];
    }

    public function exchangeCode(string $code, string $codeVerifier): array
    {
        // TikTok v2 returns fields at the top level (access_token, refresh_token,
        // open_id, expires_in, scope, token_type). The legacy v1 wrapped it in
        // {data:{...}} — that shape no longer exists.
        $body = Http::asForm()->post(self::TOKEN_URL, [
            'client_key'    => config('services.tiktok.client_key'),
            'client_secret' => config('services.tiktok.client_secret'),
            'code'          => $code,
            'grant_type'    => 'authorization_code',
            'redirect_uri'  => config('services.tiktok.redirect_uri'),
            'code_verifier' => $codeVerifier,
        ])->throw()->json() ?? [];

        if (empty($body['access_token'])) {
            throw new \RuntimeException('TikTok token exchange returned no access_token: ' . json_encode($body));
        }
        return $body;
    }

    /**
     * Publish content to TikTok.
     *
     * VIDEO (reel/video): two-phase flow — init + upload URL → confirm.
     * PHOTO/TEXT: single /v2/post/publish/content/init/ call (PHOTO_STORY).
     * All posts go into INBOX for creator review by default unless direct_post=true.
     */
    public function publish(SocialAccount $account, ContentCalendar $entry): array
    {
        if ($account->isTokenExpired()) {
            $account = $this->refreshToken($account);
        }

        $isVideo = in_array($entry->content_type, ['reel', 'video'], true);

        return $isVideo
            ? $this->publishVideo($account, $entry)
            : $this->publishPhoto($account, $entry);
    }

    public function fetchMetrics(SocialAccount $account, string $externalPostId): array
    {
        // List creator videos and find by id — requires video.list scope
        $response = Http::withToken($account->access_token)
            ->post(self::BASE_URL . '/v2/video/list/', [
                'fields' => 'id,view_count,like_count,comment_count,share_count,play_url',
            ]);

        if ($response->failed()) {
            Log::warning("[TikTok] Metrics fetch failed for {$externalPostId}: " . $response->body());
            return ['impressions' => 0, 'reach' => 0, 'clicks' => 0, 'engagement' => 0, 'conversions' => 0];
        }

        $videos   = $response->json('data.videos', []);
        $video    = collect($videos)->firstWhere('id', $externalPostId);

        if (! $video) {
            Log::warning("[TikTok] Video {$externalPostId} not found in creator list.");
            return ['impressions' => 0, 'reach' => 0, 'clicks' => 0, 'engagement' => 0, 'conversions' => 0];
        }

        return [
            'impressions' => (int) ($video['view_count']    ?? 0),
            'reach'       => (int) ($video['view_count']    ?? 0),
            'clicks'      => (int) ($video['share_count']   ?? 0),
            'engagement'  => (int) ($video['like_count']    ?? 0)
                           + (int) ($video['comment_count'] ?? 0)
                           + (int) ($video['share_count']   ?? 0),
            'conversions' => 0,
        ];
    }

    public function refreshToken(SocialAccount $account): SocialAccount
    {
        if (empty($account->refresh_token)) {
            $account->update(['is_connected' => false, 'last_error' => 'No refresh token stored.']);
            return $account->fresh();
        }

        $response = Http::asForm()->post(self::TOKEN_URL, [
            'client_key'    => config('services.tiktok.client_key'),
            'client_secret' => config('services.tiktok.client_secret'),
            'grant_type'    => 'refresh_token',
            'refresh_token' => $account->refresh_token,
        ]);

        if ($response->failed()) {
            $account->update(['is_connected' => false, 'last_error' => 'Token refresh failed: ' . $response->status()]);
            Log::error("[TikTok] Token refresh failed for account {$account->id}: " . $response->body());
            return $account->fresh();
        }

        $data = $response->json('data', $response->json());

        $account->update([
            'access_token'     => $data['access_token'],
            'refresh_token'    => $data['refresh_token'] ?? $account->refresh_token,
            'token_expires_at' => now()->addSeconds($data['expires_in'] ?? 86400),
            'is_connected'     => true,
            'last_error'       => null,
        ]);

        return $account->fresh();
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Two-phase video publish: init (get upload URL) → creator reviews in inbox.
     * If metadata.media_url is a public URL, use PULL_FROM_URL upload source.
     */
    private function publishVideo(SocialAccount $account, ContentCalendar $entry): array
    {
        $caption = $this->buildCaption($entry);

        // Source resolution order:
        //   1. metadata.video.storage_key  — set by EnrichCalendarEntryJob (AI) or
        //      apiCreateCalendarEntry (manual upload). The standard path going forward.
        //   2. metadata.media_url           — legacy slot, kept for backward compatibility.
        $mediaUrl = $entry->metadata['video']['storage_key']
                 ?? $entry->metadata['media_url']
                 ?? null;

        if (! $mediaUrl) {
            throw new \RuntimeException('[TikTok] Video publish requires metadata.video.storage_key or metadata.media_url');
        }

        $mediaUrl = SocialPlatformService::ensurePublicUrl($mediaUrl);

        $payload = [
            'post_info' => [
                'title'         => $caption,
                'privacy_level' => 'SELF_ONLY', // safer default; user can change after
                'disable_duet'  => false,
                'disable_stitch' => false,
                'disable_comment' => false,
            ],
            'source_info' => [
                'source'        => 'PULL_FROM_URL',
                'video_url'     => $mediaUrl,
            ],
        ];

        $init = Http::withToken($account->access_token)
            ->post(self::BASE_URL . '/v2/post/publish/video/init/', $payload)
            ->throw()
            ->json();

        $publishId = $init['data']['publish_id'] ?? null;

        Log::info("[TikTok] Video publish initiated. publish_id={$publishId} for calendar entry {$entry->id}");

        // Dispatch async status poller — TikTok confirms video_id once processing is complete
        if ($publishId) {
            PollTikTokPublishStatus::dispatch($publishId, $entry->id)
                ->delay(now()->addSeconds(30))
                ->onQueue('social');
        }

        return [
            'post_id'     => $publishId ?? 'pending',
            'url'         => 'https://www.tiktok.com/@' . ($account->handle ?? 'me'),
            'impressions' => 0,
            'clicks'      => 0,
            'conversions' => 0,
            'simulated'   => false,
        ];
    }

    /**
     * Photo / text post via content/init (PHOTO_STORY type).
     * Requires at least one image URL in metadata.media_urls[].
     */
    private function publishPhoto(SocialAccount $account, ContentCalendar $entry): array
    {
        $caption    = $this->buildCaption($entry);
        $mediaUrls  = $entry->metadata['media_urls'] ?? [];

        if (empty($mediaUrls) && ! empty($entry->metadata['media_url'])) {
            $mediaUrls = [$entry->metadata['media_url']];
        }

        $mediaUrls = array_map([SocialPlatformService::class, 'ensurePublicUrl'], $mediaUrls);

        if (empty($mediaUrls)) {
            throw new \RuntimeException('[TikTok] Photo post requires metadata.media_urls[]');
        }

        $payload = [
            'post_info' => [
                'title'         => $caption,
                'privacy_level' => 'SELF_ONLY',
            ],
            'source_info' => [
                'source'      => 'PULL_FROM_URL',
                'photo_cover_index' => 1,
                'photo_images' => $mediaUrls,
            ],
            'post_mode'   => 'DIRECT_POST',
            'media_type'  => 'PHOTO',
        ];

        $response = Http::withToken($account->access_token)
            ->post(self::BASE_URL . '/v2/post/publish/content/init/', $payload)
            ->throw()
            ->json();

        $publishId = $response['data']['publish_id'] ?? null;

        Log::info("[TikTok] Photo post initiated. publish_id={$publishId} for calendar entry {$entry->id}");

        if ($publishId) {
            PollTikTokPublishStatus::dispatch($publishId, $entry->id)
                ->delay(now()->addSeconds(30))
                ->onQueue('social');
        }

        return [
            'post_id'     => $publishId ?? 'pending',
            'url'         => 'https://www.tiktok.com/@' . ($account->handle ?? 'me'),
            'impressions' => 0,
            'clicks'      => 0,
            'conversions' => 0,
            'simulated'   => false,
        ];
    }

    private function buildCaption(ContentCalendar $entry): string
    {
        $hashtags = collect($entry->hashtags ?? [])->take(5)->implode(' ');
        return trim(($entry->draft_content ?? '') . ($hashtags ? "\n\n{$hashtags}" : ''));
    }

    public function getRecentPosts(SocialAccount $account, int $limit = 20): array
    {
        try {
            // v2 video/list: POST on open.tiktokapis.com with `fields` as a query
            // string param (NOT in the JSON body) and `max_count` in the body.
            $resp = Http::withToken($account->access_token)
                ->post('https://open.tiktokapis.com/v2/video/list/?fields=id,title,create_time,like_count,comment_count,share_count,view_count', [
                    'max_count' => $limit,
                ]);
            return collect($resp->json('data.videos', []))->map(fn($v) => [
                'id'         => $v['id'] ?? null,
                'text'       => $v['title'] ?? '',
                'created_at' => isset($v['create_time']) ? date('c', $v['create_time']) : null,
                'likes'      => $v['like_count'] ?? 0,
                'comments'   => $v['comment_count'] ?? 0,
                'shares'     => $v['share_count'] ?? 0,
                'views'      => $v['view_count'] ?? 0,
            ])->all();
        } catch (\Throwable $e) {
            Log::warning('TikTok getRecentPosts failed', ['error' => $e->getMessage()]);
            return [];
        }
    }

    public function testConnection(SocialAccount $account): array
    {
        try {
            // v2 user/info is GET with `fields` as a comma-separated query param.
            // POST returns 404 from TikTok's load balancer with no body.
            $response = Http::timeout(10)
                ->withToken($account->access_token)
                ->get('https://open.tiktokapis.com/v2/user/info/', [
                    'fields' => 'open_id,display_name',
                ]);
            if ($response->successful() && $response->json('data.user.open_id')) {
                return ['healthy' => true, 'error' => null];
            }
            return ['healthy' => false, 'error' => 'TikTok: ' . ($response->json('error.message') ?? $response->status())];
        } catch (\Throwable $e) {
            return ['healthy' => false, 'error' => $e->getMessage()];
        }
    }
}
