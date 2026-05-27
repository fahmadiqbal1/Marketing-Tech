<?php

namespace App\Services\Social\Platforms;

use App\Models\ContentCalendar;
use App\Models\SocialAccount;
use App\Services\Social\Contracts\SocialPlatformInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Threads (Meta) integration via the Threads Graph API.
 *
 * Auth: OAuth 2.0 via threads.net authorization endpoint. Tokens are long-lived
 * (60d) and refreshable via /refresh_access_token. App lives under the same
 * Meta developer dashboard as Facebook but uses a SEPARATE app ID + scopes.
 *
 * Publishing is a two-step container flow:
 *   1) POST /me/threads             { media_type, text, image_url? } → container_id
 *   2) POST /me/threads_publish     { creation_id: container_id }    → published id
 *
 * 500 character limit. Optional single image or video per post.
 * Carousels supported via media_type=CAROUSEL with item containers.
 */
class ThreadsService implements SocialPlatformInterface
{
    private const BASE_URL  = 'https://graph.threads.net/v1.0';
    private const OAUTH_URL = 'https://threads.net/oauth/authorize';
    private const TOKEN_URL = 'https://graph.threads.net/oauth/access_token';

    public function isConfigured(): bool
    {
        return ! empty(config('services.threads.client_id'))
            && ! empty(config('services.threads.client_secret'));
    }

    public function getAuthorizationUrl(): array
    {
        $state = bin2hex(random_bytes(16));
        $url   = self::OAUTH_URL . '?' . http_build_query([
            'client_id'     => config('services.threads.client_id'),
            'redirect_uri'  => config('services.threads.redirect_uri'),
            'scope'         => 'threads_basic,threads_content_publish,threads_manage_insights',
            'response_type' => 'code',
            'state'         => $state,
        ]);
        return ['url' => $url, 'state' => $state];
    }

    public function exchangeCode(string $code): array
    {
        // Short-lived token first
        $short = Http::asForm()->post(self::TOKEN_URL, [
            'client_id'     => config('services.threads.client_id'),
            'client_secret' => config('services.threads.client_secret'),
            'grant_type'    => 'authorization_code',
            'redirect_uri'  => config('services.threads.redirect_uri'),
            'code'          => $code,
        ])->throw()->json();

        // Exchange for a 60-day long-lived token
        $long = Http::get('https://graph.threads.net/access_token', [
            'grant_type'    => 'th_exchange_token',
            'client_secret' => config('services.threads.client_secret'),
            'access_token'  => $short['access_token'],
        ])->throw()->json();

        return [
            'user_id'       => $short['user_id'] ?? null,
            'access_token'  => $long['access_token']  ?? $short['access_token'],
            'expires_in'    => $long['expires_in']    ?? 5184000, // 60 days default
            'refresh_token' => null, // Threads uses /refresh_access_token instead
        ];
    }

    public function publish(SocialAccount $account, ContentCalendar $entry): array
    {
        if ($account->isTokenExpired()) {
            $account = $this->refreshToken($account);
        }

        $hashtags = collect($entry->hashtags ?? [])->take(8)
            ->map(fn ($t) => ltrim($t, '#'))
            ->map(fn ($t) => "#{$t}")
            ->implode(' ');
        $text = trim(($entry->draft_content ?? '') . ($hashtags ? "\n\n{$hashtags}" : ''));
        $text = mb_substr($text, 0, 500);

        // Resolve image URL if present — Threads pulls images from a public URL,
        // not a binary upload.
        $imageUrl = null;
        $imgKey   = $entry->metadata['image']['storage_key'] ?? null;
        if ($imgKey) {
            try {
                $imageUrl = \App\Services\Social\SocialPlatformService::ensurePublicUrl($imgKey);
            } catch (\Throwable $e) {
                Log::warning('[Threads] image URL resolution failed: ' . $e->getMessage());
            }
        }

        // Step 1: create media container
        $containerPayload = [
            'media_type'   => $imageUrl ? 'IMAGE' : 'TEXT',
            'text'         => $text,
            'access_token' => $account->access_token,
        ];
        if ($imageUrl) {
            $containerPayload['image_url'] = $imageUrl;
        }

        $container = Http::post(self::BASE_URL . '/me/threads', $containerPayload)
            ->throw()
            ->json();
        $creationId = $container['id'] ?? null;
        if (! $creationId) {
            throw new \RuntimeException('Threads: container creation returned no id');
        }

        // Threads requires a brief wait between container creation and publish
        // (typically 1-3s for it to be ready). Don't sleep in a worker — poll once.
        usleep(1500000); // 1.5s

        // Step 2: publish
        $publish = Http::post(self::BASE_URL . '/me/threads_publish', [
            'creation_id'  => $creationId,
            'access_token' => $account->access_token,
        ])->throw()->json();

        $postId = $publish['id'] ?? '';
        $userId = $account->platform_user_id ?? 'me';
        $url    = "https://www.threads.net/@{$userId}/post/{$postId}";

        Log::info("[Threads] Published id={$postId} for calendar entry {$entry->id}");

        return [
            'post_id'     => $postId,
            'url'         => $url,
            'impressions' => 0,
            'clicks'      => 0,
            'conversions' => 0,
            'simulated'   => false,
        ];
    }

