<?php

namespace App\Jobs;

use App\Models\Candidate;
use App\Models\JobPosting;
use App\Services\AI\AnthropicService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * AI-screens an inbound applicant: scores CV fit against the job (0–100) and a
 * one-line rationale, then moves them to the "screening" stage. Best-effort —
 * if AI is unavailable the candidate simply stays in "applied" for manual review.
 */
class ScreenCandidateJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public string $candidateId)
    {
        $this->onQueue('hiring');
    }

    public function handle(): void
    {
        $candidate = Candidate::withoutGlobalScopes()->find($this->candidateId);
        if (! $candidate || empty($candidate->cv_raw)) {
            return;
        }

        $job = $candidate->applied_job_id
            ? JobPosting::withoutGlobalScopes()->find($candidate->applied_job_id)
            : null;

        $jobBlock = $job
            ? "JOB: {$job->title}\nLevel: {$job->level}\nDescription:\n" . mb_substr((string) $job->description, 0, 2500)
            : 'No specific job — assess general employability.';

        $cv = mb_substr((string) $candidate->cv_raw, 0, 6000);

        $prompt = <<<PROMPT
You are a hiring screener. Score how well this candidate fits the role from 0-100
and give a one-sentence rationale. Reply ONLY with JSON:
{"score": <int 0-100>, "rationale": "<one sentence>", "recommend": <true|false>}

{$jobBlock}

CANDIDATE CV:
{$cv}
PROMPT;

        try {
            $raw = app(AnthropicService::class)->complete($prompt, 'claude-haiku-4-5-20251001', 400, 0.0);
            $data = json_decode(trim(preg_replace('/^```json|```$/m', '', (string) $raw)), true);

            if (is_array($data) && isset($data['score'])) {
                $candidate->forceFill([
                    'score'           => max(0, min(100, (int) $data['score'])),
                    'pipeline_stage'  => 'screening',
                    'pipeline_notes'  => 'Auto-screened: ' . mb_substr((string) ($data['rationale'] ?? ''), 0, 500),
                    'stage_updated_at'=> now(),
                ])->save();
            }
        } catch (\Throwable $e) {
            Log::warning('ScreenCandidateJob failed', ['candidate' => $this->candidateId, 'error' => $e->getMessage()]);
        }
    }
}
