<?php

namespace App\Services;

use App\Models\Business;
use App\Services\AI\AnthropicService;
use Illuminate\Support\Facades\Log;

/**
 * Per-business compliance evaluation for generated content.
 *
 * Each business declares a compliance domain on settings['compliance_domain']
 * (e.g., 'healthcare_pk'). Built-in rule sets check for industry-specific
 * red flags. Two layers: deterministic regex/keyword + LLM nuance check.
 *
 * Result is attached to ContentCalendar metadata; approval cards in Telegram
 * surface the issues so the owner sees them before tapping ✅.
 *
 * Severity levels:
 *   high   = block / require owner override
 *   medium = warn loudly on the approval card
 *   low    = annotate on the card, owner can ignore
 */
class ComplianceFilterService
{
    /** Built-in rule packs. Add new domains here. */
    private const DOMAINS = [
        'healthcare_pk' => [
            'label'   => 'Healthcare — Pakistan (PMC)',
            'highRegex' => [
                '/\\b(guaranteed?\\s+cure|100\\s*%\\s+effective|miracle\\s+cure|permanent(?:ly)?\\s+cure|complete\\s+cure)\\b/i',
                '/\\b(no\\s+side\\s+effects?|side\\s+effect[- ]?free)\\b/i',
                '/\\b(better\\s+than\\s+(doctor|hospital|surgery|medicine))\\b/i',
                // Promoting prescription drugs by brand to general public
                '/\\b(amoxicillin|tramadol|alprazolam|xanax|clonazepam|adderall|oxycodone|morphine|prednisone|warfarin)\\b/i',
            ],
            'mediumRegex' => [
                '/\\bbefore\\s*[\\/&]?\\s*after\\b/i',
                '/\\bbest\\s+(clinic|doctor|treatment|hospital)\\s+in\\s+(pakistan|punjab|faisalabad|lahore|karachi|islamabad)\\b/i',
                '/\\b(rs\\.?|pkr|price|discount|off|sale)\\s*\\d+/i', // pricing in healthcare ads — PMC requires care
                '/\\b(any\\s+disease|cures\\s+(everything|all))\\b/i',
            ],
            'lowRegex' => [
                '/\\b(testimonial|patient\\s+story|review)\\b/i',  // need disclaimers
            ],
            'llmExtraInstructions' =>
                "PMC (Pakistan Medical Commission) advertising guidelines: no guarantees of cure, "
                . "no superlative claims without evidence, no direct marketing of prescription drugs to the general public, "
                . "before/after photos require a 'results may vary' disclaimer, no comparative claims about other doctors/clinics.",
        ],

        'general' => [
            'label'   => 'General (light)',
            'highRegex'   => [],
            'mediumRegex' => [],
            'lowRegex'    => [],
            'llmExtraInstructions' => 'Flag misleading or deceptive claims, undisclosed sponsorships, and obvious violations of platform community standards.',
        ],
    ];

    public function __construct(private readonly AnthropicService $anthropic) {}

    /**
     * Evaluate one piece of content. Returns an array:
     *   [
     *     'passed'    => bool,
     *     'severity'  => 'none' | 'low' | 'medium' | 'high',
     *     'issues'    => [['severity' => ..., 'rule' => ..., 'matched' => ...], ...],
     *     'domain'    => string,
     *     'used_llm'  => bool,
     *   ]
     */
    public function evaluate(string $content, ?Business $business, string $platform = 'general'): array
    {
        $domain   = $this->resolveDomain($business);
        $rulePack = self::DOMAINS[$domain] ?? self::DOMAINS['general'];
        $issues   = [];

        // ── Layer 1: regex (deterministic, no API cost) ────────────────
        foreach (['high' => 'highRegex', 'medium' => 'mediumRegex', 'low' => 'lowRegex'] as $sev => $key) {
            foreach (($rulePack[$key] ?? []) as $pattern) {
                if (preg_match($pattern, $content, $m)) {
                    $issues[] = [
                        'severity' => $sev,
                        'rule'     => 'pattern',
                        'matched'  => $m[0] ?? null,
                    ];
                }
            }
        }

        // ── Layer 2: LLM nuance check (optional, only for short content) ─
        $usedLlm = false;
        if (mb_strlen($content) <= 2000) {
            try {
                // Bind tenant before LLM check so queue jobs use the right API key.
                if ($business?->id) {
                    $this->anthropic->forBusiness($business->id);
                }
                $llmIssues = $this->llmCheck($content, $platform, $rulePack);
                foreach ($llmIssues as $issue) {
                    $issues[] = $issue + ['rule' => 'llm'];
                }
                $usedLlm = true;
            } catch (\Throwable $e) {
                Log::warning('[ComplianceFilter] LLM check failed; falling back to regex-only', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $sevRanks = ['none' => 0, 'low' => 1, 'medium' => 2, 'high' => 3];
        $topSev = 'none';
        foreach ($issues as $i) {
            if (($sevRanks[$i['severity']] ?? 0) > $sevRanks[$topSev]) {
                $topSev = $i['severity'];
            }
        }

        return [
            'passed'   => $topSev !== 'high',
            'severity' => $topSev,
            'issues'   => $issues,
            'domain'   => $domain,
            'used_llm' => $usedLlm,
        ];
    }

    private function resolveDomain(?Business $business): string
    {
        $declared = (string) ($business?->settings['compliance_domain'] ?? 'general');
        return array_key_exists($declared, self::DOMAINS) ? $declared : 'general';
    }

    private function llmCheck(string $content, string $platform, array $rulePack): array
    {
        $extra = $rulePack['llmExtraInstructions'] ?? '';
        $system = "You are a compliance reviewer for social-media content.\n"
                . "{$extra}\n\n"
                . "Return JSON: a list of issues found. Each issue: severity (low/medium/high), why (short reason). "
                . "Return an empty list if compliant.";

        $resp = $this->anthropic->chat(
            messages: [
                ['role' => 'user', 'content' => "Platform: {$platform}\n\nContent:\n\"\"\"\n{$content}\n\"\"\""],
            ],
            model: 'claude-haiku-4-5-20251001',
            systemPrompt: $system,
            maxTokens: 600,
            temperature: 0.0,
            jsonSchema: [
                'name'   => 'compliance_issues',
                'schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'issues' => [
                            'type'  => 'array',
                            'items' => [
                                'type'       => 'object',
                                'properties' => [
                                    'severity' => ['type' => 'string', 'enum' => ['low', 'medium', 'high']],
                                    'why'      => ['type' => 'string'],
                                ],
                                'required'             => ['severity', 'why'],
                                'additionalProperties' => false,
                            ],
                        ],
                    ],
                    'required'             => ['issues'],
                    'additionalProperties' => false,
                ],
            ],
        );

        return $resp['issues'] ?? [];
    }

    /** Domain choices for the UI dropdown. */
    public static function availableDomains(): array
    {
        $out = [];
        foreach (self::DOMAINS as $code => $cfg) {
            $out[$code] = $cfg['label'];
        }
        return $out;
    }
}