    public function fetchMetrics(SocialAccount $account, string $externalPostId): array
    {
        try {
            $resp = Http::get(self::BASE_URL . "/{$externalPostId}/insights", [
                'metric'       => 'views,likes,replies,reposts,quotes',
                'access_token' => $account->access_token,
            ]);
            if ($resp->failed()) {
                return ['impressions' => 0, 'reach' => 0, 'clicks' => 0, 'engagement' => 0, 'conversions' => 0];
            }
            $data = collect($resp->json('data', []))->keyBy('name');
            $val  = fn (string $k) => (int) ($data->get($k)['values'][0]['value'] ?? 0);
            return [
                'impressions' => $val('views'),
                'reach'       => $val('views'),
                'clicks'      => 0,
                'engagement'  => $val('likes') + $val('replies') + $val('reposts') + $val('quotes'),
                'conversions' => 0,
            ];
        } catch (\Throwable $e) {
            Log::warning('Threads fetchMetrics failed', ['error' => $e->getMessage()]);
            return ['impressions' => 0, 'reach' => 0, 'clicks' => 0, 'engagement' => 0, 'conversions' => 0];
        }
    }

    public function refreshToken(SocialAccount $account): SocialAccount
    {
        $resp = Http::get('https://graph.threads.net/refresh_access_token', [
            'grant_type'   => 'th_refresh_token',
            'access_token' => $account->access_token,
        ]);
        if ($resp->failed()) {
            $account->update(['is_connected' => false, 'last_error' => 'Threads token refresh failed: ' . $resp->status()]);
            return $account->fresh();
        }
        $data = $resp->json();
        $account->update([
            'access_token'     => $data['access_token'] ?? $account->access_token,
            'token_expires_at' => now()->addSeconds($data['expires_in'] ?? 5184000),
            'is_connected'     => true,
            'last_error'       => null,
        ]);
        return $account->fresh();
    }

    public function getRecentPosts(SocialAccount $account, int $limit = 20): array
    {
        try {
            $resp = Http::get(self::BASE_URL . '/me/threads', [
                'fields'       => 'id,text,timestamp,permalink',
                'access_token' => $account->access_token,
                'limit'        => $limit,
            ]);
            return collect($resp->json('data', []))->map(fn ($p) => [
                'id'         => $p['id'] ?? null,
                'text'       => $p['text'] ?? '',
                'created_at' => $p['timestamp'] ?? null,
                'likes'      => 0,
                'comments'   => 0,
                'shares'     => 0,
            ])->all();
        } catch (\Throwable $e) {
            Log::warning('Threads getRecentPosts failed', ['error' => $e->getMessage()]);
            return [];
        }
    }

    public function testConnection(SocialAccount $account): array
    {
        try {
            $resp = Http::timeout(10)->get(self::BASE_URL . '/me', [
                'fields'       => 'id,username',
                'access_token' => $account->access_token,
            ]);
            if ($resp->successful() && $resp->json('id')) {
                return ['healthy' => true, 'error' => null];
            }
            return ['healthy' => false, 'error' => 'Threads: ' . ($resp->json('error.message') ?? $resp->status())];
        } catch (\Throwable $e) {
            return ['healthy' => false, 'error' => $e->getMessage()];
        }
    }
}
