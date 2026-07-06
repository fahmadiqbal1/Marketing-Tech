<?php

return [

    /*
    |--------------------------------------------------------------------------
    | OmniVoice-Studio — local, OpenAI-compatible TTS/STT (ElevenLabs replacement)
    |--------------------------------------------------------------------------
    | Self-hosted via docker-compose.omnivoice.yml, bound to 127.0.0.1:3900
    | (verified default port from OmniVoice's docs/install/docker.md). The
    | REST API is OpenAI-shaped: POST {base_url}/v1/audio/speech (see
    | app/Services/Media/OmniVoiceService.php for the exact request/response
    | contract, taken from the project's "#openai-api" README section).
    |
    | No auth is required by default — OMNIVOICE_TOKEN only matters for a
    | future "remote-backend" bearer-auth deployment (docs/remote-gpu.md).
    |
    | 'voice' defaults to 'alloy' (an OpenAI-compatible voice name OmniVoice
    | accepts out of the box). The TTS *engine* itself (OMNIVOICE_TTS_BACKEND)
    | is deliberately left at the image default (built-in OmniVoice engine,
    | 600+ languages, CPU-capable) rather than opting into the heavyweight
    | engines (MOSS-TTS-v1.5 ~16GB, dots.tts ~9GB) — the VPS has a 2 vCPU /
    | 7.5 GB budget. See docs/media-services.md.
    */
    'omnivoice' => [
        'base_url' => env('OMNIVOICE_BASE_URL', 'http://127.0.0.1:3900'),
        'token'    => env('OMNIVOICE_TOKEN'),
        'enabled'  => env('OMNIVOICE_ENABLED', true),
        'voice'    => env('OMNIVOICE_VOICE', 'alloy'),
    ],

    /*
    |--------------------------------------------------------------------------
    | OpenMontage — agentic video production (Replicate video replacement)
    |--------------------------------------------------------------------------
    | NOT a hosted API. OpenMontage is an installed pipeline (Python venv +
    | remotion-composer under 'path') that is driven turn-by-turn by an AI
    | coding assistant per its own AGENT_GUIDE.md ("Rule Zero" — production
    | must go through pipeline_defs/*.yaml + stage director skills). It ships
    | no non-interactive "render this brief and exit" CLI entry point.
    |
    | See App\Services\Media\OpenMontageService::renderShortClip() for exactly
    | how this constraint is handled (writes a production brief a session can
    | pick up + runs the one real documented non-interactive command,
    | `make preflight`, to confirm the install is ready) and
    | docs/media-services.md for the operator workflow.
    */
    'openmontage' => [
        'path'    => env('OPENMONTAGE_PATH', '/opt/openmontage'),
        'enabled' => env('VIDEO_GEN_ENABLED', false),
        'timeout' => (int) env('OPENMONTAGE_TIMEOUT', 900),
    ],

    /*
    |--------------------------------------------------------------------------
    | Image generation model (OpenAI images endpoint)
    |--------------------------------------------------------------------------
    | gpt-image-1 (default) returns b64_json and takes quality low|medium|high;
    | dall-e-3 returns a signed url and takes quality standard|hd.
    | MediaGenerationService::generateImage handles both shapes.
    */
    'image_model' => env('MEDIA_IMAGE_MODEL', 'gpt-image-1'),

];
