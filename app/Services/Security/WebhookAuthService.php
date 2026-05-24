<?php

namespace App\Services\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class WebhookAuthService
{
    /**
     * Verify a Telegram webhook request using the X-Telegram-Bot-Api-Secret-Token header.
     * Pass the expected secret explicitly — for SaaS, each business has its own.
     * If $expectedSecret is null, falls back to global config (legacy behavior).
     */
    public function verifyTelegramWebhook(Request $request, ?string $expectedSecret = null): bool
    {
        if ($expectedSecret === null) {
            $expectedSecret = config('agents.telegram.webhook_secret');
        }

        if (empty($expectedSecret)) {
            Log::warning('Telegram webhook secret not configured — rejecting unsigned request');
            return false;
        }

        $receivedToken = $request->header('X-Telegram-Bot-Api-Secret-Token');

        if (empty($receivedToken)) {
            Log::warning('Telegram webhook request missing secret token header');
            return false;
        }

        // Constant-time comparison to prevent timing attacks
        return hash_equals($expectedSecret, $receivedToken);
    }
}
