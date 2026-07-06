<?php

namespace App\Services\Media;

use App\Models\SystemEvent;
use App\Services\ApiCredentialService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * OpenMontage bridge — agentic video production (Replicate video replacement).
 *
 * IMPORTANT — researched, not guessed: OpenMontage ships NO non-interactive
 * "render this brief and exit" CLI entry point. Its own AGENT_GUIDE.md
 * ("Rule Zero — All Production Goes Through A Pipeline") states every video
 * production request must be driven stage-by-stage by an AI coding assistant
 * reading pipeline_defs/<name>.yaml + skills/pipelines/<name>/<stage>-director.md:
 *
 *   "Do NOT: Write ad-hoc Python scripts to call tools directly... The
 *    intelligence is in the skills, not in improvised code."
 *
 * There is no `make render` / `python render.py --prompt "..."` target.
 * `make demo` / `render_demo.py` only replay 3 fixed, curated zero-key demos
 * and are explicitly scoped to those (not arbitrary prompts).
 *
 * Given that, this service does the honest, documented thing a queued worker
 * CAN safely do without spawning an unbounded agent session of its own:
 *
 *   1. Match the brief to a pipeline in `pipeline_defs/*.yaml`.
 *   2. Write a production brief (prompt + pipeline + platform/aspect ratio)
 *      into a per-run workdir under the install path — real input an
 *      operator or agent session can pick up and execute per OpenMontage's
 *      own contract.
 *   3. Shell out to the one real, documented, non-interactive command that
 *      exists — the Makefile's `preflight` target (runs `tool_registry`
 *      discovery) — to confirm the install/env is actually ready.
 *   4. Return a graceful "brief_only" result (no rendered mp4), mirroring the
 *      old Replicate no-token fallback shape.
 *
 * See docs/media-services.md for the operator workflow that finishes these
 * briefs (pointing an AI coding assistant at the OpenMontage install dir).
 */
class OpenMontageService
{
    public function __construct(private readonly ApiCredentialService $credentials) {}

    private function path(): string
    {
        return rtrim((string) config('media.openmontage.path', '/opt/openmontage'), '/');
    }

    private function enabled(): bool
    {
        return (bool) config('media.openmontage.enabled', false);
    }

    private function timeout(): int
    {
        return (int) config('media.openmontage.timeout', 900);
    }

    /**
     * @param  array{prompt: string, platform?: string, duration_sec?: int, aspect_ratio?: string, content_type?: string, business_id?: string|null} $brief
     * @return array{storage_key: string|null, prompt: string, source: string, success: bool, brief?: array, brief_path?: string, note?: string}|null
     */
    public function renderShortClip(array $brief): ?array
    {
        $prompt = trim((string) ($brief['prompt'] ?? ''));
        if ($prompt === '') {
            return null;
        }

        if (! $this->enabled()) {
            Log::info('[OpenMontageService] VIDEO_GEN_ENABLED is false — skipping video generation.');

            return null;
        }

        if (! is_dir($this->path())) {
            Log::warning("[OpenMontageService] install path not found: {$this->path()}");
            SystemEvent::emit(
                type: 'media.openmontage.not_installed',
                message: "OpenMontage not found at {$this->path()} — run deploy/install-media-services.sh on the VPS.",
                severity: 'info',
                source: 'OpenMontageService',
            );

            return null;
        }

        $lock = Cache::lock('openmontage:run-lock', $this->timeout() + 30);
        if (! $lock->get()) {
            Log::info('[OpenMontageService] another render is already in progress — bounded to one run at a time, skipping.');

            return null;
        }

        try {
            $runId   = (string) Str::uuid();
            $workDir = $this->path() . '/projects/marketing-tech/' . $runId;
            @mkdir($workDir, 0775, true);

            $pipeline = $this->matchPipeline($brief);

            $briefPayload = [
                'run_id'       => $runId,
                'pipeline'     => $pipeline,
                'prompt'       => $prompt,
                'platform'     => $brief['platform']     ?? 'default',
                'duration_sec' => $brief['duration_sec'] ?? 5,
                'aspect_ratio' => $brief['aspect_ratio'] ?? '9:16',
                'created_at'   => now()->toIso8601String(),
            ];
            $briefPath = $workDir . '/brief.json';
            @file_put_contents($briefPath, json_encode($briefPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $openAiKey = $this->credentials->retrieve('OPENAI_API_KEY', $brief['business_id'] ?? null)
                ?? $this->credentials->retrieveAnyStored('OPENAI_API_KEY');

            // The only genuinely non-interactive, documented command that
            // exists (Makefile `preflight` target — runs tool_registry
            // discovery, no agent loop). It validates readiness; it does NOT
            // render a video — see class docblock for why.
            $result = Process::path($this->path())
                ->timeout($this->timeout())
                ->env(array_filter(['OPENAI_API_KEY' => $openAiKey]))
                ->run('make preflight');

            $preflightOk = $result->successful();
            if (! $preflightOk) {
                Log::warning('[OpenMontageService] make preflight failed', ['output' => $result->errorOutput()]);
            }

            Log::info('[OpenMontageService] production brief written — awaiting an agent-driven run.', [
                'brief_path'   => $briefPath,
                'pipeline'     => $pipeline,
                'preflight_ok' => $preflightOk,
            ]);

            SystemEvent::emit(
                type: 'media.openmontage.brief_queued',
                message: "OpenMontage has no headless full-pipeline entry point — wrote a production brief to {$briefPath} (pipeline: {$pipeline}). An operator/agent session pointed at {$this->path()} must execute it per OpenMontage's AGENT_GUIDE.md.",
                severity: 'info',
                source: 'OpenMontageService',
                payload: ['run_id' => $runId, 'pipeline' => $pipeline, 'preflight_ok' => $preflightOk],
            );

            return [
                'storage_key' => null,
                'prompt'      => $prompt,
                'source'      => 'openmontage:brief_only',
                'success'     => true,
                'brief'       => $briefPayload,
                'brief_path'  => $briefPath,
                'note'        => 'OpenMontage has no non-interactive full-pipeline entry point — this brief needs an agent-driven session to execute. See docs/media-services.md.',
            ];
        } catch (\Throwable $e) {
            Log::error('[OpenMontageService] renderShortClip failed: ' . $e->getMessage());
            SystemEvent::emit(
                type: 'media.openmontage.error',
                message: 'OpenMontage brief generation failed: ' . $e->getMessage(),
                severity: 'warning',
                source: 'OpenMontageService',
            );

            return null;
        } finally {
            $lock->release();
        }
    }

    /** Best-effort pipeline_defs/*.yaml match from the brief's shape. Falls back to 'clip-factory'. */
    private function matchPipeline(array $brief): string
    {
        $contentType = strtolower((string) ($brief['content_type'] ?? ''));

        return match (true) {
            str_contains($contentType, 'explain')    => 'animated-explainer',
            str_contains($contentType, 'documentary') => 'documentary-montage',
            str_contains($contentType, 'talking')     => 'talking-head',
            str_contains($contentType, 'avatar')      => 'avatar-spokesperson',
            default                                   => 'clip-factory',
        };
    }
}
