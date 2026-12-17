<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\Cache;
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
        private readonly OmniVoiceService $omniVoice,
        private readonly OpenMontageService $openMontage,
    ) {}

    /** Bind a tenant so we use their OpenAI key (queue worker has no auth). */
    public function forBusiness(?string $businessId): self
    {
        $this->businessIdOverride = $businessId;
        return $this;
    }

    /**
     * Working media disk. MinIO requires the league/flysystem-aws-s3-v3 package;
     * when it isn't installed/configured, constructing the 'minio' disk throws.
     * Fall back to the default (local) disk so media storage always works.
     * Resolved once and cached on the instance.
     */
    private ?\Illuminate\Contracts\Filesystem\Filesystem $diskCache = null;
    private function disk(): \Illuminate\Contracts\Filesystem\Filesystem
    {
        if ($this->diskCache) {
            return $this->diskCache;
        }
        try {
            $d = Storage::disk('minio');
            // Force adapter construction so a missing S3 package fails here.
            $d->getAdapter();
            return $this->diskCache = $d;
        } catch (\Throwable) {
            return $this->diskCache = Storage::disk(config('filesystems.default', 'local'));
        }
    }

    private function resolveOpenAiKey(): ?string
    {
        return $this->resolveKey('OPENAI_API_KEY', config('services.openai.key'));
    }

    private function resolveKey(string $envKey, ?string $platformDefault): ?string
    {
        // Tenant override → platform default (config). ApiCredentialService already falls back to
        // the process environment, so no raw env() here (it is null once config is cached).
        $businessId = $this->businessIdOverride !== null ? $this->businessIdOverride : 'auto';
        $key = $this->credentials->retrieve($envKey, $businessId)   // DB, then process environment
            ?? $platformDefault;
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
        $size  = $options['size']  ?? '1024x1024';
        $model = $options['model'] ?? config('media.image_model', 'gpt-image-1');
        // gpt-image-1 takes low|medium|high; dall-e-3 takes standard|hd.
        $quality = $options['quality']
            ?? (str_starts_with($model, 'gpt-image') ? 'high' : 'standard');

        // Wrap plain prompts in the visual-brief scaffold unless the caller
        // opts out (raw) or already wrote a structured brief.
        if (empty($options['raw'])) {
            $prompt = $this->buildImagePrompt($prompt, $options);
        }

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

        // Serve an identical prior generation instead of paying to regenerate.
        $cacheKey = 'genimg:' . md5("dalle|{$model}|{$size}|{$quality}|{$prompt}");
        if ($hit = $this->cachedImage($cacheKey)) {
            return $hit;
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
                throw new \RuntimeException("Image API error: " . $response->body());
            }

            // gpt-image-1 returns b64_json; dall-e-3 returns a signed url.
            if ($b64 = $response->json('data.0.b64_json')) {
                $imageContent = base64_decode($b64);
            } else {
                $imageUrl     = $response->json('data.0.url');
                $imageContent = Http::get($imageUrl)->body();
            }
            $storageKey = 'generated/' . Str::uuid() . '.png';

            try {
                $this->disk()->put($storageKey, $imageContent);
            } catch (\Throwable) {
                // MinIO may not be configured — fall back to local storage
                Storage::put($storageKey, $imageContent);
            }

            $result = [
                'storage_key' => $storageKey,
                'prompt'      => $prompt,
                'size'        => $size,
                'source'      => $model,
                'success'     => true,
            ];
            Cache::put($cacheKey, $result, now()->addDays(7));
            return $result;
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
     * Visual-brief scaffold — turns a plain subject line into a structured,
     * high-quality image brief (single subject, setting, style, composition,
     * hard constraints). Callers pass options: setting, style, palette,
     * text_overlay (reserves negative space), brand (palette/mood strings),
     * or raw=true to bypass entirely.
     */
    private function buildImagePrompt(string $subject, array $options = []): string
    {
        // Already looks like a structured brief? Leave it alone.
        if (str_contains($subject, 'STYLE:') || mb_strlen($subject) > 600) {
            return $subject;
        }

        $lines   = [];
        $lines[] = 'SUBJECT: ' . trim($subject) . ' — one clear focal subject, no clutter.';
        $lines[] = 'SETTING: ' . ($options['setting'] ?? 'a clean, real-world environment that fits the subject, natural light');
        $style   = $options['style'] ?? 'premium editorial photography, shallow depth of field, true-to-life colour';
        if (! empty($options['brand'])) {
            $style .= ', brand palette: ' . $options['brand'];
        } elseif (! empty($options['palette'])) {
            $style .= ', palette: ' . $options['palette'];
        }
        $lines[] = 'STYLE: ' . $style;
        $lines[] = 'COMPOSITION: rule-of-thirds, uncluttered background'
            . (! empty($options['text_overlay']) ? ', generous negative space at the top third for a text overlay' : '');
        $lines[] = 'CONSTRAINTS: no text, no words, no watermarks, no logos, no collage, no distorted anatomy, photorealistic unless the style says otherwise.';

        return implode("\n", $lines);
    }

    /**
     * Build a collage from 2-4 of the business's own photos using ImageMagick
     * montage, sized for the target platform. Returns the stored collage key.
     *
     * @param string[] $storageKeys 2-4 image storage keys (owner's real photos)
     * @return array{storage_key: string|null, source: string, success: bool}
     */
    public function makeCollage(array $storageKeys, string $platform = 'instagram'): array
    {
        $keys = array_slice(array_values(array_filter($storageKeys)), 0, 4);
        if (count($keys) < 2) {
            return ['storage_key' => null, 'source' => 'collage', 'success' => false, 'error' => 'need at least 2 images'];
        }

        $convert = config('agents.media.imagemagick', '/usr/bin/convert');
        $montage = str_replace('convert', 'montage', $convert);
        $size    = self::PLATFORM_SIZES[strtolower($platform)] ?? self::PLATFORM_SIZES['default'];
        $tile    = match (count($keys)) { 2 => '2x1', 3 => '3x1', default => '2x2' };

        $tmpDir = storage_path('app/temp/collage/' . Str::uuid());
        @mkdir($tmpDir, 0775, true);
        $inPaths = [];

        try {
            foreach ($keys as $i => $key) {
                $bytes = $this->readImageBytes($key);
                if (empty($bytes)) continue;
                $p = "{$tmpDir}/in{$i}.png";
                file_put_contents($p, $bytes);
                $inPaths[] = $p;
            }
            if (count($inPaths) < 2) {
                throw new \RuntimeException('could not read enough source images');
            }

            $gridPath = "{$tmpDir}/grid.jpg";
            // Equal cells, small white gutter; each cell filled (^ + extent via -geometry).
            $cell = $tile === '2x2' ? '540x540' : ($tile === '3x1' ? '360x540' : '540x540');
            $cmd  = sprintf(
                '%s %s -tile %s -geometry %s^+6+6 -background white %s 2>&1',
                escapeshellarg($montage),
                implode(' ', array_map('escapeshellarg', $inPaths)),
                escapeshellarg($tile),
                escapeshellarg($cell),
                escapeshellarg($gridPath)
            );
            exec($cmd, $o1, $c1);
            if ($c1 !== 0 || ! file_exists($gridPath)) {
                throw new \RuntimeException('montage failed: ' . implode(' ', array_slice($o1, -3)));
            }

            // Fit/crop to exact platform size.
            $finalPath = "{$tmpDir}/collage.jpg";
            $cmd2 = sprintf(
                '%s %s -resize %s^ -gravity center -extent %s -quality 88 %s 2>&1',
                escapeshellarg($convert),
                escapeshellarg($gridPath),
                escapeshellarg($size),
                escapeshellarg($size),
                escapeshellarg($finalPath)
            );
            exec($cmd2, $o2, $c2);
            if ($c2 !== 0 || ! file_exists($finalPath)) {
                throw new \RuntimeException('resize failed');
            }

            $storageKey = 'generated/collages/' . Str::uuid() . '.jpg';
            $bytes = file_get_contents($finalPath);
            try { $this->disk()->put($storageKey, $bytes); }
            catch (\Throwable) { Storage::put($storageKey, $bytes); }

            return ['storage_key' => $storageKey, 'source' => 'collage', 'success' => true, 'tiles' => count($inPaths)];
        } catch (\Throwable $e) {
            Log::warning('[MediaGenerationService] makeCollage failed: ' . $e->getMessage());
            return ['storage_key' => null, 'source' => 'collage', 'success' => false, 'error' => $e->getMessage()];
        } finally {
            foreach (glob("{$tmpDir}/*") ?: [] as $f) { @unlink($f); }
            @rmdir($tmpDir);
        }
    }

    private function readImageBytes(string $key): ?string
    {
        try { return $this->disk()->get($key); }
        catch (\Throwable) {}
        try { return Storage::get($key); }
        catch (\Throwable) { return null; }
    }

    /**
     * Return a previously generated image for an identical request, if the file
     * still exists on disk. Lets us skip paying to regenerate the same creative.
     */
    private function cachedImage(string $cacheKey): ?array
    {
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && ! empty($cached['storage_key'])) {
            try {
                if ($this->disk()->exists($cached['storage_key'])) {
                    return array_merge($cached, ['cached' => true]);
                }
            } catch (\Throwable) {}
        }
        return null;
    }

    /**
     * Generate a platform-sized ad creative image via DALL-E (OpenAI).
     * Replicate's Flux 2 Pro path was removed — OpenAI is now the single
     * image-generation backend (see CLAUDE.md "Media resilience").
     */
    public function generateAdCreative(string $prompt, string $platform = 'default'): array
    {
        $size           = self::PLATFORM_SIZES[strtolower($platform)] ?? self::PLATFORM_SIZES['default'];
        $platformPrompt = "{$prompt}. Style: professional marketing creative for {$platform}. No text overlay.";

        $dalleSize = match (true) {
            str_starts_with($size, '1080x1080') => '1024x1024',
            str_starts_with($size, '1200x627')  => '1792x1024',
            str_starts_with($size, '1080x1920') => '1024x1792',
            str_starts_with($size, '1600x900')  => '1792x1024',
            default                             => '1024x1024',
        };
        return $this->generateImage($platformPrompt, ['size' => $dalleSize]);
    }

    /**
     * Generate a short video clip via OpenMontage (agentic video production —
     * replaces Replicate). OpenMontage has no non-interactive full-pipeline
     * entry point (see OpenMontageService docblock), so this writes a
     * production brief and returns a graceful "brief only" result — same
     * shape/spirit as the old Replicate no-token fallback — when a real mp4
     * cannot be produced headlessly. Never throws.
     *
     * @return array{storage_key: string|null, prompt: string, source: string, success: bool}
     */
    public function generateVideo(string $prompt, array $options = []): array
    {
        $result = $this->openMontage->renderShortClip([
            'prompt'       => $prompt,
            'platform'     => $options['platform']     ?? 'default',
            'duration_sec' => $options['duration_sec'] ?? 5,
            'aspect_ratio' => $options['aspect_ratio'] ?? '9:16',
            'content_type' => $options['content_type'] ?? null,
            'business_id'  => $this->businessIdOverride,
        ]);

        if ($result !== null) {
            return $result;
        }

        Log::info("[MediaGenerationService] OpenMontage unavailable/disabled — returning video brief only.");
        return [
            'storage_key' => null,
            'prompt'      => $prompt,
            'source'      => 'script_brief',
            'success'     => true,
            'brief'       => [
                'script'       => $prompt,
                'duration_sec' => $options['duration_sec'] ?? 5,
                'aspect_ratio' => $options['aspect_ratio'] ?? '9:16',
                'note'         => 'Enable VIDEO_GEN_ENABLED and install OpenMontage (deploy/install-media-services.sh) to produce a production brief.',
            ],
        ];
    }

    /**
     * Render a branded video using a Remotion template.
     *
     * Templates live at resources/remotion/src/{TemplateName}.tsx and are
     * registered in resources/remotion/src/Root.tsx. Props are passed as JSON
     * to `npx remotion render` and validated by the template's zod schema.
     *
     * Render time on the VPS is ~45-90s for a 15s vertical clip. Heavy — only
     * call from a queue worker, not in the request cycle.
     *
     * @param string $templateName  Composition id (e.g. 'ClinicStatsCard')
     * @param array  $props         Props matching the template's schema
     * @return array{storage_key: string|null, source: string, success: bool}
     */
    public function renderBrandedVideo(string $templateName, array $props): array
    {
        // Validate template name (avoid shell injection — must be PascalCase id)
        if (! preg_match('/^[A-Z][A-Za-z0-9]+$/', $templateName)) {
            return ['storage_key' => null, 'source' => 'invalid_template', 'success' => false, 'error' => 'Template name must be PascalCase alphanumeric.'];
        }

        $remotionDir = base_path('resources/remotion');
        if (! is_dir($remotionDir . '/node_modules')) {
            return [
                'storage_key' => null,
                'source'      => 'not_installed',
                'success'     => false,
                'error'       => 'Remotion not installed on this host. Run `cd resources/remotion && npm install` on the VPS.',
            ];
        }

        $uuid     = (string) Str::uuid();
        $tempDir  = storage_path('app/temp/remotion-out');
        @mkdir($tempDir, 0775, true);
        $outPath  = $tempDir . '/' . $uuid . '.mp4';
        $propsArg = escapeshellarg(json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        // Use bundled output if present (~5x faster than re-bundling each call),
        // otherwise let Remotion bundle on the fly. `npx remotion bundle` writes
        // to ./build/ by default.
        $bundlePath = $remotionDir . '/build';
        $entry      = is_dir($bundlePath) ? escapeshellarg($bundlePath) : escapeshellarg('src/index.ts');

        $cmd = sprintf(
            'cd %s && npx --no-install remotion render %s %s %s --props=%s --log=error 2>&1',
            escapeshellarg($remotionDir),
            $entry,
            escapeshellarg($templateName),
            escapeshellarg($outPath),
            $propsArg
        );

        $startedAt = microtime(true);
        $output    = [];
        $exitCode  = 0;
        exec($cmd, $output, $exitCode);
        $tookMs = (int) ((microtime(true) - $startedAt) * 1000);

        if ($exitCode !== 0 || ! file_exists($outPath)) {
            Log::error("[MediaGenerationService] Remotion render failed", [
                'template' => $templateName,
                'exit'     => $exitCode,
                'took_ms'  => $tookMs,
                'output'   => implode("\n", array_slice($output, -20)),
            ]);
            return [
                'storage_key' => null,
                'source'      => 'remotion:failed',
                'success'     => false,
                'error'       => "Remotion exit {$exitCode}: " . implode(' | ', array_slice($output, -3)),
            ];
        }

        $storageKey = 'generated/videos/branded/' . $uuid . '.mp4';
        $bytes      = file_get_contents($outPath);
        try {
            $this->disk()->put($storageKey, $bytes);
        } catch (\Throwable) {
            Storage::put($storageKey, $bytes);
        }
        @unlink($outPath);

        Log::info("[MediaGenerationService] Remotion render ok", [
            'template'    => $templateName,
            'storage_key' => $storageKey,
            'took_ms'     => $tookMs,
            'size_bytes'  => strlen($bytes),
        ]);

        return [
            'storage_key' => $storageKey,
            'template'    => $templateName,
            'source'      => 'remotion:' . $templateName,
            'success'     => true,
            'took_ms'     => $tookMs,
        ];
    }

    /**
     * Generate a voiceover via OmniVoice-Studio (local, self-hosted — replaces
     * ElevenLabs). Default voice "alloy". Override via options.voice_id.
     * Returns the same shape the ElevenLabs code returned; never throws —
     * OmniVoiceService::speak() already swallows every failure and returns
     * null, which we translate into the standard failure shape here.
     *
     * @return array{storage_key: string|null, source: string, success: bool}
     */
    public function generateVoiceover(string $text, array $options = []): array
    {
        $voice  = $options['voice_id'] ?? null;
        $result = $this->omniVoice->speak($text, $voice, [
            'model'           => $options['model_id']        ?? 'tts-1',
            'response_format' => $options['response_format']  ?? 'mp3',
        ]);

        if ($result !== null) {
            return [
                'storage_key' => $result['storage_key'],
                'voice_id'    => $result['voice'],
                'source'      => $result['source'],
                'success'     => true,
            ];
        }

        Log::info("[MediaGenerationService] OmniVoice unavailable/disabled — skipping voiceover.");
        return [
            'storage_key' => null,
            'source'      => 'no_voice',
            'success'     => false,
            'note'        => 'OmniVoice is disabled or unreachable — check OMNIVOICE_ENABLED / OMNIVOICE_BASE_URL and that the container is running.',
        ];
    }

    /**
     * Remove background from an existing image using ImageService.
     * Falls back gracefully if ImageService / ImageMagick is unavailable.
     */
    public function removeBackground(string $storageKey): array
    {
        try {
            $content  = $this->disk()->get($storageKey);
            $tempPath = storage_path('app/temp/' . Str::uuid() . '.png');
            @mkdir(dirname($tempPath), 0755, true);
            file_put_contents($tempPath, $content);

            $outputPath = $this->imageService->removeBackground($tempPath, ['fuzz' => 10, 'bg_color' => '#FFFFFF']);
            $outputKey  = 'processed/bg_removed_' . Str::uuid() . '.png';

            $this->disk()->put($outputKey, file_get_contents($outputPath));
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
            $content  = $this->disk()->get($storageKey);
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
            $this->disk()->put($outputKey, file_get_contents($outputPath));
            @unlink($tempPath);
            @unlink($outputPath);

            return ['storage_key' => $outputKey, 'source_key' => $storageKey, 'success' => true];
        } catch (\Throwable $e) {
            Log::error("[MediaGenerationService] enhanceImage failed: " . $e->getMessage());
            return ['storage_key' => $storageKey, 'success' => false, 'error' => $e->getMessage()];
        }
    }
}
