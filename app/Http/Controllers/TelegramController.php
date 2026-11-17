<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\SystemEvent;
use App\Services\ApiCredentialService;
use App\Services\Security\WebhookAuthService;
use App\Services\Telegram\TelegramBotService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TelegramController extends Controller
{
    public function __construct(
        private readonly TelegramBotService $bot,
        private readonly WebhookAuthService $auth,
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
                'ip' => $request->ip(),
            ]);

            // Return 200 so Telegram doesn't retry — but log it.
            return response()->json(['ok' => true]);
        }

        $expectedSecret = $this->credentials->retrieve('TELEGRAM_WEBHOOK_SECRET', $business->id);
        if (! $this->auth->verifyTelegramWebhook($request, $expectedSecret)) {
            Log::warning('Telegram webhook signature mismatch', [
                'business' => $business->slug,
                'ip' => $request->ip(),
            ]);

            return response()->json(['ok' => false], 401);
        }

        $update = $request->all();
        if (empty($update['update_id'])) {
            return response()->json(['ok' => true]);
        }

        $updateId = (int) $update['update_id'];
        $now = now();
        $claimed = DB::table('telegram_updates')->insertOrIgnore([
            'business_id' => $business->id,
            'update_id' => $updateId,
            'status' => 'processing',
            'attempt_count' => 1,
            'claimed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($claimed === 0) {
            // A failed delivery or an abandoned claim may be retried. A fresh
            // processing claim and a completed update are both duplicates.
            $claimed = DB::table('telegram_updates')
                ->where('business_id', $business->id)
                ->where('update_id', $updateId)
                ->where(function ($query): void {
                    $query->where('status', 'failed')
                        ->orWhere(function ($query): void {
                            $query->where('status', 'processing')
                                ->where('claimed_at', '<', now()->subMinutes(5));
                        });
                })
                ->update([
                    'status' => 'processing',
                    'attempt_count' => DB::raw('attempt_count + 1'),
                    'claimed_at' => $now,
                    'last_error' => null,
                    'updated_at' => $now,
                ]);
        }

        if ($claimed === 0) {
            return response()->json(['ok' => true, 'duplicate' => true]);
        }

        try {
            $tenantBot = $this->bot->forBusiness($business, $this->credentials);
            $tenantBot->handleUpdate($update);
            DB::table('telegram_updates')
                ->where('business_id', $business->id)
                ->where('update_id', $updateId)
                ->where('status', 'processing')
                ->where('claimed_at', $now)
                ->update([
                    'status' => 'processed',
                    'processed_at' => now(),
                    'updated_at' => now(),
                ]);
        } catch (\Throwable $e) {
            Log::error('Telegram webhook dispatch error', [
                'business' => $business->slug,
                'update_id' => $update['update_id'],
                'error' => $e->getMessage(),
            ]);

            // Log-only meant the owner's message vanished with zero feedback —
            // this webhook request's own response can't be trusted to reach
            // them (the failure may be in the send path itself), but emitting
            // here lets the next supervisor:tick alert sweep deliver it via a
            // fresh, independent Telegram call.
            SystemEvent::emit(
                type: 'telegram.webhook_dispatch_failed',
                message: "Your last message couldn't be processed: {$e->getMessage()}",
                severity: 'error',
                source: 'telegram',
                businessId: $business->id,
            );

            DB::table('telegram_updates')
                ->where('business_id', $business->id)
                ->where('update_id', $updateId)
                ->where('status', 'processing')
                ->where('claimed_at', $now)
                ->update([
                    'status' => 'failed',
                    'last_error' => mb_substr($e->getMessage(), 0, 2000),
                    'updated_at' => now(),
                ]);

            // Non-2xx asks Telegram to redeliver. The durable claim above
            // makes that retry safe and prevents a successfully processed
            // update from being applied twice.
            return response()->json(['ok' => false], 500);
        }

        return response()->json(['ok' => true]);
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

        $token = $this->credentials->retrieve('TELEGRAM_BOT_TOKEN', $business->id);
        $secret = $this->credentials->retrieve('TELEGRAM_WEBHOOK_SECRET', $business->id);

        $expectedWebhookUrl = url("/api/webhook/telegram/{$business->slug}");

        $payload = [
            'business_slug' => $business->slug,
            'has_token' => ! empty($token),
            'token_source' => $this->credentials->source('TELEGRAM_BOT_TOKEN'),
            'has_webhook_secret' => ! empty($secret),
            'expected_webhook_url' => $expectedWebhookUrl,
            'bot_username' => $business->settings['telegram_bot_username'] ?? null,
            'allowed_chat_ids' => $business->settings['telegram_allowed_chat_ids'] ?? [],
            // Expiry only, never the code itself — that's returned once, from
            // dashboardGeneratePairingCode()'s own response.
            'pairing_code_expires_at' => (
                isset($business->settings['telegram_pairing_code'])
                && isset($business->settings['telegram_pairing_code_expires_at'])
                && now()->lessThan(Carbon::parse($business->settings['telegram_pairing_code_expires_at']))
            ) ? $business->settings['telegram_pairing_code_expires_at'] : null,
            'webhook_registered' => false,
            'webhook_current_url' => null,
            'webhook_last_error' => null,
            'pending_update_count' => null,
        ];

        if (! empty($token)) {
            try {
                $info = Http::timeout(8)
                    ->get("https://api.telegram.org/bot{$token}/getWebhookInfo")
                    ->json();
                if (($info['ok'] ?? false) && isset($info['result'])) {
                    $payload['webhook_current_url'] = $info['result']['url'] ?? null;
                    $payload['webhook_registered'] = ! empty($info['result']['url'])
                        && $info['result']['url'] === $expectedWebhookUrl;
                    $payload['webhook_last_error'] = $info['result']['last_error_message'] ?? null;
                    $payload['pending_update_count'] = $info['result']['pending_update_count'] ?? 0;
                }
            } catch (\Throwable $e) {
                $payload['webhook_last_error'] = 'getWebhookInfo failed: '.$e->getMessage();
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
            'bot_token' => 'required|string|min:20|max:200',
            'allowed_chat_ids' => 'nullable|array',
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
            return response()->json(['error' => 'Could not reach Telegram: '.$e->getMessage()], 422);
        }

        if (! ($resp['ok'] ?? false)) {
            $desc = $resp['description'] ?? 'Unknown error';

            return response()->json(['error' => "Telegram rejected the token: {$desc}"], 422);
        }

        $botInfo = $resp['result'];
        $username = $botInfo['username'] ?? null;

        $this->credentials->store('telegram', 'TELEGRAM_BOT_TOKEN', $validated['bot_token'], $business->id);

        $settings = $business->settings ?? [];
        $settings['telegram_bot_username'] = $username;
        $settings['telegram_bot_id'] = $botInfo['id'] ?? null;
        $settings['telegram_allowed_chat_ids'] = array_values(array_unique($validated['allowed_chat_ids'] ?? []));
        $business->settings = $settings;
        $business->save();

        return response()->json([
            'ok' => true,
            'bot_username' => $username,
            'bot_id' => $botInfo['id'] ?? null,
            'first_name' => $botInfo['first_name'] ?? null,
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
                    'url' => $webhookUrl,
                    'secret_token' => $secret,
                    'allowed_updates' => ['message', 'edited_message', 'callback_query'],
                    'max_connections' => 100,
                    'drop_pending_updates' => true,
                ])
                ->json();
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Could not reach Telegram: '.$e->getMessage()], 422);
        }

        if (! ($resp['ok'] ?? false)) {
            $desc = $resp['description'] ?? 'Unknown error';

            return response()->json(['error' => "Telegram rejected the webhook: {$desc}"], 422);
        }

        return response()->json([
            'ok' => true,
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
                    'chat_id' => (int) $validated['chat_id'],
                    'text' => "✅ Connected to *{$business->name}* via Marketing-Tech. Your bot is live.",
                    'parse_mode' => 'Markdown',
                ])
                ->json();
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Could not reach Telegram: '.$e->getMessage()], 422);
        }

        if (! ($resp['ok'] ?? false)) {
            $desc = $resp['description'] ?? 'Unknown error';

            return response()->json(['error' => "Telegram rejected the message: {$desc}"], 422);
        }

        return response()->json([
            'ok' => true,
            'message_id' => $resp['result']['message_id'] ?? null,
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
        // Also clear the allowlist + any pending pairing code — a disconnected
        // bot that gets reconnected later (new token, maybe a different bot)
        // must not silently inherit chat IDs authorised for the old one.
        unset(
            $settings['telegram_bot_username'],
            $settings['telegram_bot_id'],
            $settings['telegram_allowed_chat_ids'],
            $settings['telegram_pairing_code'],
            $settings['telegram_pairing_code_expires_at'],
        );
        $business->settings = $settings;
        $business->save();

        return response()->json(['ok' => true]);
    }

    /**
     * Generate a fresh Telegram pairing code (Gate 1, G1-4) — the owner sends
     * `/pair CODE` to their bot to link a chat, replacing the old
     * bootstrap-to-first-sender fallback. Requires the bot token to already
     * be saved (no point pairing a chat to a bot that isn't configured yet).
     */
    public function dashboardGeneratePairingCode(): JsonResponse
    {
        $business = Auth::user()->business;
        if (! $business) {
            return response()->json(['error' => 'No business on user'], 422);
        }

        // Must be THIS business's own saved token, not env()'s platform-wide
        // fallback — retrieve() alone would resolve truthy off .env's
        // TELEGRAM_BOT_TOKEN placeholder (commonly left as "CHANGE_ME" or a
        // platform-default value) even when the business has never saved
        // one, letting a pairing code be generated for a bot that isn't
        // actually theirs. Found 2026-08-20 running the suite for real —
        // matches the source()==='business' check already used for this
        // exact credential in ClientReadinessService/AdminController.
        if ($this->credentials->source('TELEGRAM_BOT_TOKEN', $business->id) !== 'business') {
            return response()->json(['error' => 'Save a bot token first.'], 422);
        }

        $pairing = TelegramBotService::generatePairingCode($business);

        return response()->json([
            'code' => $pairing['code'],
            'expires_at' => $pairing['expires_at']->toIso8601String(),
        ]);
    }
}
