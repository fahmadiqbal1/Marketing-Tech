<?php

namespace App\Jobs;

use App\Models\Business;
use App\Models\Candidate;
use App\Models\JobPosting;
use App\Models\SystemEvent;
use App\Models\User;
use App\Services\ApiCredentialService;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Daily top-5 candidate digest (prioritisation layer only).
 *
 * For each active business, for each job with NEW screened candidates since the
 * last digest, ranks that job's non-rejected candidates by fit score and surfaces
 * the top 5 to the operator via Telegram (if configured) and email to the owner
 * (best-effort). ALL new candidates for the job are marked digested — the top-5
 * cut is purely about what we push; every candidate always stays visible in the
 * pipeline/portal, so nothing is ever hidden.
 */
class SendCandidateDigest implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public ?string $onlyBusinessId = null)
    {
        $this->onQueue('low');
    }

    public function handle(TelegramBotService $bot, ApiCredentialService $credentials): void
    {
        $businessIds = JobPosting::withoutGlobalScopes()
            ->where('status', 'active')
            ->when($this->onlyBusinessId, fn ($q) => $q->where('business_id', $this->onlyBusinessId))
            ->distinct()
            ->pluck('business_id');

        foreach ($businessIds as $businessId) {
            $business = Business::find($businessId);
            if (! $business || ! $business->is_active) {
                continue;
            }

            try {
                $this->digestForBusiness($business, $bot, $credentials);
            } catch (\Throwable $e) {
                Log::warning('[SendCandidateDigest] business failed', [
                    'business' => $business->slug,
                    'error'    => $e->getMessage(),
                ]);
            }
        }
    }

    private function digestForBusiness(Business $business, TelegramBotService $bot, ApiCredentialService $credentials): void
    {
        $jobs = JobPosting::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('status', 'active')
            ->get();

        $sections = [];
        $digestedIds = [];

        foreach ($jobs as $job) {
            $newForJob = Candidate::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->where('applied_job_id', $job->id)
                ->whereNull('digested_at')
                ->whereNotNull('score')                 // only AI-screened candidates
                ->where('pipeline_stage', '!=', 'rejected')
                ->get();

            if ($newForJob->isEmpty()) {
                continue;
            }

            $sections[] = self::composeJobDigest($job, $newForJob);
            $digestedIds = array_merge($digestedIds, $newForJob->pluck('id')->all());
        }

        if (empty($sections)) {
            return;
        }

        $message = self::composeDigest($business, $sections);

        // Mark EVERY new candidate digested — not just the surfaced top 5 — so the
        // next run only considers genuinely-new applicants. Nobody is hidden: this
        // flag never filters the portal.
        Candidate::withoutGlobalScopes()->whereIn('id', $digestedIds)->update(['digested_at' => now()]);

        // Telegram (only if the business has allowed chat ids + a bot token).
        $allowed = (array) ($business->settings['telegram_allowed_chat_ids'] ?? []);
        if (! empty($allowed)) {
            try {
                $tenantBot = $bot->forBusiness($business, $credentials);
                foreach ($allowed as $chatId) {
                    $tenantBot->sendMessage((int) $chatId, $message);
                }
            } catch (\Throwable $e) {
                Log::warning('[SendCandidateDigest] telegram send failed', [
                    'business' => $business->slug,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        // Email the owner (best-effort — the mailer may be unconfigured).
        $owner = User::where('business_id', $business->id)->orderBy('created_at')->first();
        if ($owner && $owner->email) {
            try {
                Mail::raw($message, function ($m) use ($owner, $business) {
                    $m->to($owner->email)->subject("Top candidates — {$business->name}");
                });
            } catch (\Throwable $e) {
                Log::warning('[SendCandidateDigest] email send failed', [
                    'business' => $business->slug,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        SystemEvent::emit(
            'hiring.candidate_digest.sent',
            "Sent candidate digest for {$business->name} (" . count($digestedIds) . ' new across ' . count($sections) . ' job(s))',
            'info',
            'hiring',
            $business->id,
            Business::class,
            ['new_candidates' => count($digestedIds), 'jobs' => count($sections)],
        );
    }

    /**
     * Build the per-job section: the top 5 candidates by score, in descending
     * score order. Public + static so it is directly unit-testable — pass a job
     * and its new candidates, get back exactly the surfaced slice as text.
     */
    public static function composeJobDigest(JobPosting $job, Collection $candidates): string
    {
        $top = $candidates
            ->sortByDesc(fn ($c) => (float) $c->score)
            ->take(5)
            ->values();

        $lines = ["📋 {$job->title} — top {$top->count()} of {$candidates->count()}"];

        foreach ($top as $i => $c) {
            $n = $i + 1;
            $score = $c->score !== null ? (int) round((float) $c->score) : '—';
            $summary = trim((string) ($c->pipeline_notes ?: $c->summary ?: ''));
            $summary = $summary !== '' ? ' — ' . mb_substr($summary, 0, 120) : '';
            $lines[] = "{$n}. {$c->name} ({$score}){$summary}";
        }

        return implode("\n", $lines);
    }

    /** Assemble the full digest message from the per-job sections. */
    public static function composeDigest(Business $business, array $sections): string
    {
        $portal = rtrim((string) config('app.url'), '/') . '/dashboard/candidates';

        return "🎯 Candidate digest — {$business->name}\n\n"
            . implode("\n\n", $sections)
            . "\n\nAll applicants remain in your pipeline: {$portal}";
    }
}
