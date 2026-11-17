<?php

namespace App\Services\Campaign;

use App\Jobs\ProcessCampaignRequest;
use App\Models\Business;
use App\Models\ContentCalendar;
use App\Services\ApiCredentialService;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Handles inline button callbacks for pending campaign previews.
 * approve → creates ContentCalendar entries per platform
 * regenerate → re-dispatches ProcessCampaignRequest with a creativity nudge
 * requestEdit → prompts user to send back changes via Telegram
 */
class CampaignApprovalService
{
    /**
     * Resolved per call rather than cached on $this — a request may handle
     * callbacks for whichever tenant the inbound webhook resolved. Was the
     * unbound container singleton unconditionally (always the global-default
     * bot token, not this tenant's own) — found live via adversarial audit,
     * 2026-08-20, alongside the identical gap in HiringApprovalService.
     */
    private function telegram(?string $businessId): TelegramBotService
    {
        $default = app(TelegramBotService::class);
        if ($businessId === null) {
            return $default;
        }
        $business = Business::find($businessId);
        if (! $business) {
            return $default;
        }
        try {
            // forBusiness() throws if the business has no bot token saved —
            // a lesser failure (notify via the global bot) than crashing the
            // whole approve() flow over a missing token.
            return $default->forBusiness($business, app(ApiCredentialService::class));
        } catch (\Throwable) {
            return $default;
        }
    }

    public function approve(string $campaignId, int $chatId, int $msgId, string $businessId): void
    {
        $pending = Cache::get("pending_campaign:{$campaignId}");
        $telegram = $this->telegram($businessId);

        if (! $pending || ($pending['business_id'] ?? null) !== $businessId) {
            $telegram->sendMessage($chatId,
                '⚠️ Campaign draft expired (24h limit). Please resend your request.');

            return;
        }

        $brief = CampaignBrief::fromArray($pending['brief']);
        $preview = $pending['preview'] ?? [];
        $created = [];

        foreach ($brief->targetPlatforms as $platform) {
            $variant = $preview['variants'][$platform] ?? null;
            if (! $variant) {
                continue;
            }

            try {
                ContentCalendar::create([
                    'business_id' => $businessId,
                    'title' => $brief->keyMessage,
                    'platform' => $platform,
                    'content_type' => $brief->getFormatForPlatform($platform),
                    'draft_content' => $variant['caption'],
                    'status' => 'scheduled',
                    'moderation_status' => 'auto_approved',
                    'scheduled_at' => $brief->getOptimalPostTime($platform),
                    'hashtags' => $variant['hashtags'] ?? '',
                    'metadata' => [
                        'campaign_id' => $campaignId,
                        'campaign_type' => $brief->campaignType,
                        'tone' => $brief->tone,
                        'source' => 'telegram_campaign',
                    ],
                ]);
                $created[] = $platform;
            } catch (\Throwable $e) {
                Log::warning('CampaignApprovalService: failed to create calendar entry', [
                    'platform' => $platform,
                    'campaign_id' => $campaignId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Cache::forget("pending_campaign:{$campaignId}");

        $telegram->editMessage(
            $chatId, $msgId,
            '✅ *Scheduled!* Content queued for: '.implode(', ', $created)."\n"
            .'Posts will go live at optimal times. Use /jobs to monitor progress.'
        );

        Log::info('CampaignApprovalService: campaign approved', [
            'campaign_id' => $campaignId,
            'platforms' => $created,
        ]);
    }

    public function regenerate(string $campaignId, int $chatId, int $msgId, string $businessId): void
    {
        $telegram = $this->telegram($businessId);
        $pending = Cache::get("pending_campaign:{$campaignId}");
        if (! $pending || ($pending['business_id'] ?? null) !== $businessId) {
            $telegram->editMessage($chatId, $msgId,
                '⚠️ Campaign draft expired. Please resend your original request.');

            return;
        }

        $telegram->editMessage($chatId, $msgId, '🔄 Regenerating with a different creative direction...');
        Cache::forget("pending_campaign:{$campaignId}");

        // Re-dispatch with a creativity nudge appended to the key message
        ProcessCampaignRequest::dispatch(
            $businessId,
            $chatId,
            $pending['brief']['key_message'].' — try a completely different creative direction',
            $pending['preview']['media_key'] ?? null,
            'none',
        )->onQueue('agents');
    }

    public function requestEdit(string $campaignId, int $chatId, int $msgId, string $businessId): void
    {
        $pending = Cache::get("pending_campaign:{$campaignId}");
        if (! $pending || ($pending['business_id'] ?? null) !== $businessId) {
            $this->telegram($businessId)->editMessage($chatId, $msgId, '⚠️ Campaign draft expired or belongs to another business.');

            return;
        }

        $this->telegram($businessId)->editMessage(
            $chatId, $msgId,
            "✏️ *Edit mode* — Reply with your changes:\n\n"
            ."e.g. \"Make the tone more casual\" or \"Change the CTA to 'Visit us now'\" or \"Target LinkedIn and Twitter only\"\n\n"
            .'Your campaign draft is saved for 24 hours.'
        );
    }
}
