<?php

namespace App\Services\AI;

use App\Exceptions\RateLimitException;
use App\Services\ApiCredentialService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AnthropicService
{
    private string $baseUrl      = 'https://api.anthropic.com/v1';
    private int    $retryAttempts;
    private int    $retryDelayMs;

    public function __construct(private readonly ApiCredentialService $credentials)
    {
        $this->retryAttempts = config('agents.anthropic.retry_attempts', 3);
        $this->retryDelayMs  = config('agents.anthropic.retry_delay_ms', 1500);
    }

    /**
     * Per-request business override. Queue jobs running outside an auth context
     * (e.g. EnrichCalendarEntryJob, PlanWeeklyCalendarJob) call ->forBusiness($id)
     * before chat() so the tenant's saved API key is used instead of the
     * platform-default env var.
     */
    private ?string $businessIdOverride = null;

    public function forBusiness(?string $businessId): self
    {
        $this->businessIdOverride = $businessId;
        return $this;
    }

    /**
     * Resolve the API key at call-time: business override → platform default →
     * env. The business override applies whenever forBusiness() was called or
     * an authed user is present (ApiCredentialService 'auto' mode).
     */
    private function apiKey(): string
    {
        // If a businessIdOverride is set, use it explicitly; otherwise let
        // ApiCredentialService resolve via Auth ('auto') and fall back.
        $businessId = $this->businessIdOverride !== null ? $this->businessIdOverride : 'auto';

        $key = $this->credentials->retrieve('ANTHROPIC_API_KEY', $businessId)
            ?? config('agents.anthropic.api_key')
            ?? '';

        if (empty($key) || str_contains($key, 'CHANGE_ME')) {
            throw new \RuntimeException('Anthropic API key is not configured for this business.');
        }

        return $key;
    }

    /**
     * Chat completion with optional tool use.
     */
    public function chat(
        array   $messages,
        string  $model        = 'claude-sonnet-4-6',
        string  $systemPrompt = '',
        array   $tools        = [],
        int     $maxTokens    = 8192,
        ?float  $temperature  = 0.7,
        ?array  $jsonSchema   = null,
    ): array {
        $payload = [
            'model'       => $model,
            'max_tokens'  => $maxTokens,
            'messages'    => $messages,
        ];

        // Opus 4.7 (and any future extended-thinking model) rejects `temperature`
        // with "temperature is deprecated for this model". Auto-omit for those.
        $modelDisallowsTemperature = str_contains($model, 'opus-4-7');
        if ($temperature !== null && ! $modelDisallowsTemperature) {
            $payload['temperature'] = $temperature;
        }

        if (! empty($systemPrompt)) {
            $payload['system'] = $systemPrompt;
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
                'name'         => $jsonToolName,
                'description'  => 'Return the structured result for this task.',
                'input_schema' => $jsonSchema['schema'] ?? $jsonSchema,
            ]]);
            $payload['tool_choice'] = ['type' => 'tool', 'name' => $jsonToolName];
        }

        $response = $this->request('messages', $payload);

        // Record cost (best-effort — never block the caller on tracking failure)
        try {
            $usage = $response['usage'] ?? [];
            app(\App\Services\AiCostTrackerService::class)->recordChat(
                provider:     'anthropic',
                model:        $model,
                inputTokens:  (int) ($usage['input_tokens']  ?? 0),
                outputTokens: (int) ($usage['output_tokens'] ?? 0),
            );
        } catch (\Throwable $e) {
            Log::warning('[AnthropicService] cost-record failed: ' . $e->getMessage());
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
        string $model       = 'claude-haiku-4-5-20251001',
        int    $maxTokens   = 1024,
        float  $temperature = 0.7,
    ): string {
        $response = $this->chat(
            messages:    [['role' => 'user', 'content' => $prompt]],
            model:       $model,
            maxTokens:   $maxTokens,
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
     * Count tokens for a given text (used by test-connection endpoint).
     */
    public function countTokens(string $text, string $model = 'claude-haiku-4-5-20251001'): int
    {
        try {
            $response = $this->request('messages/count_tokens', [
                'model'    => $model,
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
        $apiKey  = $this->apiKey();
        $attempt = 0;

        while ($attempt < $this->retryAttempts) {
            $attempt++;

            try {
                $response = Http::withHeaders([
                    'x-api-key'         => $apiKey,
                    'anthropic-version' => '2023-06-01',
                    'content-type'      => 'application/json',
                ])
                    ->timeout(config('agents.anthropic.timeout', 90))
                    ->post("{$this->baseUrl}/{$endpoint}", $payload);

                if ($response->successful()) {
                    return $response->json();
                }

                $status = $response->status();
                $body   = $response->json();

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

            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                if ($attempt < $this->retryAttempts) {
                    usleep($this->retryDelayMs * 1000 * $attempt);
                    continue;
                }
                throw new \RuntimeException("Anthropic connection failed: " . $e->getMessage());
            }
        }

        throw new \RuntimeException("Anthropic request failed after {$this->retryAttempts} attempts");
    }
}
