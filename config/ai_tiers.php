<?php

/**
 * AI task tiers — decouples "which model does this job use" from the job code.
 *
 * Every agent job asks for a TIER (cheap / standard / creative / vision), and
 * AiTierService resolves it to a concrete provider + model from this config.
 * Switching the whole platform from Anthropic to Grok (or a local Ollama) is
 * then a matter of changing these env vars — zero code changes.
 *
 * Cost intent:
 *   cheap     — classification, scoring, tagging, hashtags, dedupe decisions.
 *               High volume, low stakes. Use the cheapest capable model.
 *   standard  — planning, profile assessment, refinement. Needs solid
 *               reasoning but not top-tier creativity.
 *   creative  — final marketing copy the public actually sees. Quality is the
 *               product here; keep this on the best model while affordable.
 *   vision    — image understanding (equipment photos, setup videos).
 *
 * provider values: 'anthropic' (uses per-tenant Anthropic key via forBusiness),
 *                  'openai', or 'custom:<PlatformName>' for any OpenAI-compatible
 *                  endpoint registered in custom_ai_platforms (Grok, Ollama, etc).
 */
return [
    'cheap' => [
        'provider' => env('AI_TIER_CHEAP_PROVIDER', 'anthropic'),
        'model'    => env('AI_TIER_CHEAP_MODEL', 'claude-haiku-4-5-20251001'),
    ],
    'standard' => [
        'provider' => env('AI_TIER_STANDARD_PROVIDER', 'anthropic'),
        'model'    => env('AI_TIER_STANDARD_MODEL', 'claude-sonnet-4-6'),
    ],
    'creative' => [
        'provider' => env('AI_TIER_CREATIVE_PROVIDER', 'anthropic'),
        'model'    => env('AI_TIER_CREATIVE_MODEL', 'claude-sonnet-4-6'),
    ],
    'vision' => [
        'provider' => env('AI_TIER_VISION_PROVIDER', 'anthropic'),
        'model'    => env('AI_TIER_VISION_MODEL', 'claude-sonnet-4-6'),
    ],

    // Example: to move everything to Grok, set in .env —
    //   AI_TIER_CHEAP_PROVIDER=custom:Grok      AI_TIER_CHEAP_MODEL=grok-3-mini
    //   AI_TIER_STANDARD_PROVIDER=custom:Grok   AI_TIER_STANDARD_MODEL=grok-3
    //   AI_TIER_CREATIVE_PROVIDER=custom:Grok   AI_TIER_CREATIVE_MODEL=grok-4
    // and register a "Grok" custom platform (api_base_url https://api.x.ai/v1).
];
