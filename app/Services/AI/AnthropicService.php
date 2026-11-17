<?php

namespace App\Services\AI;

use App\Exceptions\RateLimitException;
use App\Services\AiCostTrackerService;
use App\Services\ApiCredentialService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AnthropicService
{
    private string $baseUrl = 'https://api.anthropic.com/v1';

    private int $retryAttempts;

    private int $retryDelayMs;

    public function __construct(private readonly ApiCredentialService $credentials)
    {
        $this->retryAttempts = config('agents.anthropic.retry_attempts', 3);
        $this->retryDelayMs = config('agents.anthropic.retry_delay_ms', 1500);
    }

    /**
     * Per-request business override. Queue jobs running outside an auth context
     * (e.g. EnrichCalendarEntryJob, PlanWeeklyCalendarJob) call ->forBusiness($id)
     * before chat() so the tenant's saved API key is used instead of the
     * platform-default env var.
     */
    private ?string $businessIdOverride = null;

    private bool $trackUsage = true;

    public function forBusiness(?string $businessId): self
    {
        $this->businessIdOverride = $businessId;

        return $this;
    }

    public function forBusinessWithoutUsageTracking(?string $businessId): self
    {
        $clone = clone $this;
        $clone->businessIdOverride = $businessId;
        $clone->trackUsage = false;

        return $clone;
    }

    /**
     * Resolve the API key at call-time:
     *   1) per-business saved key (most specific)
     *   2) platform default (business_id IS NULL — the operator's own vault key)
     *   3) env-level default (legacy fallback)
     *   4) throw
     *
     * Previously step 2 was `retrieveAnyStored()` — the newest valid key
     * saved by ANY tenant, not specifically the platform default. retrieve()
     * already checks the real platform default (business_id IS NULL) as its
     * own second step, so retrieveAnyStored() only ever added value in the
     * dangerous case where no platform default existed but some OTHER
     * tenant's individual key did — silently billing that tenant's Anthropic
     * account for a different tenant's usage. If the platform needs a shared
     * default, the operator should save one with business_id=null (which
     * retrieve() already finds), not reach into another tenant's credential.
     * Found live via adversarial audit, 2026-08-20.
     */
    private function apiKey(): string
    {
        $businessId = $this->businessIdOverride !== null ? $this->businessIdOverride : 'auto';

        $key = $this->credentials->retrieve('ANTHROPIC_API_KEY', $businessId);

        if (empty($key) || str_contains($key, 'CHANGE_ME')) {
            $key = config('agents.anthropic.api_key') ?? '';
        }

        if (empty($key) || str_contains($key, 'CHANGE_ME')) {
            throw new \RuntimeException('Anthropic API key is not configured for this business.');
        }

        return $key;
    }

    /**
     * Chat completion with optional tool use.
     */
    public function chat(
        array $messages,
        string $model = 'claude-sonnet-4-6',
        string $systemPrompt = '',
        array $tools = [],
        int $maxTokens = 8192,
        ?float $temperature = 0.7,
        ?array $jsonSchema = null,
    ): array {
        $payload = [
            'model' => $model,
            'max_tokens' => $maxTokens,
            'messages' => $messages,
        ];

        // Opus 4.7+ and Fable-class models reject `temperature`/`top_p`/`top_k`
        // ("temperature is deprecated for this model" → 400). Auto-omit for those.
        // (Opus 4.6 / Sonnet 4.6 and earlier still accept temperature.)
        $modelDisallowsTemperature = (bool) preg_match('/opus-4-[789]|fable|mythos/', $model);
        if ($temperature !== null && ! $modelDisallowsTemperature) {
            $payload['temperature'] = $temperature;
        }

        // Prompt caching: send the system prompt as a cacheable block. Anthropic
        // ignores cache_control below the minimum cacheable length (~1024 tokens),
        // so this is a no-op on short prompts and a ~90%-discount on the large,
        // identical prefixes re-sent across agent-loop steps. Always safe to mark.
        if (! empty($systemPrompt)) {
            $payload['system'] = [[
                'type' => 'text',
                'text' => $systemPrompt,
                'cache_control' => ['type' => 'ephemeral'],
            ]];
        }

        if (! empty($tools)) {
            $payload['tools'] = $tools;
        }

        // Claude doesn't have OpenAI-style response_format. To force structured
        // output we register a single tool with the desired schema and tell the
        // model to call it — that gives us guaranteed JSON conforming to the schema.
        $jsonToolName = null;
        if ($jsonSchema !== null) {
            $jsonToolName = $jsonSchema['name'] ?? 'structured_output';
            $payload['tools'] = array_merge($payload['tools'] ?? [], [[
                'name' => $jsonToolName,
                'description' => 'Return the structured result for this task.',
                'input_schema' => $jsonSchema['schema'] ?? $jsonSchema,
            ]]);
            $payload['tool_choice'] = ['type' => 'tool', 'name' => $jsonToolName];
        }

        // Cache the tool definitions too — identical on every agent-loop step.
        // Marking the LAST tool caches the whole tools prefix up to and including it.
        if (! empty($payload['tools'])) {
            $lastToolIdx = array_key_last($payload['tools']);
            $payload['tools'][$lastToolIdx]['cache_control'] = ['type' => 'ephemeral'];
        }

        $response = $this->request('messages', $payload);

        // Record cost (best-effort — never block the caller on tracking failure)
        try {
            if (! $this->trackUsage) {
                return $response;
            }
            $usage = $response['usage'] ?? [];

            // Cache visibility: cache_read_input_tokens are billed at ~10% and
            // cache_creation at ~125%. Logging them proves caching is working
            // and lets us measure the real saving in production.
            $cacheRead = (int) ($usage['cache_read_input_tokens'] ?? 0);
            $cacheWrite = (int) ($usage['cache_creation_input_tokens'] ?? 0);
            $rawInput = (int) ($usage['input_tokens'] ?? 0);
            if ($cacheRead > 0 || $cacheWrite > 0) {
                Log::debug('[AnthropicService] prompt cache', [
                    'model' => $model,
                    'cache_read' => $cacheRead,
                    'cache_write' => $cacheWrite,
                    'input' => $rawInput,
                ]);
            }

            // Daily counters powering the Agent OS Context-kernel panel.
            try {
                $day = now()->toDateString();
                $ttl = now()->addDays(45);
                foreach ([
                    'input' => $rawInput,
                    'read' => $cacheRead,
                    'write' => $cacheWrite,
                ] as $key => $val) {
                    if ($val <= 0) {
                        continue;
                    }
                    $cacheKey = "ai:cache:{$day}:{$key}";
                    Cache::add($cacheKey, 0, $ttl);
                    Cache::increment($cacheKey, $val);
                }
            } catch (\Throwable) {
                // counters are observability, never block the call
            }

            app(AiCostTrackerService::class)->recordChat(
                provider: 'anthropic',
                model: $model,
                // Count cached reads as input so cost telemetry stays complete
                // (slight over-estimate; cached reads actually bill at ~10%).
                inputTokens: (int) ($usage['input_tokens'] ?? 0) + $cacheRead + $cacheWrite,
                outputTokens: (int) ($usage['output_tokens'] ?? 0),
                // Gate 4, G4-1/ADR-0003: this was omitted, so EVERY call —
                // even ones that correctly called forBusiness() first — was
                // recorded via recordChat()'s own Auth-based fallback, which
                // is null outside an authenticated HTTP request (i.e. every
                // queue-job agent run). $businessIdOverride is exactly what
                // forBusiness() set; use it explicitly rather than letting
                // recordChat() re-derive (and lose) it.
                businessId: $this->businessIdOverride,
            );
        } catch (\Throwable $e) {
            Log::warning('[AnthropicService] cost-record failed: '.$e->getMessage());
        }

        // When we used the structured-output tool, Claude returns a tool_use block
        // with the JSON as its 'input'. Unwrap it for the caller.
        if ($jsonToolName !== null) {
            foreach ($response['content'] ?? [] as $block) {
                if (($block['type'] ?? '') === 'tool_use'
                    && ($block['name'] ?? '') === $jsonToolName
                    && isset($block['input']) && is_array($block['input'])) {
                    return $block['input'];
                }
            }
            // Fallback: try decoding any text block as JSON (legacy/edge cases).
            foreach ($response['content'] ?? [] as $block) {
                if (($block['type'] ?? '') === 'text' && ! empty($block['text'])) {
                    $decoded = json_decode($block['text'], true);
                    if (is_array($decoded)) {
                        return $decoded;
                    }
                }
            }
        }

        return $response;
    }

    /**
     * Simple text completion — convenience wrapper.
     */
    public function complete(
        string $prompt,
        string $model = 'claude-haiku-4-5-20251001',
        int $maxTokens = 1024,
        float $temperature = 0.7,
    ): string {
        $response = $this->chat(
            messages: [['role' => 'user', 'content' => $prompt]],
            model: $model,
            maxTokens: $maxTokens,
            temperature: $temperature,
        );

        foreach ($response['content'] ?? [] as $block) {
            if ($block['type'] === 'text') {
                return $block['text'];
            }
        }

        return '';
    }

    /**
     * Describe + classify an image with Claude Vision. Returns structured info
     * the Business Awareness module uses to file media into the right dimension
     * and decide whether to cut out the background.
     *
     * @return array{description: string, facts: array, tags: array, linked_dimension: string|null}
     */
    public function visionDescribe(string $base64Image, string $mediaType, string $businessName): array
    {
        $system = <<<SYS
You are a visual analyst for {$businessName}'s marketing system. Describe the
image factually and classify it so the marketing agents can use it well.

Return via the structured tool:
- description: 2-3 sentences. What's actually in the frame, the setting, mood,
  lighting, colours. Be concrete (a marketer should be able to write a caption
  from this alone).
- facts: booleans — is_team_photo, is_equipment, is_product, is_interior,
  is_exterior, is_service_demo, has_people, has_text_overlay, is_logo.
- tags: 3-8 short retrieval tags (e.g. "reception", "ultrasound-machine",
  "dental-chair", "waiting-room", "staff-portrait").
- linked_dimension: which profile dimension this most informs, one of:
  identity, services, team, visual_identity, location_hours, or null if none.
SYS;

        $schema = [
            'name' => 'image_analysis',
            'schema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'description' => ['type' => 'string'],
                    'facts' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => array_fill_keys(
                            ['is_team_photo', 'is_equipment', 'is_product', 'is_interior', 'is_exterior', 'is_service_demo', 'has_people', 'has_text_overlay', 'is_logo'],
                            ['type' => 'boolean']
                        ),
                        'required' => ['is_team_photo', 'is_equipment', 'is_product', 'is_interior', 'is_exterior', 'is_service_demo', 'has_people', 'has_text_overlay', 'is_logo'],
                    ],
                    'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'linked_dimension' => ['type' => ['string', 'null']],
                ],
                'required' => ['description', 'facts', 'tags', 'linked_dimension'],
            ],
        ];

        // Model comes from the 'vision' tier so cost is config-controlled.
        // Must be a Claude model (this method uses Anthropic's vision message
        // format); if the vision tier points elsewhere, fall back to a Claude default.
        $visionModel = (string) config('ai_tiers.vision.model', 'claude-sonnet-4-6');
        if (! str_starts_with($visionModel, 'claude')) {
            $visionModel = 'claude-sonnet-4-6';
        }

        return $this->chat(
            messages: [[
                'role' => 'user',
                'content' => [
                    ['type' => 'image', 'source' => [
                        'type' => 'base64',
                        'media_type' => $mediaType,
                        'data' => $base64Image,
                    ]],
                    ['type' => 'text', 'text' => 'Analyse this image for our marketing profile.'],
                ],
            ]],
            model: $visionModel,
            systemPrompt: $system,
            maxTokens: 1500,
            temperature: null,
            jsonSchema: $schema,
        );
    }

    /**
     * Count tokens for a given text (used by test-connection endpoint).
     */
    public function countTokens(string $text, string $model = 'claude-haiku-4-5-20251001'): int
    {
        try {
            $response = $this->request('messages/count_tokens', [
                'model' => $model,
                'messages' => [['role' => 'user', 'content' => $text]],
            ]);

            return $response['input_tokens'] ?? 0;
        } catch (\Throwable) {
            return (int) (strlen($text) / 4);
        }
    }

    // ─── HTTP ─────────────────────────────────────────────────────

    private function request(string $endpoint, array $payload): array
    {
        $apiKey = $this->apiKey();
        $attempt = 0;

        while ($attempt < $this->retryAttempts) {
            $attempt++;

            try {
                $response = Http::withHeaders([
                    'x-api-key' => $apiKey,
                    'anthropic-version' => '2023-06-01',
                    'content-type' => 'application/json',
                ])
                    ->timeout(config('agents.anthropic.timeout', 90))
                    ->post("{$this->baseUrl}/{$endpoint}", $payload);

                if ($response->successful()) {
                    return $response->json();
                }

                $status = $response->status();
                $body = $response->json();

                if ($status === 529 || $status === 429) {
                    $retryAfter = (int) ($response->header('retry-after') ?? 15);
                    Log::warning("Anthropic rate limit / overload — releasing job for retry after {$retryAfter}s");
                    throw new RateLimitException($retryAfter, 'anthropic');
                }

                if ($status >= 500 && $attempt < $this->retryAttempts) {
                    usleep($this->retryDelayMs * 1000 * $attempt);

                    continue;
                }

                $errorMessage = $body['error']['message'] ?? "Anthropic API error {$status}";
                throw new \RuntimeException($errorMessage, $status);
            } catch (ConnectionException $e) {
                if ($attempt < $this->retryAttempts) {
                    usleep($this->retryDelayMs * 1000 * $attempt);

                    continue;
                }
                throw new \RuntimeException('Anthropic connection failed: '.$e->getMessage());
            }
        }

        throw new \RuntimeException("Anthropic request failed after {$this->retryAttempts} attempts");
    }
}
