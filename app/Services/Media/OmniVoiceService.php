<?php

namespace App\Services\Media;

use App\Models\SystemEvent;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * OmniVoice-Studio client — local, self-hosted, OpenAI-compatible TTS.
 * Replaces ElevenLabs (see CLAUDE.md "Media resilience").
 *
 * Deployed via docker-compose.omnivoice.yml on 127.0.0.1:3900 (verified
 * default port — docs/install/docker.md). Endpoints used, taken verbatim
 * from OmniVoice's README "#openai-api" section:
 *
 *   POST {base_url}/v1/audio/speech
 *     body: {model: "tts-1"|"tts-1-hd", voice: "<name or cloned profile id>",
 *            input: "<text>", response_format: "mp3"|"wav"|"flac"|"opus"|"pcm"}
 *     -> raw audio bytes
 *
 *   GET {base_url}/health
 *     -> {"status": "ok", "device": ..., "version": "..."}
 *
 * No API key is required by default (OmniVoice ships with no auth) —
 * OMNIVOICE_TOKEN is only meaningful for a "remote-backend" bearer-auth
 * deployment down the line.
 */
class OmniVoiceService
{
    private ?Filesystem $diskCache = null;

    private function baseUrl(): string
    {
        return rtrim((string) config('media.omnivoice.base_url', 'http://127.0.0.1:3900'), '/');
    }

    private function enabled(): bool
    {
        return (bool) config('media.omnivoice.enabled', true);
    }

    private function token(): ?string
    {
        $token = config('media.omnivoice.token');

        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * Cheap liveness probe — GET /health. Never throws.
     */
    public function health(): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        try {
            $resp = Http::timeout(5)->get($this->baseUrl() . '/health');

            return $resp->ok() && ($resp->json('status') === 'ok');
        } catch (\Throwable $e) {
            Log::info('[OmniVoiceService] health check failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Synthesize speech for $text via OmniVoice's OpenAI-compatible
     * POST /v1/audio/speech. Stores the returned audio and returns
     * ['storage_key'=>, 'voice'=>, 'source'=>'omnivoice', 'success'=>true].
     *
     * Returns null (never throws) when OmniVoice is disabled, unreachable,
     * or errors — callers MUST treat null as "no voiceover produced" and
     * continue gracefully, same as every other media fallback in this app.
     *
     * @return array{storage_key: string, voice: string, source: string, success: bool}|null
     */
    public function speak(string $text, ?string $voice = null, array $options = []): ?array
    {
        if (! $this->enabled()) {
            Log::info('[OmniVoiceService] disabled via OMNIVOICE_ENABLED=false — skipping voiceover.');

            return null;
        }

        $text = trim($text);
        if ($text === '') {
            return null;
        }

        $voice          = $voice ?: (string) config('media.omnivoice.voice', 'alloy');
        $model          = $options['model']           ?? 'tts-1';
        $responseFormat = $options['response_format'] ?? 'mp3';

        try {
            $request = Http::timeout(60);
            if ($token = $this->token()) {
                $request = $request->withToken($token);
            }

            $resp = $request->post($this->baseUrl() . '/v1/audio/speech', [
                'model'           => $model,
                'voice'           => $voice,
                'input'           => $text,
                'response_format' => $responseFormat,
            ]);

            if ($resp->failed()) {
                throw new \RuntimeException("OmniVoice TTS error (HTTP {$resp->status()}): " . $resp->body());
            }

            $ext        = in_array($responseFormat, ['mp3', 'wav', 'flac', 'opus', 'pcm'], true) ? $responseFormat : 'mp3';
            $storageKey = 'generated/audio/' . Str::uuid() . '.' . $ext;

            try {
                $this->disk()->put($storageKey, $resp->body());
            } catch (\Throwable) {
                Storage::put($storageKey, $resp->body());
            }

            return [
                'storage_key' => $storageKey,
                'voice'       => $voice,
                'source'      => 'omnivoice',
                'success'     => true,
            ];
        } catch (\Throwable $e) {
            Log::warning('[OmniVoiceService] speak failed: ' . $e->getMessage());
            SystemEvent::emit(
                type: 'media.omnivoice.unavailable',
                message: 'OmniVoice TTS call failed — voiceover skipped: ' . $e->getMessage(),
                severity: 'warning',
                source: 'OmniVoiceService',
            );

            return null;
        }
    }

    /**
     * Same MinIO→local fallback convention MediaGenerationService::disk() uses,
     * duplicated here so this service is usable standalone (health checks,
     * future agent tools, MCP wiring) without depending on MediaGenerationService.
     */
    private function disk(): Filesystem
    {
        if ($this->diskCache) {
            return $this->diskCache;
        }

        try {
            $d = Storage::disk('minio');
            $d->getAdapter();

            return $this->diskCache = $d;
        } catch (\Throwable) {
            return $this->diskCache = Storage::disk(config('filesystems.default', 'local'));
        }
    }
}
