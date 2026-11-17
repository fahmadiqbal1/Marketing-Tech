<?php

namespace App\Http\Controllers;

use App\Services\ApiCredentialService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\View\View;

/**
 * Per-business onboarding wizard. Walks the just-registered owner through:
 *  1. Confirm business profile
 *  2. Connect Telegram bot (uses TelegramController endpoints)
 *  3. Configure AI keys (platform default or per-business override)
 *  4. Connect first social platform (links to /dashboard/social)
 *  5. Mark complete → redirected to /dashboard from here on out.
 */
class OnboardingController extends Controller
{
    public function __construct(private readonly ApiCredentialService $credentials) {}

    public function show(): View|RedirectResponse
    {
        $business = Auth::user()->business;
        if (! $business) {
            return redirect('/login');
        }

        if ($business->settings['onboarding_completed'] ?? false) {
            return redirect('/dashboard');
        }

        return view('onboarding');
    }

    /**
     * State endpoint used by the wizard to know which steps are already done.
     * Reads the same sources of truth as the rest of the dashboard — no fake completion.
     */
    public function state(): JsonResponse
    {
        $business = Auth::user()->business;
        if (! $business) {
            return response()->json(['error' => 'No business on user'], 422);
        }

        // Telegram bot done = token saved for THIS business + at least one allowed chat id
        $botToken = $this->credentials->retrieve('TELEGRAM_BOT_TOKEN', $business->id);
        $allowedIds = (array) ($business->settings['telegram_allowed_chat_ids'] ?? []);
        $botStep = false;
        $botHealth = 'Not configured';
        if (! empty($botToken) && ! empty($allowedIds)) {
            try {
                $expected = url("/api/webhook/telegram/{$business->slug}");
                $info = Http::timeout(5)->get("https://api.telegram.org/bot{$botToken}/getWebhookInfo")->json();
                $actual = $info['result']['url'] ?? null;
                $lastError = $info['result']['last_error_message'] ?? null;
                $botStep = ($info['ok'] ?? false) && $actual === $expected && empty($lastError);
                $botHealth = $botStep ? 'Webhook verified' : ($lastError ?: 'Webhook URL is not registered correctly');
            } catch (\Throwable $e) {
                $botHealth = 'Telegram health check failed: '.$e->getMessage();
            }
        }

        // AI step done = any usable AI key is reachable (business override OR platform default OR env)
        $aiStep = ! empty($this->credentials->retrieve('OPENAI_API_KEY'))
               || ! empty($this->credentials->retrieve('ANTHROPIC_API_KEY'));

        // Social step done = at least one connected social account on this business
        $socialStep = $business->socialAccounts()->where('is_connected', true)->exists();

        return response()->json([
            'business_name' => $business->name,
            'business_slug' => $business->slug,
            'user_name' => Auth::user()->name,
            'user_email' => Auth::user()->email,
            'steps' => [
                'business' => true,        // implicit — they registered
                'bot' => $botStep,
                'ai' => $aiStep,
                'social' => $socialStep,
            ],
            'details' => ['bot' => $botHealth],
            'onboarding_completed' => (bool) ($business->settings['onboarding_completed'] ?? false),
        ]);
    }

    /**
     * Mark onboarding complete and send them to the main dashboard.
     * No required steps — they can skip the wizard if they want.
     */
    public function complete(Request $request): JsonResponse
    {
        $business = Auth::user()->business;
        if (! $business) {
            return response()->json(['error' => 'No business on user'], 422);
        }

        $state = $this->state()->getData(true);
        $requiredReady = ($state['steps']['bot'] ?? false) && ($state['steps']['ai'] ?? false);
        $skipping = $request->boolean('skipping');
        if (! $requiredReady && ! $skipping) {
            return response()->json([
                'error' => 'Telegram webhook and an AI provider must be healthy before activation. Fix them or explicitly choose limited setup.',
                'steps' => $state['steps'] ?? [],
            ], 422);
        }

        $settings = $business->settings ?? [];
        $settings['onboarding_completed'] = true;
        $settings['onboarding_completed_at'] = now()->toIso8601String();
        $settings['onboarding_limited'] = ! $requiredReady || ! ($state['steps']['social'] ?? false);
        $business->settings = $settings;
        $business->save();

        return response()->json(['ok' => true, 'redirect' => '/dashboard']);
    }
}
