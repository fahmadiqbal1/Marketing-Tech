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
        'ELEVENLABS_API_KEY',
        'REPLICATE_API_TOKEN',
    ];

    /** Provider mapping for secrets */
    private const PROVIDER_MAP = [
        'OPENAI_API_KEY'     => 'openai',
        'ANTHROPIC_API_KEY'  => 'anthropic',
        'GEMINI_API_KEY'     => 'gemini',
        'ELEVENLABS_API_KEY' => 'elevenlabs',
        'REPLICATE_API_TOKEN'=> 'replicate',
    ];

    private string $envPath;

    public function __construct(private readonly ApiCredentialService $credentials)
    {
        $this->envPath = base_path('.env');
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
            'ELEVENLABS_API_KEY'  => $this->maskOrEmpty('ELEVENLABS_API_KEY'),
            'REPLICATE_API_TOKEN' => $this->maskOrEmpty('REPLICATE_API_TOKEN'),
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
        $nonSecretAllowed = [
            'APP_URL', 'APP_DEBUG', 'APP_ENV',
            'QUEUE_CONNECTION', 'CACHE_STORE',
        ];

        $data = $request->only(array_merge($secretFields, $nonSecretAllowed));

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
