<?php

namespace App\Services\Social\Platforms;

use App\Models\ContentCalendar;
use App\Models\SocialAccount;
use App\Services\Social\Contracts\SocialPlatformInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Bluesky integration via AT Protocol.
 *
 * Auth model: NO OAuth dance — uses app passwords. The user generates one at
 * https://bsky.app/settings/app-passwords and stores it as the access_token.
 * We exchange handle + app-password for a session JWT on each publish to keep
 * things simple (and stateless across queue workers). The session JWT lives
 * ~2h but is cheap to mint, so we don't bother refreshing.
 *
 * Post format: AT Protocol `app.bsky.feed.post` record with optional embed for
 * up to 4 images. 300-character hard limit, enforced server-side.
 * Image upload is a two-step blob upload + record creation.
 */
class BlueskyService implements SocialPlatformInterface
{
    private const PDS = 'https://bsky.social'; // Personal Data Server (default)

    public function isConfigured(): bool
    {
        // Bluesky has no app-level credentials — each user supplies their own
        // handle + app password directly. Always "configured" at platform level;
        // the per-account check happens during publish.
        return true;
    }

    /**
     * Mint a session JWT from handle + app password. Returns the bearer token.
     * Throws on auth failure so the caller can mark the account unhealthy.
     */
    private function login(string $handle, string $appPassword): string
    {
        $resp = Http::timeout(15)->asJson()->post(self::PDS . '/xrpc/com.atproto.server.createSession', [
            'identifier' => $handle,
            'password'   => $appPassword,
        ]);

        if ($resp->failed()) {
            throw new \RuntimeException('Bluesky login failed: ' . ($resp->json('message') ?? $resp->status()));
        }

        $jwt = $resp->json('accessJwt');
        if (! $jwt) {
            throw new \RuntimeException('Bluesky login returned no accessJwt');
        }
        return $jwt;
    }

    public function publish(SocialAccount $account, ContentCalendar $entry): array
    {
        $handle      = $account->handle ?: $account->platform_user_id;
        $appPassword = $account->access_token; // we store the app password here

        $jwt = $this->login($handle, $appPassword);
        $did = $this->resolveDid($handle, $jwt);

        // Build post text — Bluesky cap is 300 chars total (caption + hashtags).
        $hashtags = collect($entry->hashtags ?? [])->take(5)
            ->map(fn ($t) => ltrim($t, '#'))
            ->map(fn ($t) => "#{$t}")
            ->implode(' ');
        $text = trim((string) $entry->draft_content);
        if ($hashtags) {
            $text = mb_substr($text, 0, 295 - mb_strlen($hashtags)) . "\n" . $hashtags;
        }
        $text = mb_substr($text, 0, 300);

        $record = [
            'type'      => 'app.bsky.feed.post',
            '$type'     => 'app.bsky.feed.post',
            'text'      => $text,
            'createdAt' => now()->toIso8601String(),
            'langs'     => ['en'],
        ];

        // Optional image embed
        $imageStorageKey = $entry->metadata['image']['storage_key'] ?? null;
        if ($imageStorageKey) {
            try {
                $blob = $this->uploadBlob($imageStorageKey, $jwt);
                if ($blob) {
                    $record['embed'] = [
                        '$type'  => 'app.bsky.embed.images',
                        'images' => [[
                            'image'   => $blob,
                            'alt'     => mb_substr((string) $entry->title, 0, 1000),
                        ]],
                    ];
                }
            } catch (\Throwable $e) {
                Log::warning('[Bluesky] image upload failed, posting text-only: ' . $e->getMessage());
            }
        }

        $resp = Http::withToken($jwt)->asJson()->post(self::PDS . '/xrpc/com.atproto.repo.createRecord', [
            'repo'       => $did,
            'collection' => 'app.bsky.feed.post',
            'record'     => $record,
        ])->throw()->json();

        // Returned uri is at://did:plc:.../app.bsky.feed.post/{rkey}
        $uri  = $resp['uri'] ?? '';
        $rkey = last(explode('/', $uri));
        $url  = "https://bsky.app/profile/{$handle}/post/{$rkey}";

        Log::info("[Bluesky] Published rkey={$rkey} for calendar entry {$entry->id}");

        return [
            'post_id'     => $rkey,
            'url'         => $url,
            'impressions' => 0,
            'clicks'      => 0,
            'conversions' => 0,
            'simulated'   => false,
        ];
    }

    private function resolveDid(string $handle, string $jwt): string
    {
        $resp = Http::withToken($jwt)->get(self::PDS . '/xrpc/com.atproto.identity.resolveHandle', [
            'handle' => $handle,
        ]);
        if ($resp->failed() || ! $resp->json('did')) {
            throw new \RuntimeException("Bluesky: could not resolve DID for handle {$handle}");
        }
        return $resp->json('did');
    }

    /**
     * Upload an image blob and return the BlobRef structure to embed in the post.
     */
    private function uploadBlob(string $storageKey, string $jwt): ?array
    {
        try {
            $bytes = Storage::disk('minio')->get($storageKey);
        } catch (\Throwable) {
            $bytes = Storage::get($storageKey);
        }
        if (empty($bytes)) {
            return null;
        }
        $resp = Http::withToken($jwt)
            ->withBody($bytes, 'image/png')
            ->post(self::PDS . '/xrpc/com.atproto.repo.uploadBlob');
        if ($resp->failed()) {
            throw new \RuntimeException('Bluesky blob upload failed: ' . $resp->body());
        }
        return $resp->json('blob');
    }

    public function fetchMetrics(SocialAccount $account, string $externalPostId): array
    {
        // Bluesky has no native analytics API yet. Counts are scraped from the
        // post page when needed; for now we return zeros to keep the contract.
        return ['impressions' => 0, 'reach' => 0, 'clicks' => 0, 'engagement' => 0, 'conversions' => 0];
    }

    public function refreshToken(SocialAccount $account): SocialAccount
    {
        // App passwords don't expire. Nothing to refresh.
        return $account;
    }

    public function getRecentPosts(SocialAccount $account, int $limit = 20): array
    {
        try {
            $handle = $account->handle ?: $account->platform_user_id;
            $jwt    = $this->login($handle, $account->access_token);
            $resp   = Http::withToken($jwt)->get(self::PDS . '/xrpc/app.bsky.feed.getAuthorFeed', [
                'actor' => $handle,
                'limit' => $limit,
            ]);
            return collect($resp->json('feed', []))->map(fn ($f) => [
                'id'         => last(explode('/', $f['post']['uri'] ?? '')),
                'text'       => $f['post']['record']['text'] ?? '',
                'created_at' => $f['post']['record']['createdAt'] ?? null,
                'likes'      => $f['post']['likeCount']   ?? 0,
                'comments'   => $f['post']['replyCount']  ?? 0,
                'shares'     => $f['post']['repostCount'] ?? 0,
            ])->all();
        } catch (\Throwable $e) {
            Log::warning('Bluesky getRecentPosts failed', ['error' => $e->getMessage()]);
            return [];
        }
    }

    public function testConnection(SocialAccount $account): array
    {
        try {
            $handle = $account->handle ?: $account->platform_user_id;
            $this->login($handle, $account->access_token);
            return ['healthy' => true, 'error' => null];
        } catch (\Throwable $e) {
            return ['healthy' => false, 'error' => 'Bluesky: ' . $e->getMessage()];
        }
    }
}
