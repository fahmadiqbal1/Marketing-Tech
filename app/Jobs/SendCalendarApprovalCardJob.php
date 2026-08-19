<?php

namespace App\Jobs;

use App\Models\Business;
use App\Models\ContentCalendar;
use App\Services\ApiCredentialService;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Sends a Telegram approval card (with inline Approve / Edit / Reject buttons)
 * to every allowed chat ID configured on the entry's business.
 *
 * Fired when a ContentCalendar row transitions to moderation_status = 'pending'.
 */
class SendCalendarApprovalCardJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public readonly string $calendarEntryId,
    ) {
        $this->onQueue('social');
    }

    public function handle(TelegramBotService $bot, ApiCredentialService $credentials): void
    {
        $entry = ContentCalendar::withoutGlobalScopes()->find($this->calendarEntryId);
        if (! $entry) {
            return;
        }

        if (! $entry->business_id) {
            Log::info('[SendCalendarApprovalCard] entry has no business — skipping', ['entry' => $entry->id]);
            return;
        }

        $business = Business::find($entry->business_id);
        if (! $business) {
            return;
        }

        $allowed = (array) ($business->settings['telegram_allowed_chat_ids'] ?? []);
        if (empty($allowed)) {
            // There's no chat to Telegram-notify by definition here — but this
            // used to be silent even to the operator. Drafts accumulated in
            // 'pending' forever with nothing anywhere surfacing why. Emit a
            // SystemEvent so it's at least visible via the dashboard/API.
            Log::info('[SendCalendarApprovalCard] no allowed chat ids — skipping', [
                'business' => $business->slug,
                'entry'    => $entry->id,
            ]);
            \App\Models\SystemEvent::emit(
                type:       'calendar_approval_card.no_recipient',
                message:    "Draft \"{$entry->title}\" is waiting for approval, but {$business->name} has no Telegram chat configured to send it to.",
                severity:   'warning',
                source:     'social',
                entityId:   $entry->id,
                entityType: 'ContentCalendar',
                businessId: $business->id,
            );
            return;
        }

        try {
            $tenantBot = $bot->forBusiness($business, $credentials);
        } catch (\Throwable $e) {
            Log::warning('[SendCalendarApprovalCard] could not bind bot for business', [
                'business' => $business->slug,
                'error'    => $e->getMessage(),
            ]);
            \App\Models\SystemEvent::emit(
                type:       'calendar_approval_card.no_bot',
                message:    "Draft \"{$entry->title}\" is waiting for approval, but {$business->name} has no Telegram bot token configured: {$e->getMessage()}",
                severity:   'warning',
                source:     'social',
                entityId:   $entry->id,
                entityType: 'ContentCalendar',
                businessId: $business->id,
            );
            return;
        }

        foreach ($allowed as $chatId) {
            $tenantBot->sendCalendarApprovalCard($entry, (int) $chatId);
        }
    }
}
