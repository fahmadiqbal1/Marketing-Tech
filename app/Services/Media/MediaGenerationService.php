<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Unified media generation service.
 *
 * Wraps existing ImageService / FFmpeg operations and adds AI image generation
 * via OpenAI DALL-E (when API key is configured). All methods have safe fallbacks
 * so the marketing system functions even without media credentials.
 */
class MediaGenerationService
{
    /** Platform-specific image dimensions */
    private const PLATFORM_SIZES = [
        'instagram' => '1080x1080',
        'linkedin'  => '1200x627',
        'tiktok'    => '1080x1920',
        'twitter'   => '1600x900',
        'default'   => '1024x1024',
    ];

    private ?string $businessIdOverride = null;

    public function __construct(
        private readonly ImageService $imageService,
        private readonly \App\Services\ApiCredentialService $credentials,
        private readonly \App\Services\AiCostTrackerService $costs,
    ) {}

    /** Bind a tenant so we use their OpenAI key (queue worker has no auth). */
    public function forBusiness(?string $businessId): self
    {
        $this->businessIdOverride = $businessId;
        return $this;
    }

    private function resolveOpenAiKey(): ?string
    {
        return $this->resolveKey('OPENAI_API_KEY', config('services.openai.key'));
    }

    private function resolveElevenLabsKey(): ?string
    {
        return $this->resolveKey('ELEVENLABS_API_KEY', null);
    }

    private function resolveReplicateKey(): ?string
    {
        return $this->resolveKey('REPLICATE_API_TOKEN', null);
    }

    private function resolveKey(string $envKey, ?string $platformDefault): ?string
    {
        // Tenant override → platform default → env. Same precedence as AnthropicService.
        $businessId = $this->businessIdOverride !== null ? $this->businessIdOverride : 'auto';
        $key = $this->credentials->retrieve($envKey, $businessId)
            ?? $platformDefault
            ?? env($envKey);
        if (empty($key) || str_contains($key, 'CHANGE_ME')) {
            return null;
        }
        return $key;
    }

    /**
     * Generate an image from a text prompt using DALL-E.
     * Falls back to a placeholder descriptor if no API key is configured.
     *
     * @return array{storage_key: string|null, prompt: string, size: string, source: string, success: bool}
     */
    public function generateImage(string $prompt, array $options = []): array
    {
        $size    = $options['size']    ?? '1024x1024';
        $quality = $options['quality'] ?? 'standard';
        $model   = $options['model']   ?? 'dall-e-3';

        $apiKey = $this->resolveOpenAiKey();

        if ($apiKey === null) {
            Log::info("[MediaGenerationService] No OpenAI key — returning visual brief only.");
            return [
                'storage_key' => null,
                'prompt'      => $prompt,
                'size'        => $size,
                'source'      => 'brief_only',
                'success'     => true,
                'note'        => 'Configure OPENAI_API_KEY (per-business or platform default) to enable actual image generation.',
            ];
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => "Bearer {$apiKey}",
                'Content-Type'  => 'application/json',
            ])->timeout(60)->post('https://api.openai.com/v1/images/generations', [
                'model'   => $model,
                'prompt'  => $prompt,
                'n'       => 1,
                'size'    => $size,
                'quality' => $quality,
            ]);

            if ($response->failed()) {
                throw new \RuntimeException("DALL-E API error: " . $response->body());
            }

            $imageUrl = $response->json('data.0.url');

            // Download and store in MinIO/local storage
            $imageContent = Http::get($imageUrl)->body();
            $storageKey   = 'generated/' . Str::uuid() . '.png';

            try {
                Storage::disk('minio')->put($storageKey, $imageContent);
            } catch (\Throwable) {
                // MinIO may not be configured — fall back to local storage
                Storage::put($storageKey, $imageContent);
            }

