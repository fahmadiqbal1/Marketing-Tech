<?php

namespace App\Jobs;

use App\Models\Business;
use App\Models\ContentCalendar;
use App\Services\AI\AnthropicService;
use App\Services\AiCostTrackerService;
use App\Services\ComplianceFilterService;
use App\Services\LocalizationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * AI-enrich a calendar entry that was created manually (or by another path):
 *   - Refines the draft to be platform-appropriate (tone, length, voice)
 *   - Generates hashtags
 *   - Applies the per-business language directive (English/Urdu/Roman Urdu)
 *   - Runs compliance evaluation and surfaces results on the approval card
 *
 * Idempotent: writes back to the same row. The Telegram approval card
 * automatically re-fires when moderation_status changes (saved hook).
 */
class EnrichCalendarEntryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 2;
    public int $timeout = 120;

    public function __construct(public readonly string $entryId)
    {
        $this->onQueue('agents');
    }

    public function handle(
        AnthropicService        $anthropic,
        LocalizationService     $localization,
        ComplianceFilterService $compliance,
        AiCostTrackerService    $costs,
    ): void {
        $entry = ContentCalendar::withoutGlobalScopes()->find($this->entryId);
        if (! $entry) {
            return;
        }

        $business = $entry->business_id ? Business::find($entry->business_id) : null;

        // Cost gate — ~$0.01 per enrichment with Haiku.
        if ($costs->canSpend($business, 0.01) === 'capped') {
            Log::warning('[EnrichCalendarEntry] skipped — AI cap reached', ['entry' => $entry->id]);
            return;
        }

        $directive    = $localization->directiveFor($business, $entry->platform);
        $businessName = $business?->name ?? 'this business';
        $platform     = $entry->platform;

        // Use whatever the user provided as the topic. Draft text takes priority;
        // otherwise the title (people often type the brief into the title field).
        $topic = trim((string) $entry->draft_content);
        if ($topic === '') {
            $topic = trim((string) $entry->title);
        }
        if ($topic === '') {
            Log::warning('[EnrichCalendarEntry] no topic in draft_content or title', ['entry' => $entry->id]);
            return;
        }
        $hasDraft = trim((string) $entry->draft_content) !== '';
        $instruction = $hasDraft
            ? "Original draft for {$platform}:\n\"\"\"\n{$topic}\n\"\"\"\n\nRefine it and produce hashtags."
            : "Write a {$platform} post about this topic for {$businessName}:\n\"\"\"\n{$topic}\n\"\"\"\n\nProduce a complete polished caption + 5-10 hashtags.";

        $system = <<<SYS
You are refining a {$platform} draft for {$businessName}.

{$directive}

Platform-specific constraints:
- linkedin  : professional, 1-3 short paragraphs, ends with a soft CTA. Hashtags relevant + minimal.
- facebook  : conversational, warm, can be longer. Hashtags relevant.
- instagram : punchy first line, line breaks, emoji ok. 8-15 hashtags acceptable.
- twitter   : <280 chars total INCLUDING hashtags. Short.
- tiktok    : caption is short hook (1-2 sentences). 5-10 hashtags.
- youtube   : descriptive, can be long. Hashtags moderate.

Return JSON only.
SYS;

        try {
            // Bind to this entry's business so we use the tenant's saved Anthropic key
            // (queue worker has no auth context — without this we fall back to env).
            $anthropic->forBusiness($business?->id);
            $resp = $anthropic->chat(
                messages: [
                    ['role' => 'user', 'content' => $instruction],
                ],
                model: 'claude-haiku-4-5-20251001',
                systemPrompt: $system,
                maxTokens: 1500,
                temperature: 0.7,
                jsonSchema: [
                    'name'   => 'enriched_post',
                    'schema' => [
                        'type'       => 'object',
                        'properties' => [
                            'refined_caption' => ['type' => 'string'],
                            'hashtags'        => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                        'required'             => ['refined_caption', 'hashtags'],
                        'additionalProperties' => false,
                    ],
                ],
            );
        } catch (\Throwable $e) {
            Log::warning('[EnrichCalendarEntry] LLM call failed', [
                'entry' => $entry->id,
                'error' => $e->getMessage(),
            ]);
            return;
        }

        $refined  = $resp['refined_caption'] ?? $topic;
        $hashtags = $resp['hashtags']        ?? [];

        // Compliance evaluation
        $complianceResult = $compliance->evaluate($refined, $business, $entry->platform);

        $entry->draft_content     = $refined;
        $entry->hashtags          = array_values(array_unique(array_filter($hashtags)));
        $entry->metadata          = array_merge((array) $entry->metadata, [
            'enriched_at' => now()->toIso8601String(),
            'compliance'  => $complianceResult,
        ]);
        $entry->moderation_status = 'pending';
        $entry->save();

        // Dispatch the approval card DIRECTLY — don't rely on the model's saved
        // hook because Eloquent's wasChanged() returns false when setting a
        // field to its current value (entry was already 'pending' before).
        // The job is idempotent: re-running it just sends another card,
        // which is the correct behavior after enrichment.
        \App\Jobs\SendCalendarApprovalCardJob::dispatch($entry->id);

        Log::info('[EnrichCalendarEntry] done', [
            'entry'    => $entry->id,
            'platform' => $entry->platform,
            'hashtags' => count($hashtags),
            'draft_len' => strlen($refined),
        ]);
    }
}
