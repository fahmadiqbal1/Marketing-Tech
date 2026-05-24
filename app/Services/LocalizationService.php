<?php

namespace App\Services;

use App\Models\Business;

/**
 * Resolves per-business + per-platform language directives that get injected
 * into agent system prompts via PromptTemplateService.
 *
 * Language codes:
 *   en              English only
 *   ur              Urdu only (Nastaliq script)
 *   en_ur           English with Urdu phrases (Nastaliq) interspersed naturally
 *   roman_ur        Roman Urdu (Urdu in Latin script)
 *   en_roman_ur     English with Roman Urdu phrases interspersed
 *
 * Override per business via Business->settings['content_languages']:
 *   { "linkedin": "en", "facebook": "en_ur", "instagram": "en_roman_ur", ... }
 */
class LocalizationService
{
    /**
     * Sensible defaults — tuned for South Asian SaaS context.
     * Override per-business via the settings UI.
     */
    public const DEFAULTS = [
        'linkedin'  => 'en',
        'facebook'  => 'en_ur',
        'instagram' => 'en_roman_ur',
        'twitter'   => 'en',
        'tiktok'    => 'roman_ur_en',
        'youtube'   => 'en',
        'default'   => 'en',
    ];

    /**
     * Human-friendly directive text injected into the agent system prompt.
     * Keyed by language code.
     */
    private const DIRECTIVES = [
        'en'           => 'Write in clear, professional English.',
        'ur'           => 'Urdu میں لکھیں (Nastaliq script). Tone اور grammar conversational اور relatable رکھیں.',
        'en_ur'        => 'Write primarily in English with naturally interspersed Urdu phrases in Nastaliq script. This bilingual style is common and effective in Pakistan — don\'t translate every phrase, let the Urdu add warmth and cultural connection where it feels natural.',
        'roman_ur'     => 'Roman Urdu mein likhein (Urdu using Latin alphabet). Casual, conversational, jaise WhatsApp ya Instagram pe friends se baat karte hain.',
        'en_roman_ur'  => 'Write primarily in English with naturally interspersed Roman Urdu phrases (Urdu written in Latin alphabet). Casual, conversational tone — common for younger Pakistani audiences on Instagram and TikTok.',
        'roman_ur_en'  => 'Write primarily in Roman Urdu (Urdu in Latin alphabet) with English phrases interspersed. Highly local, casual, scroll-stopping. Common on TikTok in Pakistan.',
    ];

    /**
     * Get the language code for a (business, platform) pair, falling back to defaults.
     */
    public function codeFor(?Business $business, string $platform): string
    {
        $platform = strtolower($platform);
        $businessOverrides = (array) ($business?->settings['content_languages'] ?? []);

        return $businessOverrides[$platform]
            ?? $businessOverrides['default']
            ?? self::DEFAULTS[$platform]
            ?? self::DEFAULTS['default'];
    }

    /**
     * Get the prompt-ready directive for a (business, platform) pair.
     */
    public function directiveFor(?Business $business, string $platform): string
    {
        $code = $this->codeFor($business, $platform);
        return self::DIRECTIVES[$code] ?? self::DIRECTIVES['en'];
    }

    /**
     * Multi-platform directive block, for prompts that may produce
     * content for several platforms in one run (e.g. the calendar planner).
     */
    public function combinedDirective(?Business $business, array $platforms): string
    {
        $platforms = array_map('strtolower', $platforms);
        $lines = ['Language guidance per platform:'];

        foreach ($platforms as $p) {
            $code = $this->codeFor($business, $p);
            $dir  = self::DIRECTIVES[$code] ?? self::DIRECTIVES['en'];
            $lines[] = "- {$p}: {$dir}";
        }
        return implode("\n", $lines);
    }

    /**
     * Whether a code is one we know how to render.
     */
    public function isKnownCode(string $code): bool
    {
        return array_key_exists($code, self::DIRECTIVES);
    }

    /**
     * All supported codes — useful for UI dropdowns.
     */
    public static function allCodes(): array
    {
        return array_keys(self::DIRECTIVES);
    }
}
