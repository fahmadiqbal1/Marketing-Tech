<?php

namespace App\Jobs;

use App\Models\Business;
use App\Models\ContentCalendar;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Free-text / photo "make me a campaign" request from Telegram → routed into
 * the SAME proven pipeline the dashboard + weekly planner use:
 *
 *   create ContentCalendar entry (pending) → EnrichCalendarEntryJob
 *   (refine copy + hashtags + image/video + compliance) → approval card.
 *
 * Previously this job depended on three classes that were never built
 * (CampaignIntentAnalyzer, CampaignBrief, AutonomousCampaignService) and
 * crashed every time. Rather than maintain a parallel half-built campaign
 * engine, we reuse the one that works. One path, one set of bugs.
 */
class ProcessCampaignRequest implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int   $tries   = 2;
    public int   $timeout = 120;
    public array $backoff = [20, 60];

    public function __construct(
        private readonly int     $chatId,
        private readonly string  $instruction,
        private readonly ?string $mediaKey,     // storage key or null
        private readonly string  $mediaType,    // 'image' | 'video' | 'none'
    ) {
        $this->onQueue('agents');
    }

    public function handle(TelegramBotService $telegram): void
    {
        $business = $this->resolveBusiness();
        if (! $business) {
            Log::warning('ProcessCampaignRequest: no business for chat', ['chat_id' => $this->chatId]);
            return;
        }

        // Pick the target platform — the business's first connected account,
        // else instagram as a sensible default for a clinic.
        $platform = $business->socialAccounts()
            ->where('is_connected', true)
            ->orderBy('platform')
            ->value('platform') ?? 'instagram';

        // Map media into the metadata slots EnrichCalendarEntryJob + publishers read.
        $metadata = ['source' => 'telegram_freetext'];
        if ($this->mediaKey && $this->mediaType === 'image') {
            $metadata['image'] = ['storage_key' => $this->mediaKey, 'source' => 'owner_upload'];
        } elseif ($this->mediaKey && $this->mediaType === 'video') {
            $metadata['video'] = ['storage_key' => $this->mediaKey, 'source' => 'owner_upload'];
        }

        $entry = ContentCalendar::create([
            'id'                => (string) Str::uuid(),
            'business_id'       => $business->id,
            'title'             => Str::limit($this->instruction, 120),
            'platform'          => $platform,
            'content_type'      => $platform === 'tiktok' ? 'reel' : 'post',
            'draft_content'     => $this->instruction,
            'status'            => 'scheduled',
            'moderation_status' => 'pending',
            'scheduled_at'      => now()->addDay()->setTime(9, 0),
            'metadata'          => $metadata,
        ]);

        // Enrich → refines copy, hashtags, image/video, compliance, then fires
        // the Telegram approval card.
        EnrichCalendarEntryJob::dispatch($entry->id);

        // Bind the tenant bot so the ack uses the right token.
        try {
            $bot = $telegram->forBusiness($business, app(\App\Services\ApiCredentialService::class));
        } catch (\Throwable) {
            $bot = $telegram;
        }
        $bot->sendMessage(
            $this->chatId,
            "✅ Got it — drafting a *{$platform}* post from that. "
            . "You'll get an approval card here shortly to review, edit, or approve."
        );

        Log::info('ProcessCampaignRequest: routed to calendar pipeline', [
            'chat_id'  => $this->chatId,
            'entry_id' => $entry->id,
            'platform' => $platform,
        ]);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('ProcessCampaignRequest: failed', [
            'chat_id' => $this->chatId,
            'error'   => $e->getMessage(),
        ]);
        try {
            app(TelegramBotService::class)->sendMessage(
                $this->chatId,
                '⚠️ Could not start that post. Please try again or rephrase.'
            );
        } catch (\Throwable) {}
    }

    private function resolveBusiness(): ?Business
    {
        return Business::all()->first(function (Business $b) {
            $allowed = (array) ($b->settings['telegram_allowed_chat_ids'] ?? []);
            return in_array($this->chatId, array_map('intval', $allowed), true);
        });
    }
}
