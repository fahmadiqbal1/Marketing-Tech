<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Services\ApiCredentialService;
use App\Services\Security\WebhookAuthService;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TelegramController extends Controller
{
    /** Longer than the worst-case synchronous handling time (voice: Telegram retries + download + transcription ≈ 9 min). */
    private const CLAIM_LEASE_SECONDS = 900;

    public function __construct(
        private readonly TelegramBotService   $bot,
        private readonly WebhookAuthService   $auth,
        private readonly ApiCredentialService $credentials,
    ) {}

    /**
     * Handle an incoming Telegram update for a specific business.
     * Route: POST /api/webhook/telegram/{businessSlug}  (api.php is auto-prefixed by Laravel)
     */
    public function webhook(string $businessSlug, Request $request): JsonResponse
    {
        $business = Business::where('slug', $businessSlug)->where('is_active', true)->first();
        if (! $business) {
            Log::warning('Telegram webhook hit unknown business slug', [
                'slug' => $businessSlug,
                'ip'   => $request->ip(),
            ]);
            // Return 200 so Telegram doesn't retry — but log it.
            return response()->json(['ok' => true]);
        }

        $expectedSecret = $this->credentials->retrieve('TELEGRAM_WEBHOOK_SECRET', $business->id);
        if (! $this->auth->verifyTelegramWebhook($request, $expectedSecret)) {
            Log::warning('Telegram webhook signature mismatch', [
                'business' => $business->slug,
                'ip'       => $request->ip(),
            ]);
            return response()->json(['ok' => false], 401);
        }

        $update = $request->all();
        if (empty($update['update_id'])) {
            return response()->json(['ok' => true]);
        }

        // Telegram redelivers an update whenever we are slow to answer, and this handler runs
        // synchronously (it can wait on an LLM), so without a claim the same command would be
        // dispatched twice. update_ids are only unique per bot, so the key carries the bot's
        // identity (a fingerprint of its token): replacing the bot must not make the new one's
        // low update_ids look like duplicates.
        //
        // Two separate facts, because "being handled" and "was handled" need different answers:
        //  - `done` (24h): handling finished, so a redelivery is acknowledged with 200.
        //  - an owner-checked lock (lease longer than the worst-case handling time, a voice note
        //    can wait ~9 min on Telegram + transcription): handling is in flight. A redelivery
        //    gets a retryable 503, NOT a 200, so if the first worker dies Telegram keeps
        //    retrying and the update is picked up once the lease lapses. Releasing the lock only
        //    frees it if this attempt still owns it, so a stale attempt cannot free a newer one's.
        // If the cache itself is down we process the update rather than drop it.
        $botFingerprint = substr(sha1((string) $this->credentials->retrieve('TELEGRAM_BOT_TOKEN', $business->id)), 0, 12);
        $claimKey = "telegram:update:{$business->id}:{$botFingerprint}:{$update['update_id']}";
        $lock = null;
        try {
            if (Cache::has("{$claimKey}:done")) {
                Log::info('Telegram duplicate update ignored', ['business' => $business->slug, 'update_id' => $update['update_id']]);
                return response()->json(['ok' => true]);
            }

            $lock = Cache::lock("{$claimKey}:lock", self::CLAIM_LEASE_SECONDS);
            if (! $lock->get()) {
                Log::info('Telegram update still being handled; asking for redelivery', ['business' => $business->slug, 'update_id' => $update['update_id']]);
                return response()->json(['ok' => false, 'retry' => true], 503);
            }
        } catch (\Throwable) {
            $lock = null;
        }

        try {
            // Re-check under the lock: the first attempt may have finished (marker written, lock
            // released) between our fast-path check above and acquiring the lock.
            if ($lock && $this->alreadyHandled($claimKey)) {
                return response()->json(['ok' => true]);
            }

            $tenantBot = $this->bot->forBusiness($business, $this->credentials);
            $tenantBot->handleUpdate($update);
            $this->markHandled($claimKey);
        } catch (\Throwable $e) {
            // Not marked done, so if Telegram redelivers this update it is retried.
            Log::error('Telegram webhook dispatch error', [
                'business'  => $business->slug,
                'update_id' => $update['update_id'],
                'error'     => $e->getMessage(),
            ]);
        } finally {
            try {
                $lock?->release();
            } catch (\Throwable) {
                // The lease expires on its own.
            }
        }

        return response()->json(['ok' => true]);
    }

    private function alreadyHandled(string $claimKey): bool
    {
        try {
            return Cache::has("{$claimKey}:done");
        } catch (\Throwable) {
            return false; // cache trouble: process rather than drop
        }
    }

    private function markHandled(string $claimKey): void
    {
        try {
            Cache::put("{$claimKey}:done", 1, now()->addDay());
        } catch (\Throwable) {
            // Bookkeeping only: the update itself has been handled.
        }
    }

    // ── Dashboard endpoints (authed, scoped to user's business) ─────────────

    /**
     * Read the current state of the authed user's Telegram bot:
     * is a token saved? what's the bot username? webhook URL? registration status?
     * Source of truth = ApiCredentialService + a live getWebhookInfo call when token exists.
     */
    public function dashboardStatus(): JsonResponse
    {
        $business = Auth::user()->business;
        if (! $business) {
            return response()->json(['error' => 'No business on user'], 422);
        }

        $token  = $this->credentials->retrieve('TELEGRAM_BOT_TOKEN', $business->id);
        $secret = $this->credentials->retrieve('TELEGRAM_WEBHOOK_SECRET', $business->id);

        $expectedWebhookUrl = url("/api/webhook/telegram/{$business->slug}");

        $payload = [
            'business_slug'        => $business->slug,
            'has_token'            => ! empty($token),
            'token_source'         => $this->credentials->source('TELEGRAM_BOT_TOKEN'),
            'has_webhook_secret'   => ! empty($secret),
            'expected_webhook_url' => $expectedWebhookUrl,
            'bot_username'         => $business->settings['telegram_bot_username'] ?? null,
            'allowed_chat_ids'     => $business->settings['telegram_allowed_chat_ids'] ?? [],
            'webhook_registered'   => false,
            'webhook_current_url'  => null,
            'webhook_last_error'   => null,
            'pending_update_count' => null,
        ];

        if (! empty($token)) {
            try {
                $info = Http::timeout(8)
                    ->get("https://api.telegram.org/bot{$token}/getWebhookInfo")
                    ->json();
                if (($info['ok'] ?? false) && isset($info['result'])) {
                    $payload['webhook_current_url']  = $info['result']['url'] ?? null;
                    $payload['webhook_registered']   = ! empty($info['result']['url'])
                        && $info['result']['url'] === $expectedWebhookUrl;
                    $payload['webhook_last_error']   = $info['result']['last_error_message'] ?? null;
                    $payload['pending_update_count'] = $info['result']['pending_update_count'] ?? 0;
                }
            } catch (\Throwable $e) {
                $payload['webhook_last_error'] = 'getWebhookInfo failed: ' . $e->getMessage();
            }
        }

        return response()->json($payload);
    }

    /**
     * Save the bot token (+ allowed chat ids) for the authed user's business,
     * AND live-verify the token with a getMe call.
     * If the token is invalid we refuse to save and return the platform error.
     */
    public function dashboardSave(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'bot_token'          => 'required|string|min:20|max:200',
            'allowed_chat_ids'   => 'nullable|array',
            'allowed_chat_ids.*' => 'integer',
        ]);

        $business = Auth::user()->business;
        if (! $business) {
            return response()->json(['error' => 'No business on user'], 422);
        }

        // Live verify against Telegram before persisting — no fake "saved" state.
        try {
            $resp = Http::timeout(8)
                ->get("https://api.telegram.org/bot{$validated['bot_token']}/getMe")
                ->json();
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Could not reach Telegram: ' . $e->getMessage()], 422);
        }

        if (! ($resp['ok'] ?? false)) {
            $desc = $resp['description'] ?? 'Unknown error';
            return response()->json(['error' => "Telegram rejected the token: {$desc}"], 422);
        }

        $botInfo  = $resp['result'];
        $username = $botInfo['username'] ?? null;

        $this->credentials->store('telegram', 'TELEGRAM_BOT_TOKEN', $validated['bot_token'], $business->id);

        $settings = $business->settings ?? [];
        $settings['telegram_bot_username']     = $username;
        $settings['telegram_bot_id']           = $botInfo['id'] ?? null;
        $settings['telegram_allowed_chat_ids'] = array_values(array_unique($validated['allowed_chat_ids'] ?? []));
        $business->settings = $settings;
        $business->save();

        return response()->json([
            'ok'           => true,
            'bot_username' => $username,
            'bot_id'       => $botInfo['id'] ?? null,
            'first_name'   => $botInfo['first_name'] ?? null,
        ]);
    }

    /**
     * Register (or re-register) the webhook with Telegram for the authed user's business.
     * Creates a fresh webhook secret if none exists.
     */
    public function dashboardRegister(Request $request): JsonResponse
    {
        $business = Auth::user()->business;
        if (! $business) {
            return response()->json(['error' => 'No business on user'], 422);
        }

        $token = $this->credentials->retrieve('TELEGRAM_BOT_TOKEN', $business->id);
        if (empty($token)) {
            return response()->json(['error' => 'Save a bot token first.'], 422);
        }

        $secret = $this->credentials->retrieve('TELEGRAM_WEBHOOK_SECRET', $business->id);
        if (empty($secret)) {
            $secret = Str::random(48);
            $this->credentials->store('telegram', 'TELEGRAM_WEBHOOK_SECRET', $secret, $business->id);
        }

        $webhookUrl = url("/api/webhook/telegram/{$business->slug}");

        if (! Str::startsWith($webhookUrl, 'https://')) {
            return response()->json(['error' => "APP_URL must be https:// (got: {$webhookUrl})"], 422);
        }

        try {
            $resp = Http::timeout(10)
                ->post("https://api.telegram.org/bot{$token}/setWebhook", [
                    'url'                  => $webhookUrl,
                    'secret_token'         => $secret,
                    'allowed_updates'      => ['message', 'edited_message', 'callback_query'],
                    'max_connections'      => 100,
                    'drop_pending_updates' => true,
                ])
                ->json();
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Could not reach Telegram: ' . $e->getMessage()], 422);
        }

        if (! ($resp['ok'] ?? false)) {
            $desc = $resp['description'] ?? 'Unknown error';
            return response()->json(['error' => "Telegram rejected the webhook: {$desc}"], 422);
        }

        return response()->json([
            'ok'          => true,
            'webhook_url' => $webhookUrl,
            'description' => $resp['description'] ?? 'Webhook set',
        ]);
    }

    /**
     * Send a test message to one of the allowed chat ids.
     * Real round-trip — fails loudly if anything's wrong.
     */
    public function dashboardTest(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'chat_id' => 'required|integer',
        ]);

        $business = Auth::user()->business;
        if (! $business) {
            return response()->json(['error' => 'No business on user'], 422);
        }

        $token = $this->credentials->retrieve('TELEGRAM_BOT_TOKEN', $business->id);
        if (empty($token)) {
            return response()->json(['error' => 'Save a bot token first.'], 422);
        }

        $allowed = (array) ($business->settings['telegram_allowed_chat_ids'] ?? []);
        if (! empty($allowed) && ! in_array((int) $validated['chat_id'], $allowed, true)) {
            return response()->json(['error' => "Chat ID {$validated['chat_id']} is not in your allowed list."], 422);
        }

        try {
            $resp = Http::timeout(8)
                ->post("https://api.telegram.org/bot{$token}/sendMessage", [
                    'chat_id'    => (int) $validated['chat_id'],
                    'text'       => "✅ Connected to *{$business->name}* via Marketing-Tech. Your bot is live.",
                    'parse_mode' => 'Markdown',
                ])
                ->json();
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Could not reach Telegram: ' . $e->getMessage()], 422);
        }

        if (! ($resp['ok'] ?? false)) {
            $desc = $resp['description'] ?? 'Unknown error';
            return response()->json(['error' => "Telegram rejected the message: {$desc}"], 422);
        }

        return response()->json([
            'ok'          => true,
            'message_id'  => $resp['result']['message_id'] ?? null,
            'description' => 'Test message delivered.',
        ]);
    }

    /**
     * Disconnect: delete the bot token + webhook secret, tell Telegram to clear the webhook.
     */
    public function dashboardDisconnect(): JsonResponse
    {
        $business = Auth::user()->business;
        if (! $business) {
            return response()->json(['error' => 'No business on user'], 422);
        }

        $token = $this->credentials->retrieve('TELEGRAM_BOT_TOKEN', $business->id);
        if (! empty($token)) {
            try {
                Http::timeout(8)->post("https://api.telegram.org/bot{$token}/deleteWebhook");
            } catch (\Throwable) {
                // Best-effort — proceed to local cleanup regardless.
            }
        }

        $this->credentials->forget('TELEGRAM_BOT_TOKEN', $business->id);
        $this->credentials->forget('TELEGRAM_WEBHOOK_SECRET', $business->id);

        $settings = $business->settings ?? [];
        unset($settings['telegram_bot_username'], $settings['telegram_bot_id']);
        $business->settings = $settings;
        $business->save();

        return response()->json(['ok' => true]);
    }
}
