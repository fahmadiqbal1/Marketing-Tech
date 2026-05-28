<?php

namespace App\Jobs;

use App\Models\Business;
use App\Models\BusinessQuestion;
use App\Services\BusinessProfileService;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Pushes the next-highest-priority open question to the business's Telegram
 * approval chats. Owner replies in-thread; the reply is captured by
 * IngestTelegramAnswerJob (via CommandHandler) and applied via
 * BusinessProfileService::applyAnswer, which dispatches the next assessment +
 * the next question. Continues until queue is empty or confidence >= 90%.
 *
 * Safe to dispatch multiple times — only fires if there's an open question
 * AND the most recent question on the same dimension is >5 min old (so we
 * don't double-ask if two events race).
 */
class AskNextBusinessQuestionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    public int $timeout = 30;

    public function __construct(
        public readonly string $businessId,
        public readonly bool   $force = false,   // explicit owner request — bypass the one-at-a-time guard
    ) {
        $this->onQueue('low');
    }

    public function handle(
        BusinessProfileService             $profileSvc,
        TelegramBotService                 $bot,
        \App\Services\ApiCredentialService $credentials,
    ): void {
        $business = Business::find($this->businessId);
        if (! $business) return;

        $allowed = (array) ($business->settings['telegram_allowed_chat_ids'] ?? []);
        if (empty($allowed)) {
            return; // No TG bot set up for this business — nothing to do
        }

        if (! $profileSvc->needsMoreInfo($this->businessId)) {
            return; // Already at 90%+ — onboarding done
        }

        // STRICT one-at-a-time: if a question is already outstanding (asked,
        // not yet answered, within the last 6h) do NOT send another. This is
        // what stops the owner getting two questions at once. We only move on
        // when the current one is answered (applyAnswer re-dispatches this job)
        // or it goes stale after 6h.
        $outstanding = BusinessQuestion::withoutGlobalScopes()
            ->where('business_id', $this->businessId)
            ->whereNotNull('asked_at')
            ->whereNull('answered_at')
            ->where('asked_at', '>=', now()->subHours(6))
            ->exists();
        // One-at-a-time guard — but if the owner EXPLICITLY asked for the next
        // question ($force), always surface one rather than going silent.
        if ($outstanding && ! $this->force) {
            return;
        }

        // Pick the next question. On an explicit request (force) prefer a FRESH
        // never-asked question so it feels like progress, only re-surfacing an
        // already-asked one if nothing new remains. Normally, priority leads with
        // never-asked as a tiebreaker.
        $query = BusinessQuestion::nextFor($this->businessId);
        if ($this->force) {
            $query->reorder()
                  ->orderByRaw('asked_at IS NULL DESC')
                  ->orderByDesc('priority')
                  ->orderBy('created_at');
        } else {
            $query->orderByRaw('asked_at IS NULL DESC');
        }
        $next = $query->first();

        if (! $next) {
            return; // Queue empty — AssessBusinessProfileJob will refill it
        }

        $profile  = $profileSvc->for($this->businessId);
        $progress = "*Business onboarding — {$profile->overall_confidence}% complete*";
        $text     = "{$progress}\n\n"
                  . "❓ {$next->question}\n\n"
                  . ($next->why_we_ask ? "_Why we ask:_ {$next->why_we_ask}\n\n" : '')
                  . "_Reply in this chat — text, photo, voice note all work._";

        // Bind a tenant-scoped bot instance (correct signature: Business + creds).
        try {
            $tenantBot = $bot->forBusiness($business, $credentials);
        } catch (\Throwable $e) {
            Log::warning('[AskNextBusinessQuestion] no bot token', [
                'business' => $business->slug,
                'error'    => $e->getMessage(),
            ]);
            return;
        }

        foreach ($allowed as $chatId) {
            try {
                $resp = $tenantBot->sendMessage((int) $chatId, $text, [], 'Markdown');
                if ($mid = ($resp['result']['message_id'] ?? null)) {
                    $next->telegram_message_id = (int) $mid;
                }
            } catch (\Throwable $e) {
                Log::warning('[AskNextBusinessQuestion] send failed', [
                    'business' => $business->slug,
                    'chat_id'  => $chatId,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        $next->asked_at = now();
        $next->source   = 'telegram';
        $next->saveQuietly();
        Log::info('[AskNextBusinessQuestion] sent', [
            'business'    => $business->slug,
            'question_id' => $next->id,
            'dimension'   => $next->dimension,
        ]);
    }
}
