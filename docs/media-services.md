# Local Media Services (OmniVoice + OpenMontage) — Ops Runbook

Replaces ElevenLabs (voiceover) and Replicate (video) with two self-hosted
services. See `CLAUDE.md` "Media resilience" for the one-line summary.

## OmniVoice-Studio (voiceover / TTS)

- **What**: [debpalash/OmniVoice-Studio](https://github.com/debpalash/OmniVoice-Studio),
  an open-source, self-hosted, OpenAI-compatible TTS/STT server. Runs as a
  Docker container on the VPS itself — no data leaves the server.
- **Install**: `docker-compose.omnivoice.yml` (tracked in git like
  `docker-compose.postgres.yml`). Start/update:
  ```bash
  docker compose -f docker-compose.omnivoice.yml up -d
  ```
- **Port**: `127.0.0.1:3900` (verified default from OmniVoice's
  `docs/install/docker.md` — loopback-only, matches the pattern used for
  Postgres).
- **Endpoints used** (from OmniVoice's README `#openai-api` section):
  - `POST /v1/audio/speech` — `{model: "tts-1"|"tts-1-hd", voice: "<name>", input: "<text>", response_format: "mp3"|"wav"|"flac"|"opus"|"pcm"}` → raw audio bytes.
  - `GET /health` — `{"status": "ok", "device": ..., "version": "..."}`.
  - No API key required by default. `OMNIVOICE_TOKEN` (Settings → Local media
    services) only matters for a future remote-backend bearer-auth deployment.
- **Engine**: deliberately left at the image's built-in default TTS engine
  (600+ languages, CPU-capable) rather than opting into a heavyweight engine
  (MOSS-TTS-v1.5 ~16 GB, dots.tts ~9 GB) — the VPS has a 2 vCPU / 7.5 GB budget.
  Change via `OMNIVOICE_TTS_BACKEND` in the compose file only if the VPS is
  upgraded later.
- **App wiring**: `App\Services\Media\OmniVoiceService::speak()` — called from
  `MediaGenerationService::generateVoiceover()`. Returns `null` (never throws)
  when OmniVoice is disabled, unreachable, or errors; a `SystemEvent` (severity
  `warning`) is logged so it's visible on the System page, and every caller
  already tolerates "no voiceover produced" gracefully.
- **Settings**: Settings → *Local media services* → Base URL / optional
  remote-backend token / Test connection (hits `GET /health`).
- **Config**: `config/media.php` → `omnivoice.*` (`OMNIVOICE_BASE_URL`,
  `OMNIVOICE_TOKEN`, `OMNIVOICE_ENABLED`, `OMNIVOICE_VOICE`).

## OpenMontage (video production)

- **What**: [calesthio/OpenMontage](https://github.com/calesthio/OpenMontage),
  an open-source **agentic** video production system — Python tools +
  `remotion-composer` (Remotion/React) + ffmpeg, driven by provider API keys
  (uses our `OPENAI_API_KEY` for `gpt-image-1` images + TTS).
- **Important — read before assuming this "just works" like a hosted API**:
  OpenMontage ships **no non-interactive "render this and exit" CLI entry
  point**. Its own `AGENT_GUIDE.md` states, verbatim, under "Rule Zero — All
  Production Goes Through A Pipeline":
  > "Do NOT: Write ad-hoc Python scripts to call tools directly... The
  > intelligence is in the skills, not in improvised code."

  Production is meant to be driven **stage-by-stage by an AI coding assistant**
  (Claude Code, Cursor, Copilot, Windsurf, Codex) reading `pipeline_defs/*.yaml`
  + `skills/pipelines/*/*-director.md`. `make demo` / `render_demo.py` only
  replay three fixed, curated zero-key demos and are explicitly scoped to
  those — not arbitrary prompts.
- **How this app wires it, given that constraint**:
  `App\Services\Media\OpenMontageService::renderShortClip()`:
  1. Matches the request to a pipeline under `pipeline_defs/*.yaml` (best-effort,
     by content type — falls back to `clip-factory`).
  2. Writes a production brief (`prompt`, `pipeline`, `platform`,
     `duration_sec`, `aspect_ratio`) to
     `{OPENMONTAGE_PATH}/projects/marketing-tech/{run_id}/brief.json`.
  3. Shells out (Symfony `Process`, bounded by `OPENMONTAGE_TIMEOUT`, one run
     at a time via a `Cache::lock`) to the one real, documented,
     non-interactive command OpenMontage actually has: the Makefile's
     `preflight` target (`tools.tool_registry` discovery) — to confirm the
     install/env is ready. This does **not** render a video.
  4. Returns a graceful "brief only" result (`storage_key: null`, `source:
     'openmontage:brief_only'`) — the queue worker never spawns an unbounded
     agent session of its own.
  5. Logs a `SystemEvent` pointing at the brief file.
- **Finishing a brief (operator workflow)**: open an AI coding assistant in
  `{OPENMONTAGE_PATH}` (default `/opt/openmontage`), point it at the newest
  `projects/marketing-tech/*/brief.json`, and ask it to produce that video per
  OpenMontage's own `AGENT_GUIDE.md` (pipeline → stage director skills → tools
  → self-review → your approval). This is a deliberate manual/agent-supervised
  step, not a bug — OpenMontage does not support a safe blind-automation path
  for full production today.
- **Install**: `deploy/install-media-services.sh` (idempotent) — starts
  OmniVoice, clones/updates OpenMontage into `/opt/openmontage`, sets up the
  Python venv + `requirements.txt` + `piper-tts`, runs `npm install` in
  `remotion-composer/`, and seeds `.env` from `.env.example` if absent. Run
  manually on the VPS:
  ```bash
  bash deploy/install-media-services.sh
  ```
- **Settings**: Settings → *Local media services* → "Video generation"
  Enabled/Disabled (`VIDEO_GEN_ENABLED`). Disabled by default — enabling it
  only unlocks brief-writing, not automatic rendering (see above).
- **Config**: `config/media.php` → `openmontage.*` (`OPENMONTAGE_PATH`,
  `VIDEO_GEN_ENABLED`, `OPENMONTAGE_TIMEOUT`).

## Agentic access (MCP)

`php artisan media:register-mcp` upserts a platform-level `mcp_servers` row
for OmniVoice's bundled MCP server so agents can drive audio generation via
the universal `mcp_tool`. OmniVoice mounts its MCP server on the running
backend at `/mcp` (streamable HTTP) and additionally ships a stdio shim
(`python -m backend.mcp_shim`) for stdio-only clients — this app's
`McpToolService` stdio transport is a single-request/response model, so the
shim is what's registered (see the command's docblock for the exact
command/env used). OpenMontage has **no MCP server** — nothing is registered
for it; see the operator workflow above instead.

## Removed

ElevenLabs and Replicate are fully removed from the product (settings fields,
`SettingsController`/`AgentController`/`DashboardController` provider cards,
`MediaGenerationService` methods, legal-page processor lists). Any remaining
mentions in the codebase are historical comments documenting the swap.
