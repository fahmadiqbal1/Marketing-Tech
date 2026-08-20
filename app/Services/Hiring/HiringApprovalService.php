<?php

namespace App\Services\Hiring;

use App\Jobs\ProcessHiringRequest;
use App\Models\JobPosting;
use App\Models\SystemEvent;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Handles inline button callbacks for pending job post drafts.
 * approve → creates JobPosting entry (status=active)
 * regen   → re-dispatches ProcessHiringRequest
 * edit    → prompts user to send edits via Telegram
 * cancel  → edits message with cancellation notice
 */
class HiringApprovalService
{
    // No constructor — avoids circular dependency with TelegramBotService

    /**
     * Resolved lazily, per call — never cached on $this, since a single
     * request can legitimately handle callbacks for whichever tenant the
     * inbound webhook resolved. $businessId null falls back to the global
     * default bot (only reachable if a cached draft predates this fix and
     * has no business_id of its own).
     */
    private function telegram(?string $businessId): TelegramBotService
    {
        $default = app(TelegramBotService::class);
        if ($businessId === null) {
            return $default;
        }
        $business = \App\Models\Business::find($businessId);
        if (! $business) {
            return $default;
        }
        try {
            // forBusiness() throws if the business has no bot token saved —
            // a real, if rare, case (token revoked between drafting and
            // approving this callback). The approval itself must still
            // proceed; falling back to the global bot for the notification
            // is a lesser failure than crashing the whole approve() flow.
            return $default->forBusiness($business, app(\App\Services\ApiCredentialService::class));
        } catch (\Throwable) {
            return $default;
        }
    }

    public function approve(string $jobPostId, int $chatId, int $msgId): void
    {
        $pending = Cache::get("pending_job_post:{$jobPostId}");
        $telegram = $this->telegram($pending['business_id'] ?? null);
        if (!$pending) {
            $telegram->editMessage($chatId, $msgId,
                '⚠️ Draft expired (24h limit). Please resend your request.');
            return;
        }

        // business_id absent means this draft predates the tenant-carrying
        // fix (or was somehow created without one) — refuse rather than
        // create an invisible, unowned posting. Found live via adversarial
        // audit, 2026-08-20: JobPosting::create() had no business_id at
        // all, so the row landed with business_id=null (BusinessScope's
        // auth()-based auto-stamp never fires in this webhook-callback
        // context) — invisible to the tenant's own careers page query,
        // while the bot told the owner "it's now live".
        if (empty($pending['business_id'])) {
            Log::error('HiringApprovalService: refusing to create a job posting with no business_id', [
                'job_post_id' => $jobPostId,
            ]);
            $telegram->editMessage($chatId, $msgId,
                '⚠️ This draft is missing tenant information and cannot be published. Please resend your request.');
            Cache::forget("pending_job_post:{$jobPostId}");
            return;
        }

        $brief = $pending['brief'];

        try {
            JobPosting::create([
                'business_id'     => $pending['business_id'],
                'title'           => $brief['title'],
                'department'      => $brief['department'],
                'location'        => $brief['location']        ?? 'Karachi',
                'employment_type' => $brief['employment_type'] ?? 'full_time',
                'level'           => $brief['level']           ?? 'mid',
                'description'     => $pending['description'],
                'requirements'    => $brief['requirements']    ?? [],
                'nice_to_have'    => $brief['nice_to_have']    ?? [],
                'salary_range'    => $brief['salary_range']    ?? null,
                'status'          => 'active',
                'metadata'        => ['auto_published' => false, 'source' => 'telegram_approval'],
            ]);
        } catch (\Throwable $e) {
            Log::error('HiringApprovalService: failed to create job posting', [
                'job_post_id' => $jobPostId,
                'error'       => $e->getMessage(),
            ]);
            $telegram->editMessage($chatId, $msgId,
                '⚠️ Failed to save job post. Please try again.');
            return;
        }

        SystemEvent::emit(
            type:       'job_posting_created',
            message:    "Job posting '{$brief['title']}' published via Telegram",
            severity:   'info',
            source:     'telegram',
            businessId: $pending['business_id'],
        );

        Cache::forget("pending_job_post:{$jobPostId}");

        $telegram->editMessage($chatId, $msgId,
            "✅ *Job post published!* '{$brief['title']}' is now live and accepting applications.");

        Log::info('HiringApprovalService: job posting approved', [
            'job_post_id' => $jobPostId,
            'title'       => $brief['title'],
        ]);
    }

    public function regenerate(string $jobPostId, int $chatId, int $msgId): void
    {
        $pending = Cache::get("pending_job_post:{$jobPostId}");
        $telegram = $this->telegram($pending['business_id'] ?? null);
        if (!$pending) {
            $telegram->editMessage($chatId, $msgId,
                '⚠️ Draft expired. Please resend your original request.');
            return;
        }

        $telegram->editMessage($chatId, $msgId,
            '🔄 Regenerating job description with a fresh approach...');

        Cache::forget("pending_job_post:{$jobPostId}");

        ProcessHiringRequest::dispatch(
            $pending['chat_id'],
            $pending['original_instruction'],
            $pending['business_id'],
        )->onQueue('agents');
    }

    public function requestEdit(string $jobPostId, int $chatId, int $msgId): void
    {
        $pending = Cache::get("pending_job_post:{$jobPostId}");
        $this->telegram($pending['business_id'] ?? null)->editMessage($chatId, $msgId,
            "✏️ *Edit mode* — Reply with your changes:\n\n"
            . "e.g. \"Make it senior level\" / \"Add Python as a requirement\" / \"Change location to Remote\"\n\n"
            . "_Your draft is saved for 24 hours._");
    }
}
