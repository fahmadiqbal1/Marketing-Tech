<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class CustomAiPlatform extends Model
{
    use HasUuids;

    protected $fillable = [
        'name',
        'website_url',
        'api_base_url',
        'default_model',
        'api_key_env',
        'auth_type',
        'auth_header',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /**
     * Resolve this platform's API key in a config:cache-safe way.
     *
     * Precedence (handled inside ApiCredentialService::retrieve):
     *   1. per-business DB credential  2. platform-default DB credential
     *   3. environment variable (legacy fallback).
     *
     * Using this instead of raw env($api_key_env) ensures custom-platform keys
     * still resolve after `php artisan config:cache`, when the .env file is no
     * longer loaded into the request environment.
     */
    public function resolveApiKey(string|null $businessId = 'auto'): string
    {
        if (empty($this->api_key_env)) {
            return '';
        }

        return (string) (app(\App\Services\ApiCredentialService::class)
            ->retrieve($this->api_key_env, $businessId) ?? '');
    }
}
