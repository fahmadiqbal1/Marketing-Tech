<?php

namespace App\Services\AI;

use Illuminate\Support\Facades\Log;

/**
 * Tier-aware AI dispatch. Agent jobs ask for a TIER ('cheap' | 'standard' |
 * 'creative' | 'vision') instead of hardcoding a provider + model. This service
 * resolves the tier from config/ai_tiers.php and routes the call to the correct
 * backend, preserving per-tenant API key binding.
 *
 *   anthropic        → AnthropicService (per-tenant key via forBusiness)
 *   openai / custom: → AIRouter (handles OpenAI + any OpenAI-compatible custom
 *                      platform such as Grok or a local Ollama)
 *
 * Switching providers is a config/env change only — no job code changes.
 */
class AiTierService
{
    private ?string $businessId = null;

    public function __construct(
        private readonly AnthropicService $anthropic,
        private readonly AIRouter         $router,
    ) {}

    /** Bind a tenant so Anthropic-tier calls use the business's saved key. */
    public function forBusiness(?string $businessId): self
    {
        $this->businessId = $businessId;
        return $this;
    }

    /** Resolve a tier name → ['provider' => ..., 'model' => ...]. */
    public function resolve(string $tier): array
    {
        $cfg = config("ai_tiers.{$tier}");
        if (! is_array($cfg) || empty($cfg['model'])) {
            // Unknown tier → fall back to creative so we never hard-fail a job.
            Log::warning("[AiTier] unknown tier '{$tier}', falling back to creative");
            $cfg = config('ai_tiers.creative');
        }
        return ['provider' => $cfg['provider'] ?? 'anthropic', 'model' => $cfg['model']];
    }

    /**
     * Structured (or plain) chat for a tier. Same return contract as
     * AnthropicService::chat — when $jsonSchema is given, returns the decoded
     * structured array; otherwise the raw provider response.
     */
    public function chat(
        string  $tier,
        array   $messages,
        string  $systemPrompt = '',
        int     $maxTokens     = 4000,
        ?float  $temperature   = 0.7,
        ?array  $jsonSchema    = null,
        array   $tools         = [],
    ): array {
        ['provider' => $provider, 'model' => $model] = $this->resolve($tier);

        if ($provider === 'anthropic') {
            $this->anthropic->forBusiness($this->businessId);
            // Tools come in OpenAI function format; Anthropic needs input_schema.
            return $this->anthropic->chat(
                messages:     $messages,
                model:        $model,
                systemPrompt: $systemPrompt,
                tools:        $tools ? $this->router->convertToolsForAnthropic($tools) : [],
                maxTokens:    $maxTokens,
                temperature:  $temperature,
                jsonSchema:   $jsonSchema,
            );
        }

        // openai / custom:<Name> → AIRouter (multi-provider, custom platforms).
        // AIRouter converts OpenAI-format tools for Anthropic-backed fallbacks itself.
        return $this->router->chat(
            messages:    $messages,
            model:       $model,
            maxTokens:   $maxTokens,
            temperature: $temperature ?? 0.7,
            system:      $systemPrompt,
            tools:       $tools,
            provider:    $provider,
            jsonSchema:  $jsonSchema,
        );
    }

    /** Which model a tier currently resolves to (for logging / cost notes). */
    public function modelFor(string $tier): string
    {
        return $this->resolve($tier)['model'];
    }
}
