<?php

namespace App\Http\Controllers;

use App\Services\ApiCredentialService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

class SettingsController extends Controller
{
    /**
     * Fields that ARE API secrets → stored in DB (never written to .env).
     * Telegram bot lifecycle is per-business and lives in TelegramController.
     */
    private const SECRET_FIELDS = [
        'OPENAI_API_KEY',
        'ANTHROPIC_API_KEY',
        'GEMINI_API_KEY',
        'OMNIVOICE_TOKEN',
    ];

    /**
     * Deployment-wide settings, written to the shared environment file. They
     * affect every client, so only a platform operator (superadmin) may change
     * them. A client owner saving their own API keys posts these fields too, so
     * they are ignored rather than rejected.
     */
    private const DEPLOYMENT_FIELDS = [
        'APP_URL', 'APP_DEBUG', 'APP_ENV',
        'QUEUE_CONNECTION', 'CACHE_STORE',
        'OMNIVOICE_BASE_URL', 'VIDEO_GEN_ENABLED',
    ];

    /** Provider mapping for secrets */
    private const PROVIDER_MAP = [
        'OPENAI_API_KEY'    => 'openai',
        'ANTHROPIC_API_KEY' => 'anthropic',
        'GEMINI_API_KEY'    => 'gemini',
        'OMNIVOICE_TOKEN'   => 'omnivoice',
    ];

    /** Mail (SMTP) settings — managed from the dashboard, stored platform-wide in DB. */
    private const MAIL_FIELDS = [
        'MAIL_MAILER', 'MAIL_HOST', 'MAIL_PORT', 'MAIL_USERNAME', 'MAIL_PASSWORD',
        'MAIL_ENCRYPTION', 'MAIL_FROM_ADDRESS', 'MAIL_FROM_NAME',
    ];

    /** Payment-gateway settings (Stripe / PingPong / manual). */
    private const PAYMENT_FIELDS = [
        'BILLING_GATEWAY',
        'STRIPE_KEY', 'STRIPE_SECRET', 'STRIPE_WEBHOOK_SECRET',
        'PINGPONG_MERCHANT_ID', 'PINGPONG_API_KEY', 'PINGPONG_API_SECRET', 'PINGPONG_WEBHOOK_SECRET',
    ];

    /** Fields masked on read and skipped on save when the value is still a mask. */
    private const INTEGRATION_SECRETS = [
        'MAIL_PASSWORD', 'STRIPE_SECRET', 'STRIPE_WEBHOOK_SECRET',
        'PINGPONG_API_KEY', 'PINGPONG_API_SECRET', 'PINGPONG_WEBHOOK_SECRET',
    ];

    private string $envPath;

    public function __construct(private readonly ApiCredentialService $credentials)
    {
        $this->envPath = app()->environmentFilePath();
    }

    public function index()
    {
        return view('settings');
    }

