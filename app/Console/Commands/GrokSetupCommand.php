<?php

namespace App\Console\Commands;

use App\Models\CustomAiPlatform;
use App\Services\ApiCredentialService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Register Grok (xAI) as a custom OpenAI-compatible platform and (optionally)
 * save the API key. Once this runs, the dashboard's "Custom Platforms" + test
 * connection flow knows about Grok, and AIRouter routes calls to api.x.ai/v1.
 *
 *   php artisan grok:setup --register-only
 *   php artisan grok:setup --api-key=xai-... [--model=grok-3-mini]
 *
 * To use Grok for cheap/standard tiers, set in .env:
 *   AI_TIER_CHEAP_PROVIDER=custom:Grok
 *   AI_TIER_CHEAP_MODEL=grok-3-mini
 *   AI_TIER_STANDARD_PROVIDER=custom:Grok
 *   AI_TIER_STANDARD_MODEL=grok-3-mini
 * Then: php artisan config:clear && php artisan horizon:terminate.
 */
class GrokSetupCommand extends Command
{
    protected $signature = 'grok:setup
        {--api-key= : Your xAI Grok API key (xai-... or sk-...)}
        {--model=grok-3-mini : Default model for Grok}
        {--register-only : Only register the platform, do not save a key}';

    protected $description = 'Register Grok (xAI) as a custom AI platform and optionally save + validate your API key.';

    public function handle(ApiCredentialService $creds): int
    {
        $model = (string) $this->option('model');

        // 1. Register / update the Grok platform record (idempotent).
        $platform = CustomAiPlatform::updateOrCreate(
            ['name' => 'Grok'],
            [
                'website_url'   => 'https://x.ai',
                'api_base_url'  => 'https://api.x.ai/v1',
                'default_model' => $model,
                'api_key_env'   => 'XAI_API_KEY',
                'auth_type'     => 'bearer',
                'is_active'     => true,
            ]
        );
        $this->info("✓ Platform registered: Grok ({$platform->api_base_url}, default model {$platform->default_model})");

        if ($this->option('register-only')) {
            $this->printNextSteps($platform);
            return self::SUCCESS;
        }

        $apiKey = trim((string) $this->option('api-key'));
        if ($apiKey === '') {
            $this->warn("No --api-key provided. Re-run with --api-key=xai-... or save it via the dashboard.");
            $this->printNextSteps($platform);
            return self::SUCCESS;
        }

        // 2. Validate the key against Grok BEFORE saving — never persist an
        //    unverified credential.
        $this->line("Validating key against api.x.ai/v1/models …");
        try {
            $resp = Http::withToken($apiKey)->timeout(10)->get('https://api.x.ai/v1/models');
        } catch (\Throwable $e) {
            $this->error("Network error: " . $e->getMessage());
            return self::FAILURE;
        }
        if ($resp->failed()) {
            $this->error("xAI rejected the key — HTTP {$resp->status()}: " . ($resp->json('error.message') ?? $resp->body()));
            $this->warn("Key NOT saved. Verify at https://console.x.ai/team/default/api-keys");
            return self::FAILURE;
        }
        $models = $resp->json('data') ?? [];
        $available = collect($models)->pluck('id')->take(8)->implode(', ');
        $this->info("✓ Key valid — " . count($models) . " models available: {$available}…");

        // 3. Save platform-wide (business_id = null) so every business can use Grok
        //    via retrieveAnyStored. Per-business override still wins if set.
        $creds->store('Grok', 'XAI_API_KEY', $apiKey, null);
        $this->info("✓ Saved XAI_API_KEY (platform-wide).");

        $this->printNextSteps($platform);
        return self::SUCCESS;
    }

    private function printNextSteps(CustomAiPlatform $platform): void
    {
        $this->line('');
        $this->line('— NEXT STEPS —');
        $this->line('To make the bot use Grok for cheap+standard tiers (creative+vision stay on Anthropic for quality):');
        $this->line('');
        $this->line('  Add to .env:');
        $this->line("    AI_TIER_CHEAP_PROVIDER=custom:Grok");
        $this->line("    AI_TIER_CHEAP_MODEL={$platform->default_model}");
        $this->line("    AI_TIER_STANDARD_PROVIDER=custom:Grok");
        $this->line("    AI_TIER_STANDARD_MODEL={$platform->default_model}");
        $this->line('');
        $this->line('  Then reload:');
        $this->line('    php artisan config:clear && php artisan horizon:terminate');
        $this->line('');
        $this->line('Cost note: only the FREE Grok models cost $0. If you want a paid model, set MODEL accordingly.');
    }
}
