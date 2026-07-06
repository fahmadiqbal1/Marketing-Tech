<?php

namespace App\Services;

use App\Models\Business;
use App\Models\CustomAiPlatform;
use App\Services\Media\OmniVoiceService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * ProviderDoctorService — live-verifies every configured provider with
 * minimal/free API calls. Shared by `php artisan keys:doctor` and the
 * System page "Provider health" card (GET /dashboard/api/keys-doctor).
 *
 * Each check returns: ['provider','source','ok','required','detail'].
 * Checks never throw — failures become table rows.
 */
class ProviderDoctorService
{
    public function __construct(
        private readonly ApiCredentialService $credentials,
        private readonly OmniVoiceService $omniVoice,
    ) {}

    /** @return array<int, array{provider:string,source:string,ok:bool,required:bool,detail:string}> */
    public function run(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget('provider-doctor');
        }

        return Cache::remember('provider-doctor', 300, function () {
            $rows = [];

            $rows[] = $this->checkAnthropic();
            $rows[] = $this->checkOpenAi();
            $rows[] = $this->checkGemini();

            foreach (CustomAiPlatform::all() as $platform) {
                $rows[] = $this->checkCustomPlatform($platform);
            }

            $rows[] = $this->checkOmniVoice();
            $rows[] = $this->checkOpenMontage();

            foreach ($this->telegramChecks() as $row) {
                $rows[] = $row;
            }

            foreach ($this->socialAppPresence() as $row) {
                $rows[] = $row;
            }

            return $rows;
        });
    }

    public function allRequiredOk(array $rows): bool
    {
        return collect($rows)->where('required', true)->every(fn ($r) => $r['ok']);
    }

    private function checkAnthropic(): array
    {
        $key = $this->credentials->retrieve('ANTHROPIC_API_KEY', null)
            ?? $this->credentials->retrieveAnyStored('ANTHROPIC_API_KEY');
        if (! $key) {
            return $this->row('Anthropic', 'missing', false, true, 'No ANTHROPIC_API_KEY configured');
        }

        try {
            $resp = Http::withHeaders([
                'x-api-key' => $key, 'anthropic-version' => '2023-06-01',
            ])->timeout(10)->post('https://api.anthropic.com/v1/messages', [
                'model' => 'claude-haiku-4-5-20251001', 'max_tokens' => 1,
                'messages' => [['role' => 'user', 'content' => 'ping']],
            ]);
            // 200 = ok; 400 with a validation message still proves the key works.
            $ok = $resp->successful() || ($resp->status() === 400 && ! str_contains($resp->body(), 'authentication'));

            return $this->row('Anthropic', $this->credentials->source('ANTHROPIC_API_KEY', null), $ok, true, $ok ? 'key valid' : 'HTTP ' . $resp->status());
        } catch (\Throwable $e) {
            return $this->row('Anthropic', 'db/env', false, true, $e->getMessage());
        }
    }

    private function checkOpenAi(): array
    {
        $key = $this->credentials->retrieve('OPENAI_API_KEY', null)
            ?? $this->credentials->retrieveAnyStored('OPENAI_API_KEY');
        if (! $key) {
            return $this->row('OpenAI', 'missing', false, false, 'No OPENAI_API_KEY — images/embeddings disabled');
        }

        try {
            $resp = Http::withToken($key)->timeout(10)->get('https://api.openai.com/v1/models');

            return $this->row('OpenAI', $this->credentials->source('OPENAI_API_KEY', null), $resp->successful(), false, $resp->successful() ? 'key valid' : 'HTTP ' . $resp->status());
        } catch (\Throwable $e) {
            return $this->row('OpenAI', 'db/env', false, false, $e->getMessage());
        }
    }

    private function checkGemini(): array
    {
        $key = $this->credentials->retrieve('GEMINI_API_KEY', null)
            ?? $this->credentials->retrieveAnyStored('GEMINI_API_KEY');
        if (! $key) {
            return $this->row('Gemini', 'missing', true, false, 'Not configured (optional)');
        }

        try {
            $resp = Http::timeout(10)->get('https://generativelanguage.googleapis.com/v1beta/models', ['key' => $key]);

            return $this->row('Gemini', $this->credentials->source('GEMINI_API_KEY', null), $resp->successful(), false, $resp->successful() ? 'key valid' : 'HTTP ' . $resp->status());
        } catch (\Throwable $e) {
            return $this->row('Gemini', 'db/env', false, false, $e->getMessage());
        }
    }

    private function checkCustomPlatform(CustomAiPlatform $platform): array
    {
        try {
            $key = $platform->resolveApiKey(null);
            if ($key === '') {
                return $this->row($platform->name, 'missing', false, false, 'No API key stored');
            }

            $headers = $platform->auth_type === 'x-api-key'
                ? [($platform->auth_header ?: 'x-api-key') => $key]
                : ['Authorization' => "Bearer {$key}"];

            $resp = Http::withHeaders($headers)->timeout(10)
                ->get(rtrim($platform->api_base_url, '/') . '/models');

            return $this->row($platform->name, 'db', $resp->successful(), false, $resp->successful() ? 'key valid (' . $platform->default_model . ')' : 'HTTP ' . $resp->status());
        } catch (\Throwable $e) {
            return $this->row($platform->name, 'db', false, false, $e->getMessage());
        }
    }

    private function checkOmniVoice(): array
    {
        if (! config('media.omnivoice.enabled')) {
            return $this->row('OmniVoice', 'config', true, false, 'Disabled by flag');
        }
        $ok = $this->omniVoice->health();

        return $this->row('OmniVoice', 'local service', $ok, false, $ok ? 'healthy at ' . config('media.omnivoice.base_url') : 'unreachable — audio generation degrades gracefully');
    }

    private function checkOpenMontage(): array
    {
        if (! config('media.openmontage.enabled')) {
            return $this->row('OpenMontage', 'config', true, false, 'Disabled (VIDEO_GEN_ENABLED=false)');
        }
        $path = (string) config('media.openmontage.path');
        $ok = is_dir($path) && is_file($path . '/Makefile');

        return $this->row('OpenMontage', 'local install', $ok, false, $ok ? "installed at {$path}" : "not installed at {$path}");
    }

    /** @return array<int, array> */
    private function telegramChecks(): array
    {
        $rows = [];
        foreach (Business::where('is_active', true)->get() as $business) {
            if ($this->credentials->source('TELEGRAM_BOT_TOKEN', $business->id) !== 'business') {
                continue;
            }
            $token = $this->credentials->retrieve('TELEGRAM_BOT_TOKEN', $business->id);
            try {
                $resp = Http::timeout(10)->get("https://api.telegram.org/bot{$token}/getMe");
                $ok   = $resp->successful() && $resp->json('ok') === true;
                $rows[] = $this->row("Telegram ({$business->name})", 'db', $ok, false, $ok ? '@' . $resp->json('result.username') : 'getMe failed');
            } catch (\Throwable $e) {
                $rows[] = $this->row("Telegram ({$business->name})", 'db', false, false, $e->getMessage());
            }
        }

        return $rows;
    }

    /** Presence-only: social app credentials are OAuth-verified elsewhere. */
    private function socialAppPresence(): array
    {
        $map = [
            'instagram' => 'SOCIAL_INSTAGRAM_CLIENT_ID',
            'facebook'  => 'SOCIAL_FACEBOOK_CLIENT_ID',
            'linkedin'  => 'SOCIAL_LINKEDIN_CLIENT_ID',
            'twitter'   => 'SOCIAL_TWITTER_CLIENT_ID',
            'tiktok'    => 'SOCIAL_TIKTOK_CLIENT_KEY',
            'youtube'   => 'SOCIAL_YOUTUBE_CLIENT_ID',
        ];
        $rows = [];
        foreach ($map as $platform => $envKey) {
            $present = (bool) ($this->credentials->retrieve($envKey, null) ?? $this->credentials->retrieveAnyStored($envKey));
            $rows[] = $this->row('Social app: ' . ucfirst($platform), $present ? 'db' : 'missing', true, false, $present ? 'credentials present (verify via Social → Credentials)' : 'not configured');
        }

        return $rows;
    }

    private function row(string $provider, string $source, bool $ok, bool $required, string $detail): array
    {
        return compact('provider', 'source', 'ok', 'required', 'detail');
    }
}