    public function show(): JsonResponse
    {
        // Read the active runtime configuration via config() rather than env() so the
        // values shown are accurate even after `php artisan config:cache` (when the
        // .env file is no longer loaded). This reflects what the app is actually using.
        $conn = (string) config('database.default');

        return response()->json([
            'APP_URL' => (string) config('app.url', ''),
            'APP_DEBUG' => (bool) config('app.debug', false),
            'APP_ENV' => (string) config('app.env', 'local'),
            'OPENAI_API_KEY'      => $this->maskOrEmpty('OPENAI_API_KEY'),
            'ANTHROPIC_API_KEY'   => $this->maskOrEmpty('ANTHROPIC_API_KEY'),
            'GEMINI_API_KEY'      => $this->maskOrEmpty('GEMINI_API_KEY'),
            // Local media services (self-hosted — no third-party key to mask
            // except the optional remote-backend bearer token).
            'OMNIVOICE_BASE_URL'  => (string) config('media.omnivoice.base_url', 'http://127.0.0.1:3900'),
            'OMNIVOICE_TOKEN'     => $this->maskOrEmpty('OMNIVOICE_TOKEN'),
            'VIDEO_GEN_ENABLED'   => (bool) config('media.openmontage.enabled', false),
            'DB_CONNECTION'     => $conn,
            'DB_HOST' => (string) config("database.connections.{$conn}.host", ''),
            'DB_PORT' => (string) config("database.connections.{$conn}.port", ''),
            'DB_DATABASE' => (string) config("database.connections.{$conn}.database", ''),
            'DB_USERNAME' => (string) config("database.connections.{$conn}.username", ''),
            'QUEUE_CONNECTION' => (string) config('queue.default', 'sync'),
            'CACHE_STORE' => (string) config('cache.default', 'file'),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $secretFields = self::SECRET_FIELDS;
        $allowed = $request->user()->isSuperAdmin()
            ? array_merge($secretFields, self::DEPLOYMENT_FIELDS)
            : $secretFields;

        $data = $request->only($allowed);

        if (empty($data)) {
            return response()->json(['error' => 'No valid fields provided'], 422);
        }

        $warnings = [];

        foreach ($secretFields as $field) {
            if (! isset($data[$field]) || str_contains((string) $data[$field], '****')) {
                unset($data[$field]);

                continue;
            }

            try {
                $provider = self::PROVIDER_MAP[$field] ?? 'other';
                $this->credentials->store($provider, $field, (string) $data[$field]);
            } catch (\Throwable $e) {
                $warnings[] = "Unable to store {$field} in the database: {$e->getMessage()}";
                Log::warning('Settings secret save failed', ['field' => $field, 'error' => $e->getMessage()]);
            }

            unset($data[$field]);
        }

        if (! empty($data) && file_exists($this->envPath)) {
            $env = file_get_contents($this->envPath);

            foreach ($data as $key => $value) {
                if (str_contains((string) $value, '****')) {
                    continue;
                }

                $escaped = $this->escapeEnvValue((string) $value);

                if (preg_match("/^{$key}=/m", $env)) {
                    $env = preg_replace("/^{$key}=.*/m", "{$key}={$escaped}", $env);
                } else {
                    $env .= "\n{$key}={$escaped}";
                }
            }

            file_put_contents($this->envPath, $env);
        }

        try {
            Artisan::call('config:clear');
        } catch (\Throwable $e) {
            $warnings[] = 'Configuration was saved, but the config cache could not be cleared.';
            Log::warning('config:clear failed after settings update', ['error' => $e->getMessage()]);
        }

        return response()->json([
            'saved' => true,
            'warnings' => $warnings,
        ]);
    }

    /** Current Mail + Payment integration config (secrets masked). */
    public function integrations(): JsonResponse
    {
        $out = [];
        foreach (array_merge(self::MAIL_FIELDS, self::PAYMENT_FIELDS) as $key) {
            $val = (string) ($this->credentials->retrieve($key, null) ?? '');
            $out[$key] = in_array($key, self::INTEGRATION_SECRETS, true) ? $this->mask($val) : $val;
        }
        // Sensible defaults for selectors when nothing saved yet.
        $out['BILLING_GATEWAY'] = $out['BILLING_GATEWAY'] ?: (string) config('billing.gateway', 'manual');
        $out['MAIL_MAILER']     = $out['MAIL_MAILER'] ?: (string) config('mail.default', 'smtp');

        return response()->json($out);
    }

    /** Save Mail + Payment integration config (platform-wide, DB-backed). */
    public function saveIntegrations(Request $request): JsonResponse
    {
        $allowed = array_merge(self::MAIL_FIELDS, self::PAYMENT_FIELDS);
        $data = $request->only($allowed);
        $warnings = [];

        foreach ($data as $key => $value) {
            if ($value === null) {
                continue;
            }
            // Don't overwrite a stored secret with its masked placeholder.
            if (in_array($key, self::INTEGRATION_SECRETS, true) && str_contains((string) $value, '****')) {
                continue;
            }
            try {
                // businessId = null → platform-wide; IntegrationCredentialServiceProvider
                // bridges these onto config(mail.*)/config(services.*) at boot.
                $this->credentials->store('integration', $key, (string) $value, null);
            } catch (\Throwable $e) {
                $warnings[] = "Could not save {$key}: {$e->getMessage()}";
                Log::warning('Integration setting save failed', ['field' => $key, 'error' => $e->getMessage()]);
            }
        }

        try {
            Artisan::call('config:clear');
        } catch (\Throwable $e) {
            $warnings[] = 'Saved, but the config cache could not be cleared automatically.';
        }

        return response()->json(['saved' => true, 'warnings' => $warnings]);
    }

    private function maskOrEmpty(string $envKey): string
    {
        $value = $this->credentials->retrieve($envKey) ?? '';

        return $this->mask($value);
    }

    private function mask(string $value): string
    {
        if (empty($value) || $value === 'null') {
            return '';
        }
        $len = strlen($value);
        if ($len <= 8) {
            return str_repeat('*', $len);
        }

        return substr($value, 0, 4).str_repeat('*', $len - 8).substr($value, -4);
    }

    private function escapeEnvValue(string $value): string
    {
        if (preg_match('/\s/', $value) || str_contains($value, '"')) {
            return '"'.addslashes($value).'"';
        }

        return $value ?: 'null';
    }
}
