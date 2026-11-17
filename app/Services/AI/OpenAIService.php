<?php

namespace App\Services\AI;

use App\Exceptions\RateLimitException;
use App\Services\AiCostTrackerService;
use App\Services\ApiCredentialService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OpenAIService
{
    private string $baseUrl = 'https://api.openai.com/v1';

    private int $retryAttempts;

    private int $retryDelayMs;

    public function __construct(private readonly ApiCredentialService $credentials)
    {
        $this->retryAttempts = config('agents.openai.retry_attempts', 3);
        $this->retryDelayMs = config('agents.openai.retry_delay_ms', 1000);
    }

    /**
     * Per-request business override — same pattern as AnthropicService::forBusiness().
     * Gate 4, G4-1/ADR-0003: AIRouter (the primary agent-loop path) previously
     * never called this, so every agent-loop OpenAI call resolved the API key
     * (and, once added, cost attribution) as if unauthenticated — silently
     * falling to the platform-default/env key even for a tenant with their own
     * saved key, and later recording spend to no tenant at all.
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
     * Resolve the API key at call-time: DB-stored credential takes priority over .env.
     *
     * retrieve($businessId) already checks business-specific override, THEN
     * the platform default (business_id IS NULL), THEN env — that ordering
     * is the correct, tenant-safe design. This used to fall further back to
     * retrieveAnyStored('OPENAI_API_KEY') (the newest valid key stored by
     * ANY tenant, platform-default or not) whenever no platform-default row
     * existed. That only ever activates in exactly the dangerous case: no
     * real platform default configured, but some OTHER tenant's own saved
     * key exists — silently billing that tenant's OpenAI account for a
     * different tenant's usage. If the platform needs a shared default key,
     * the fix is the operator saving one with business_id=null (which
     * retrieve() already finds), not reaching into another tenant's private
     * credential. Found live via adversarial audit, 2026-08-20.
     */
    private function apiKey(): string
    {
        $businessId = $this->businessIdOverride !== null ? $this->businessIdOverride : 'auto';

        $key = $this->credentials->retrieve('OPENAI_API_KEY', $businessId)
            ?? config('agents.openai.api_key')
            ?? '';

        if (empty($key) || str_contains($key, 'CHANGE_ME')) {
            throw new \RuntimeException('OpenAI API key is not configured.');
        }

        return $key;
    }

    /**
     * Chat completion with optional tool/function calling.
     */
    public function chat(
        array $messages,
        string $model = 'gpt-4o',
        string $systemPrompt = '',
        array $tools = [],
        int $maxTokens = 4096,
        float $temperature = 0.7,
        bool $jsonMode = false,
    ): array {
        $payload = [
            'model' => $model,
            'max_tokens' => $maxTokens,
            'temperature' => $temperature,
        ];

        if (! empty($systemPrompt)) {
            array_unshift($messages, ['role' => 'system', 'content' => $systemPrompt]);
        }

        $payload['messages'] = $messages;

        if (! empty($tools)) {
            $payload['tools'] = $tools;
            $payload['tool_choice'] = 'auto';
        }

        if ($jsonMode) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $response = $this->request('chat/completions', $payload);

        // Cost recording (best-effort — never block the caller on tracking
        // failure). Previously entirely absent for OpenAI — only Anthropic
        // calls were ever recorded to the canonical AI ledger, so any OpenAI-routed spend
        // (a custom-platform fallback, or a caller passing provider=openai
        // explicitly) was invisible to canSpend()'s monthly cap.
        try {
            if (! $this->trackUsage) {
                return $response;
            }
            $usage = $response['usage'] ?? [];
            app(AiCostTrackerService::class)->recordChat(
                provider: 'openai',
                model: $model,
                inputTokens: (int) ($usage['prompt_tokens'] ?? 0),
                outputTokens: (int) ($usage['completion_tokens'] ?? 0),
                businessId: $this->businessIdOverride,
            );
        } catch (\Throwable $e) {
            Log::warning('[OpenAIService] cost-record failed: '.$e->getMessage());
        }

        return $response;
    }

    /**
     * Simple text completion — convenience wrapper.
     */
    public function complete(
        string $prompt,
        string $model = 'gpt-4o-mini',
        int $maxTokens = 1024,
        float $temperature = 0.7,
        bool $jsonMode = false,
    ): string {
        $response = $this->chat(
            messages: [['role' => 'user', 'content' => $prompt]],
            model: $model,
            maxTokens: $maxTokens,
            temperature: $temperature,
            jsonMode: $jsonMode,
        );

        return $response['choices'][0]['message']['content'] ?? '';
    }

    /**
     * Generate text embeddings for semantic search.
     */
    public function embed(string|array $input, ?string $model = null, ?int $dimensions = null): array
    {
        // Callers may pin a model/dimension (e.g. memory uses 3-small @1536 to fit
        // pgvector's index cap); otherwise fall back to the platform default.
        $model = $model ?? config('agents.openai.embedding_model', 'text-embedding-3-large');
        $dimensions = $dimensions ?? (int) config('agents.openai.embedding_dim', 3072);

        $texts = is_array($input) ? $input : [$input];

        $response = $this->request('embeddings', [
            'model' => $model,
            'input' => $texts,
            'dimensions' => $dimensions,
        ]);

        $embeddings = array_map(
            fn ($d) => $d['embedding'],
            $response['data'] ?? []
        );

        return is_array($input) ? $embeddings : ($embeddings[0] ?? []);
    }

    /**
     * Transcribe audio file using Whisper.
     */
    public function transcribe(string $filePath, string $language = 'en'): string
    {
        $response = Http::withToken($this->apiKey())
            ->timeout(120)
            ->attach('file', file_get_contents($filePath), basename($filePath))
            ->post("{$this->baseUrl}/audio/transcriptions", [
                'model' => 'whisper-1',
                'language' => $language,
            ]);

        if ($response->failed()) {
            throw new \RuntimeException('Whisper transcription failed: '.$response->body());
        }

        return $response->json('text', '');
    }

    /**
     * Analyse an image with GPT-4 Vision.
     */
    public function analyseImage(string $imageBase64, string $prompt, string $mimeType = 'image/jpeg'): string
    {
        $response = $this->chat(
            messages: [
                [
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'image_url',
                            'image_url' => [
                                'url' => "data:{$mimeType};base64,{$imageBase64}",
                                'detail' => 'high',
                            ],
                        ],
                        ['type' => 'text', 'text' => $prompt],
                    ],
                ],
            ],
            model: 'gpt-4o',
            maxTokens: 2048,
        );

        return $response['choices'][0]['message']['content'] ?? '';
    }

    /**
     * Generate an image using DALL-E 3.
     *
     * @return array{url: string, revised_prompt: string}
     */
    public function generateImage(
        string $prompt,
        string $size = '1024x1024', // '1024x1024' | '1792x1024' | '1024x1792'
        string $quality = 'standard',  // 'standard' | 'hd'
        string $style = 'vivid',     // 'vivid' | 'natural'
    ): array {
        $response = $this->request('images/generations', [
            'model' => 'dall-e-3',
            'prompt' => $prompt,
            'n' => 1,
            'size' => $size,
            'quality' => $quality,
            'style' => $style,
        ]);

        $data = $response['data'][0] ?? [];

        return [
            'url' => $data['url'] ?? '',
            'revised_prompt' => $data['revised_prompt'] ?? $prompt,
        ];
    }

    /**
     * Generate a voiceover audio file using OpenAI TTS.
     * Returns raw MP3 binary content.
     */
    public function generateVoiceover(
        string $text,
        string $voice = 'nova',    // alloy | echo | fable | onyx | nova | shimmer
        string $model = 'tts-1',   // tts-1 | tts-1-hd
        float $speed = 1.0,       // 0.25 - 4.0
    ): string {
        $response = Http::withToken($this->apiKey())
            ->timeout(120)
            ->withHeaders(['Accept' => 'audio/mpeg'])
            ->post("{$this->baseUrl}/audio/speech", [
                'model' => $model,
                'input' => $text,
                'voice' => $voice,
                'speed' => $speed,
            ]);

        if ($response->failed()) {
            throw new \RuntimeException('OpenAI TTS failed: '.$response->body());
        }

        return $response->body();
    }

    /**
     * List available models (used by test-connection endpoint).
     */
    public function listModels(): array
    {
        return $this->request('models', []);
    }

    // ─── HTTP ─────────────────────────────────────────────────────

    private function request(string $endpoint, array $payload): array
    {
        $apiKey = $this->apiKey();
        $attempt = 0;

        // GET requests (e.g. list models)
        if (empty($payload)) {
            $response = Http::withToken($apiKey)
                ->timeout(config('agents.openai.timeout', 60))
                ->get("{$this->baseUrl}/{$endpoint}");

            if ($response->successful()) {
                return $response->json();
            }

            throw new \RuntimeException("OpenAI API error {$response->status()}");
        }

        while ($attempt < $this->retryAttempts) {
            $attempt++;

            try {
                $response = Http::withToken($apiKey)
                    ->timeout(config('agents.openai.timeout', 60))
                    ->withHeaders(['OpenAI-Organization' => config('agents.openai.organization', '')])
                    ->post("{$this->baseUrl}/{$endpoint}", $payload);

                if ($response->successful()) {
                    return $response->json();
                }

                $status = $response->status();
                $body = $response->json();

                if ($status === 429) {
                    $retryAfter = (int) ($response->header('Retry-After') ?? 10);
                    Log::warning("OpenAI rate limit hit — releasing job for retry after {$retryAfter}s");
                    throw new RateLimitException($retryAfter, 'openai');
                }

                if ($status >= 500 && $attempt < $this->retryAttempts) {
                    $delay = $this->retryDelayMs * pow(2, $attempt - 1);
                    usleep((int) ($delay * 1000));

                    continue;
                }

                $errorMessage = $body['error']['message'] ?? "OpenAI API error {$status}";
                throw new \RuntimeException($errorMessage, $status);
            } catch (ConnectionException $e) {
                if ($attempt < $this->retryAttempts) {
                    usleep($this->retryDelayMs * 1000 * $attempt);

                    continue;
                }
                throw new \RuntimeException('OpenAI connection failed: '.$e->getMessage());
            }
        }

        throw new \RuntimeException("OpenAI request failed after {$this->retryAttempts} attempts");
    }
}