            return [
                'storage_key' => $storageKey,
                'prompt'      => $prompt,
                'size'        => $size,
                'source'      => 'dall-e',
                'success'     => true,
            ];
        } catch (\Throwable $e) {
            Log::error("[MediaGenerationService] generateImage failed: " . $e->getMessage());
            return [
                'storage_key' => null,
                'prompt'      => $prompt,
                'size'        => $size,
                'source'      => 'failed',
                'success'     => false,
                'error'       => $e->getMessage(),
            ];
        }
    }

    /**
     * Generate a platform-sized ad creative image.
     * Automatically picks the correct dimensions for the target platform.
     */
    public function generateAdCreative(string $prompt, string $platform = 'default'): array
    {
        $size = self::PLATFORM_SIZES[strtolower($platform)] ?? self::PLATFORM_SIZES['default'];

        // DALL-E only supports specific sizes; map to nearest supported
        $dalleSize = match (true) {
            str_starts_with($size, '1080x1080') => '1024x1024',
            str_starts_with($size, '1200x627')  => '1792x1024',
            str_starts_with($size, '1080x1920') => '1024x1792',
            str_starts_with($size, '1600x900')  => '1792x1024',
            default                             => '1024x1024',
        };

        $platformPrompt = "{$prompt}. Style: professional marketing creative for {$platform}. No text overlay.";

        return $this->generateImage($platformPrompt, ['size' => $dalleSize]);
    }

    /**
     * Generate a short video clip via Replicate (default model: bytedance/seedance-1-lite,
     * 5-second 9:16 vertical, good for IG Reels / TikTok / YT Shorts).
     * Falls back to a script brief if no Replicate token is configured.
     *
     * @return array{storage_key: string|null, prompt: string, source: string, success: bool}
     */
    public function generateVideo(string $prompt, array $options = []): array
    {
        $apiKey = $this->resolveReplicateKey();
        if ($apiKey === null) {
            Log::info("[MediaGenerationService] No Replicate token — returning video brief only.");
            return [
                'storage_key' => null,
                'prompt'      => $prompt,
                'source'      => 'script_brief',
                'success'     => true,
                'brief'       => [
                    'script'       => $prompt,
                    'duration_sec' => $options['duration_sec'] ?? 5,
                    'aspect_ratio' => $options['aspect_ratio'] ?? '9:16',
                    'note'         => 'Configure REPLICATE_API_TOKEN (per-business or platform default) to enable actual video generation.',
                ],
            ];
        }

        // Default model: cheap + fast vertical video. User can override via options.model.
        $model = $options['model'] ?? 'bytedance/seedance-1-lite';

        try {
            // 1. Create prediction
            $create = Http::withHeaders([
                'Authorization' => "Bearer {$apiKey}",
                'Content-Type'  => 'application/json',
                'Prefer'        => 'wait=60', // hold connection up to 60s for sync result
            ])->timeout(90)->post("https://api.replicate.com/v1/models/{$model}/predictions", [
                'input' => array_merge([
                    'prompt'        => $prompt,
                    'duration'      => $options['duration_sec'] ?? 5,
                    'aspect_ratio'  => $options['aspect_ratio'] ?? '9:16',
                ], $options['extra_input'] ?? []),
            ]);

            if ($create->failed()) {
                throw new \RuntimeException("Replicate create error: " . $create->body());
            }

            $prediction = $create->json();
            $status     = $prediction['status']  ?? 'unknown';
            $videoUrl   = is_array($prediction['output'] ?? null) ? ($prediction['output'][0] ?? null) : ($prediction['output'] ?? null);

            // Poll if still running (Prefer:wait should usually catch it, but fall back)
            $pollUrl = $prediction['urls']['get'] ?? null;
            $waited  = 0;
            while ($pollUrl && $status === 'starting' || $status === 'processing') {
                if ($waited >= 120) break;
                sleep(3); $waited += 3;
                $poll = Http::withToken($apiKey)->timeout(15)->get($pollUrl);
                if ($poll->failed()) break;
                $prediction = $poll->json();
                $status     = $prediction['status'] ?? 'unknown';
                $videoUrl   = is_array($prediction['output'] ?? null) ? ($prediction['output'][0] ?? null) : ($prediction['output'] ?? null);
            }

            if ($status !== 'succeeded' || ! $videoUrl) {
                throw new \RuntimeException("Replicate prediction failed: status={$status} body=" . json_encode($prediction));
            }

            // Download and store
            $videoContent = Http::timeout(120)->get($videoUrl)->body();
            $storageKey   = 'generated/videos/' . Str::uuid() . '.mp4';

            try {
                Storage::disk('minio')->put($storageKey, $videoContent);
            } catch (\Throwable) {
                Storage::put($storageKey, $videoContent);
            }

            return [
                'storage_key' => $storageKey,
                'prompt'      => $prompt,
                'source'      => 'replicate:' . $model,
                'success'     => true,
            ];
        } catch (\Throwable $e) {
            Log::error("[MediaGenerationService] generateVideo failed: " . $e->getMessage());
            return [
                'storage_key' => null,
                'prompt'      => $prompt,
                'source'      => 'failed',
                'success'     => false,
                'error'       => $e->getMessage(),
            ];
        }
    }

    /**
     * Generate a voiceover via ElevenLabs TTS.
     * Default voice "Rachel" (calm female English). Override via options.voice_id.
     * Returns mp3 storage key.
     *
     * @return array{storage_key: string|null, source: string, success: bool}
     */
    public function generateVoiceover(string $text, array $options = []): array
    {
        $apiKey = $this->resolveElevenLabsKey();
        if ($apiKey === null) {
            Log::info("[MediaGenerationService] No ElevenLabs key — skipping voiceover.");
            return [
                'storage_key' => null,
                'source'      => 'no_key',
                'success'     => false,
                'note'        => 'Configure ELEVENLABS_API_KEY (per-business or platform default) to enable voiceover generation.',
            ];
        }

        // Rachel = 21m00Tcm4TlvDq8ikWAM (default, calm female English)
        $voiceId = $options['voice_id'] ?? '21m00Tcm4TlvDq8ikWAM';
        $modelId = $options['model_id'] ?? 'eleven_multilingual_v2'; // supports Urdu/Hindi too

        try {
            $resp = Http::withHeaders([
                'xi-api-key'   => $apiKey,
                'Accept'       => 'audio/mpeg',
                'Content-Type' => 'application/json',
            ])->timeout(60)->post("https://api.elevenlabs.io/v1/text-to-speech/{$voiceId}", [
                'text'           => $text,
                'model_id'       => $modelId,
                'voice_settings' => [
                    'stability'        => $options['stability']        ?? 0.5,
                    'similarity_boost' => $options['similarity_boost'] ?? 0.75,
                ],
            ]);

            if ($resp->failed()) {
                throw new \RuntimeException("ElevenLabs TTS error: " . $resp->body());
            }

            $storageKey = 'generated/audio/' . Str::uuid() . '.mp3';
            try {
                Storage::disk('minio')->put($storageKey, $resp->body());
            } catch (\Throwable) {
                Storage::put($storageKey, $resp->body());
            }

            return [
                'storage_key' => $storageKey,
                'voice_id'    => $voiceId,
                'source'      => 'elevenlabs',
                'success'     => true,
            ];
        } catch (\Throwable $e) {
            Log::error("[MediaGenerationService] generateVoiceover failed: " . $e->getMessage());
            return [
                'storage_key' => null,
                'source'      => 'failed',
                'success'     => false,
                'error'       => $e->getMessage(),
            ];
        }
    }

    /**
     * Remove background from an existing image using ImageService.
     * Falls back gracefully if ImageService / ImageMagick is unavailable.
     */
    public function removeBackground(string $storageKey): array
    {
        try {
            $content  = Storage::disk('minio')->get($storageKey);
            $tempPath = storage_path('app/temp/' . Str::uuid() . '.png');
            @mkdir(dirname($tempPath), 0755, true);
            file_put_contents($tempPath, $content);

            $outputPath = $this->imageService->removeBackground($tempPath, ['fuzz' => 10, 'bg_color' => '#FFFFFF']);
            $outputKey  = 'processed/bg_removed_' . Str::uuid() . '.png';

            Storage::disk('minio')->put($outputKey, file_get_contents($outputPath));
            @unlink($tempPath);
            @unlink($outputPath);

            return ['storage_key' => $outputKey, 'source_key' => $storageKey, 'success' => true];
        } catch (\Throwable $e) {
            Log::error("[MediaGenerationService] removeBackground failed: " . $e->getMessage());
            return ['storage_key' => $storageKey, 'success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Enhance an existing image (sharpen, auto-levels) using ImageService.
     */
    public function enhanceImage(string $storageKey, array $options = []): array
    {
        try {
            $content  = Storage::disk('minio')->get($storageKey);
            $ext      = pathinfo($storageKey, PATHINFO_EXTENSION) ?: 'jpg';
            $tempPath = storage_path('app/temp/' . Str::uuid() . '.' . $ext);
            @mkdir(dirname($tempPath), 0755, true);
            file_put_contents($tempPath, $content);

            $outputPath = $this->imageService->enhance($tempPath, array_merge([
                'sharpen'     => true,
                'denoise'     => false,
                'auto_levels' => true,
                'quality'     => 85,
            ], $options));

            $outputKey = 'enhanced/' . Str::uuid() . '.' . $ext;
            Storage::disk('minio')->put($outputKey, file_get_contents($outputPath));
            @unlink($tempPath);
            @unlink($outputPath);

            return ['storage_key' => $outputKey, 'source_key' => $storageKey, 'success' => true];
        } catch (\Throwable $e) {
            Log::error("[MediaGenerationService] enhanceImage failed: " . $e->getMessage());
            return ['storage_key' => $storageKey, 'success' => false, 'error' => $e->getMessage()];
        }
    }
}
