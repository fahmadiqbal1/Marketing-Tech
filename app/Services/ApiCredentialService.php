<?php

namespace App\Services;

use App\Models\ApiCredential;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Multi-tenant API credential storage.
 *
 * Lookup precedence in retrieve($envKey, $businessId):
 *   1. business-specific override (business_id = $businessId)
 *   2. platform default (business_id IS NULL)
 *   3. env($envKey)
 *
 * Cache key includes business_id so tenant lookups don't collide.
 */
class ApiCredentialService
{
    private const CACHE_TTL = 300; // 5 minutes

    /**
     * Env-key prefixes that are platform infrastructure, not a tenant secret:
     * the core LLM providers plus any custom-platform key (CUSTOM_*). Used to
     * decide whether an orphaned/purged-tenant credential should be re-scoped
     * to platform level instead of deleted (see TenantPurgeService::purge and
     * the `credentials:rescope-orphans` command) — a tenant purge must never
     * take the platform's only copy of an Anthropic/OpenAI/Gemini/custom key
     * down with it.
     */
    private const CORE_PROVIDER_PREFIXES = ['ANTHROPIC_', 'OPENAI_', 'GEMINI_', 'CUSTOM_'];

    public static function isCoreProviderEnvKey(string $envKey): bool
    {
        foreach (self::CORE_PROVIDER_PREFIXES as $prefix) {
            if (str_starts_with($envKey, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private static function cacheKey(string $envKey, ?string $businessId): string
    {
        return 'api_cred:' . ($businessId ?? 'platform') . ':' . $envKey;
    }

    /**
     * Resolve the business_id to use when one isn't passed explicitly.
     * Uses the authenticated user's business if available, else null (platform).
     */
    private function currentBusinessId(): ?string
    {
        if (Auth::check() && Auth::user()->business_id) {
            return Auth::user()->business_id;
        }
        return null;
    }

    /**
     * Store an API key (encrypted).
     * Default $businessId behavior:
     *   - 'auto' (default): uses the authenticated user's business (null if unauthed).
     *   - null: explicitly platform-default.
     *   - uuid string: that specific business.
     */
    public function store(string $provider, string $envKey, string $plainValue, string|null $businessId = 'auto'): void
    {
        if ($businessId === 'auto') {
            $businessId = $this->currentBusinessId();
        }

        ApiCredential::updateOrCreate(
            ['business_id' => $businessId, 'provider' => $provider, 'env_key' => $envKey],
            [
                'encrypted_value' => Crypt::encryptString($plainValue),
                'is_valid'        => true,
                'validated_at'    => null,
            ]
        );

        Cache::forget(self::cacheKey($envKey, $businessId));
    }

    /**
     * Retrieve a plain-text API key with tenant override + platform fallback + env fallback.
     * Pass $businessId = null to look up only the platform default.
     * Pass $businessId = 'auto' (default) to use the authenticated user's business.
     */
    public function retrieve(string $envKey, string|null $businessId = 'auto'): ?string
    {
        if ($businessId === 'auto') {
            $businessId = $this->currentBusinessId();
        }

        // Try business override first
        if ($businessId !== null) {
            $businessValue = Cache::remember(
                self::cacheKey($envKey, $businessId),
                self::CACHE_TTL,
                fn () => $this->lookupInDb($envKey, $businessId)
            );
            if ($businessValue !== null) {
                return $businessValue;
            }
        }

        // Fall back to platform default
        $platformValue = Cache::remember(
            self::cacheKey($envKey, null),
            self::CACHE_TTL,
            fn () => $this->lookupInDb($envKey, null)
        );
        if ($platformValue !== null) {
            return $platformValue;
        }

        // Final fallback: environment variable
        return $this->fromEnvironment($envKey);
    }

    /**
     * The one place a credential is read from the environment. The key name is dynamic (any
     * integration, any operator-registered custom platform), so it cannot live in config/.
     * Consequence worth knowing: once `config:cache` is on, the dotenv file is no longer loaded,
     * so this only sees variables set in the REAL process environment (systemd/docker). In
     * production the dashboard-saved DB credential is the source of truth; this is the dev/CI
     * fallback.
     */
    private function fromEnvironment(string $envKey): ?string
    {
        return env($envKey) ?: null;
    }

    private function lookupInDb(string $envKey, ?string $businessId): ?string
    {
        try {
            $credential = ApiCredential::forBusiness($businessId)
                ->where('env_key', $envKey)
                ->where('is_valid', true)
                ->first();

            if ($credential) {
                return Crypt::decryptString($credential->encrypted_value);
            }
        } catch (\Throwable $e) {
            Log::warning("[ApiCredentialService] decrypt failed for {$envKey} (business={$businessId}): " . $e->getMessage());
        }

        return null;
    }

    /**
     * Most-recently-updated VALID stored value for an env key, across all
     * businesses (business-scoped or platform). Skips the env fallback entirely.
     *
     * Background jobs run with no auth, so retrieve('auto') can't see a tenant's
     * saved key and falls through to the (often stale) env var. This lets such
     * jobs use a real saved key instead. Returns null if nothing is stored.
     */
    public function retrieveAnyStored(string $envKey): ?string
    {
        try {
            $credential = ApiCredential::where('env_key', $envKey)
                ->where('is_valid', true)
                ->orderByRaw('business_id IS NULL')      // prefer business-scoped over platform
                ->orderByDesc('updated_at')
                ->first();
            if ($credential) {
                return Crypt::decryptString($credential->encrypted_value);
            }
        } catch (\Throwable $e) {
            Log::warning("[ApiCredentialService] retrieveAnyStored failed for {$envKey}: " . $e->getMessage());
        }
        return null;
    }

    /**
     * Whether the requested credential exists (considering override + platform + env).
     */
    public function exists(string $envKey, string|null $businessId = 'auto'): bool
    {
        return ! empty($this->retrieve($envKey, $businessId));
    }

    /**
     * Where the value comes from: 'business' | 'platform' | 'env' | 'missing'.
     * Useful for the settings UI ("Using platform default — override?").
     */
    public function source(string $envKey, string|null $businessId = 'auto'): string
    {
        if ($businessId === 'auto') {
            $businessId = $this->currentBusinessId();
        }

        if ($businessId !== null && $this->lookupInDb($envKey, $businessId) !== null) {
            return 'business';
        }
        if ($this->lookupInDb($envKey, null) !== null) {
            return 'platform';
        }
        if ($this->fromEnvironment($envKey) !== null) {
            return 'env';
        }
        return 'missing';
    }

    /**
     * Mark a credential invalid (e.g. after a 401 from the platform API).
     */
    public function invalidate(string $envKey, ?string $businessId = null): void
    {
        ApiCredential::forBusiness($businessId)
            ->where('env_key', $envKey)
            ->update(['is_valid' => false]);
        Cache::forget(self::cacheKey($envKey, $businessId));
    }

    /**
     * Remove a credential entirely. Use when a user wants to drop their
     * business override and fall back to the platform default.
     */
    public function forget(string $envKey, ?string $businessId = null): void
    {
        ApiCredential::forBusiness($businessId)
            ->where('env_key', $envKey)
            ->delete();
        Cache::forget(self::cacheKey($envKey, $businessId));
    }

    /**
     * List stored credentials (values masked).
     * Pass $businessId = null to list platform defaults only.
     */
    public function list(string|null $businessId = 'auto'): array
    {
        if ($businessId === 'auto') {
            $businessId = $this->currentBusinessId();
        }

        return ApiCredential::forBusiness($businessId)
            ->get(['provider', 'env_key', 'business_id', 'is_valid', 'validated_at', 'updated_at'])
            ->toArray();
    }
}
