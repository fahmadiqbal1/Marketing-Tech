<?php

namespace App\Services;

use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\ContentComplianceAssessment;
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
            'label' => 'Healthcare — Pakistan (PMC)',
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
            'llmExtraInstructions' => 'PMC (Pakistan Medical Commission) advertising guidelines: no guarantees of cure, '
                .'no superlative claims without evidence, no direct marketing of prescription drugs to the general public, '
                ."before/after photos require a 'results may vary' disclaimer, no comparative claims about other doctors/clinics.",
        ],

        'general' => [
            'label' => 'General (light)',
            'highRegex' => [],
            'mediumRegex' => [],
            'lowRegex' => [],
            'llmExtraInstructions' => 'Flag misleading or deceptive claims, undisclosed sponsorships, and obvious violations of platform community standards.',
        ],
    ];

    /**
     * Bump whenever DOMAINS' regex/LLM-instruction content changes meaningfully —
     * stamped onto every stored assessment (ADR-0002/G2-4) so a later review can
     * tell whether a "passed" result was judged against the current rules or a
     * since-changed rule pack.
     *
     * PUBLIC because SocialPublisher enforces it as a publish-time invariant:
     * an assessment made under an older rule pack is not proof under the
     * current one, so bumping this deliberately invalidates prior "passed"
     * results for regulated tenants and forces a re-check before anything
     * further goes out. That is the intended behaviour of a rule change.
     */
    public const RULE_PACK_VERSION = 1;

    public function __construct(private readonly AnthropicService $anthropic) {}

    /**
     * Evaluate one piece of content. Returns an array:
     *   [
     *     'passed'        => bool,
     *     'severity'      => 'none' | 'low' | 'medium' | 'high',
     *     'issues'        => [['severity' => ..., 'rule' => ..., 'matched' => ...], ...],
     *     'domain'        => string,
     *     'used_llm'      => bool,
     *     'indeterminate' => bool,
     *   ]
     */
    public function evaluate(string $content, ?Business $business, string $platform = 'general'): array
    {
        $domain = $this->resolveDomain($business);
        $rulePack = self::DOMAINS[$domain] ?? self::DOMAINS['general'];
        $issues = [];

        // ── Layer 1: regex (deterministic, no API cost) ────────────────
        foreach (['high' => 'highRegex', 'medium' => 'mediumRegex', 'low' => 'lowRegex'] as $sev => $key) {
            foreach (($rulePack[$key] ?? []) as $pattern) {
                if (preg_match($pattern, $content, $m)) {
                    $issues[] = [
                        'severity' => $sev,
                        'rule' => 'pattern',
                        'matched' => $m[0] ?? null,
                    ];
                }
            }
        }

        // ── Layer 2: LLM nuance check (optional, only for short content) ─
        $usedLlm = false;
        $indeterminate = false;
        $isRegulated = $domain !== 'general';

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
                Log::warning('[ComplianceFilter] LLM check failed', [
                    'error' => $e->getMessage(),
                    'domain' => $domain,
                    'regulated' => $isRegulated,
                ]);
                // A regulated domain (healthcare_pk etc.) declared its own
                // rule pack because regex alone is known insufficient for it —
                // the LLM layer exists specifically to catch what those
                // patterns can't. Degrading to "regex passed, so it's fine"
                // on an outage would silently treat "we couldn't check" as
                // "we checked and it's clean". 'general' has no regulatory
                // stakes riding on the LLM layer, so it can safely degrade.
                if ($isRegulated) {
                    $indeterminate = true;
                }
            }
        } elseif ($isRegulated) {
            // The LLM schema is deliberately bounded, but length must never
            // turn a regulated check into a silent regex-only pass. Long
            // outbound text is held until it is shortened or reviewed by a
            // future chunk-aware rule-pack version.
            $indeterminate = true;
            Log::warning('[ComplianceFilter] regulated content exceeds LLM review limit', [
                'domain' => $domain,
                'length' => mb_strlen($content),
            ]);
        }

        $sevRanks = ['none' => 0, 'low' => 1, 'medium' => 2, 'high' => 3];
        $topSev = 'none';
        foreach ($issues as $i) {
            if (($sevRanks[$i['severity']] ?? 0) > $sevRanks[$topSev]) {
                $topSev = $i['severity'];
            }
        }

        return [
            // Indeterminate blocks the same way a hard 'high' fail does —
            // "we don't know" must never read as "it's fine".
            'passed' => $topSev !== 'high' && ! $indeterminate,
            'severity' => $topSev,
            'issues' => $issues,
            'domain' => $domain,
            'used_llm' => $usedLlm,
            'indeterminate' => $indeterminate,
        ];
    }

    /**
     * Same as evaluate(), but also stamps the result into
     * content_compliance_assessments (ADR-0002/G2-4): content hash, rule-pack
     * version, and the full result — a queryable evidence trail rather than
     * just a severity string buried in metadata.compliance. Best-effort: a
     * write failure here must never block the content pipeline that's
     * already producing a real evaluate() result.
     */
    public function evaluateAndRecord(
        string $content,
        ?Business $business,
        string $platform = 'general',
        ?ContentCalendar $entry = null,
    ): array {
        $result = $this->evaluate($content, $business, $platform);

        try {
            ContentComplianceAssessment::create([
                'business_id' => $business?->id,
                'content_calendar_id' => $entry?->id,
                'content_hash' => hash('sha256', $content),
                'rule_pack_version' => self::RULE_PACK_VERSION,
                'domain' => $result['domain'],
                'severity' => $result['severity'],
                'passed' => $result['passed'],
                'indeterminate' => $result['indeterminate'],
                'used_llm' => $result['used_llm'],
                'issues' => $result['issues'],
            ]);
        } catch (\Throwable $e) {
            Log::warning('[ComplianceFilter] evidence-trail write failed (non-fatal)', ['error' => $e->getMessage()]);
        }

        return $result;
    }

    /** Exact textual payload assessed at publish time. */
    public static function publicationText(?string $content, array|string|null $hashtags): string
    {
        $tags = is_array($hashtags) ? implode(' ', $hashtags) : (string) $hashtags;

        return trim((string) $content.($tags !== '' ? "\n\n{$tags}" : ''));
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
                ."{$extra}\n\n"
                .'Return JSON: a list of issues found. Each issue: severity (low/medium/high), why (short reason). '
                .'Return an empty list if compliant.';

        $resp = $this->anthropic->chat(
            messages: [
                ['role' => 'user', 'content' => "Platform: {$platform}\n\nContent:\n\"\"\"\n{$content}\n\"\"\""],
            ],
            model: 'claude-haiku-4-5-20251001',
            systemPrompt: $system,
            maxTokens: 600,
            temperature: 0.0,
            jsonSchema: [
                'name' => 'compliance_issues',
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'issues' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'severity' => ['type' => 'string', 'enum' => ['low', 'medium', 'high']],
                                    'why' => ['type' => 'string'],
                                ],
                                'required' => ['severity', 'why'],
                                'additionalProperties' => false,
                            ],
                        ],
                    ],
                    'required' => ['issues'],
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
