<?php

namespace App\Jobs;

use App\Models\Business;
use App\Models\ContentCalendar;
use App\Services\AI\AiTierService;
use App\Services\AiCostTrackerService;
use App\Services\BusinessProfileService;
use App\Services\ComplianceFilterService;
use App\Services\LocalizationService;
use App\Services\Media\MediaGenerationService;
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
        AiTierService           $ai,
        LocalizationService     $localization,
        ComplianceFilterService $compliance,
        AiCostTrackerService    $costs,
        MediaGenerationService  $media,
        BusinessProfileService  $profileSvc,
    ): void {
        $entry = ContentCalendar::withoutGlobalScopes()->find($this->entryId);
        if (! $entry) {
            return;
        }

        $business = $entry->business_id ? Business::find($entry->business_id) : null;

        // Cost gate — ~$0.10 per enrichment with Opus (was 0.01 with Haiku).
        $verdict = $costs->canSpend($business, 0.10);
        $costs->notifyIfNeeded($business, $verdict, 'Content enrichment');
        if ($verdict === 'capped') {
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

        // Pull business profile from settings so the model can pick relevant
        // service-specific + location-specific hashtags (the user asked for
        // #hospital #dentist #pharmacy #Laboratory #clinic style tags).
        $services = (string) ($business?->settings['services']
            ?? 'GP clinic, Pathology Laboratory, Digital X-Ray, Ultrasound, ECG, Dental procedures, Dental X-Ray, Hydrafacial, Laser Hair Removal (LightSheer Duet), In-house Pharmacy');
        $location = (string) ($business?->settings['location'] ?? 'Faisalabad, Pakistan');
        $audience = (string) ($business?->settings['audience'] ?? 'families seeking comprehensive healthcare');

        // Pull the rich BusinessProfile (services, team, brand voice, visual
        // identity, compliance, etc.) — far deeper context than the 3 settings
        // keys above. Falls back gracefully to the basic block if the profile
        // is empty (new business, never assessed). Open questions are surfaced
        // so the model knows what to NOT invent.
        $richProfile = $business
            ? $profileSvc->contextFor($business->id)
            : '';

        $profileBlock = trim($richProfile) !== ''
            ? $richProfile
            : "Business profile:\n"
              . "- Name: {$businessName}\n"
              . "- Location: {$location}\n"
              . "- Services: {$services}\n"
              . "- Audience: {$audience}";

        // ReasoningBank — inject lessons learned (from past results, the owner's
        // own corrections, and shared cross-business skills) so each post applies
        // what the system has learned instead of repeating mistakes.
        $lessonsBlock = '';
        try {
            $lessonsBlock = app(\App\Services\LessonService::class)
                ->recallBlock($business?->id, "{$platform} {$topic}", 6);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::info('[EnrichCalendarEntry] lesson recall skipped: ' . $e->getMessage());
        }
        $profileBlock = trim($lessonsBlock) !== ''
            ? $profileBlock . "\n\n" . $lessonsBlock
            : $profileBlock;

        // Cross-job rejection memory — surface drafts the owner recently rejected
        // for this platform so the writer leans away from angles already turned
        // down instead of repeating them blind.
        $rejectedBlock = $this->recentlyRejected($business?->id, $platform);
        if ($rejectedBlock !== '') {
            $profileBlock .= "\n\n" . $rejectedBlock;
        }

        $instruction = $hasDraft
            ? "Original draft for {$platform}:\n\"\"\"\n{$topic}\n\"\"\"\n\nRefine it and produce relevant hashtags.\n\n{$profileBlock}"
            : "Write a {$platform} post about this topic for {$businessName}:\n\"\"\"\n{$topic}\n\"\"\"\n\nProduce a complete polished caption + 8-15 relevant hashtags.\n\n{$profileBlock}";

        $system = <<<SYS
You are the senior content writer for {$businessName} producing a {$platform} post.

{$directive}

Platform-specific constraints:
- linkedin  : professional, 1-3 short paragraphs, ends with a soft CTA. 5-8 hashtags.
- facebook  : conversational, warm, can be longer. 8-12 hashtags.
- instagram : punchy first line, line breaks, emoji ok. 10-15 hashtags.
- twitter   : <280 chars total INCLUDING hashtags. 2-4 hashtags max.
- tiktok    : caption is short hook (1-2 sentences). 8-12 hashtags.
- youtube   : descriptive, can be long. 5-10 hashtags.

Hashtag rules (CRITICAL):
1. Use service-specific tags from the business profile: e.g. for a multi-service clinic
   include #hospital #clinic #dentist #pharmacy #laboratory #xray #ultrasound #ECG
   #hydrafacial #laserhairremoval — whichever apply to the service this post is about.
2. Use location tags: city + country + neighbourhood (#Faisalabad #Pakistan #Punjab).
3. Use audience tags (e.g. #healthcare #familyhealth #wellness).
4. Mix high-volume (#healthcare) with niche (#FaisalabadHealth) for reach + targeting.
5. Avoid spammy stuffing — every hashtag must be genuinely relevant.
6. Do NOT include the leading "#" — return raw words; the system adds the # on render.

Return JSON only via the structured tool.
SYS;

        try {
            // 'creative' tier — this is the public-facing caption, the actual
            // product. Per-tenant key binding preserved via forBusiness. Switch
            // provider/model in config/ai_tiers.php (e.g. to Grok) with no code change.
            $resp = $ai->forBusiness($business?->id)->chat(
                tier: 'creative',
                messages: [
                    ['role' => 'user', 'content' => $instruction],
                ],
                systemPrompt: $system,
                maxTokens: 2000,
                temperature: null,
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

        // Self-correction pass — a conservative editor reviews the draft against
        // brand voice, factual restraint, platform limits and the flagged issues,
        // and revises only when there's a genuine problem (returns it unchanged
        // otherwise, so strong copy is never degraded). Re-runs compliance on any
        // revision. This is the "no compromise on quality" gate before approval.
        try {
            [$refined, $complianceResult] = $this->selfCritique(
                $ai, $compliance, $business, $entry->platform, $refined, $complianceResult, $directive, $costs
            );
        } catch (\Throwable $e) {
            Log::info('[EnrichCalendarEntry] self-critique skipped: ' . $e->getMessage());
        }

        // Image generation for image-friendly platforms. Skip for text-only ones
        // (twitter is borderline). Generates a single platform-sized DALL-E 3 image
        // off the refined caption + business context. Result lives in storage and
        // its key is saved on the entry; LinkedIn/IG/FB publish paths and the TG
        // approval card both surface it.
        $imageMetadata = null;
        $imageFriendly = in_array($platform, ['instagram', 'facebook', 'linkedin', 'twitter'], true);
        $imageVerdict  = $imageFriendly ? $costs->canSpend($business, 0.05) : 'ok';
        $costs->notifyIfNeeded($business, $imageVerdict, 'Image generation');
        if ($imageFriendly && $imageVerdict !== 'capped') {
            try {
                // PREFER the business's OWN photos over AI generation — real
                // clinic visuals beat generic AI for a local healthcare brand.
                //   - facility/showcase topic + 2+ photos → collage
                //   - a photo relevant to the topic → its enhanced version
                //   - otherwise → AI-generated creative (fallback)
                $ownImage = $this->selectOwnPhoto($business?->id, $refined, $platform, $media);
                if ($ownImage) {
                    $imageMetadata = $ownImage;
                } else {
                    $visualPrompt = "Marketing visual for {$businessName} on {$platform}. "
                                  . "Post about: " . mb_substr($refined, 0, 280) . " "
                                  . "Style: clean, professional healthcare branding. "
                                  . "Calm modern palette (teal, soft green, white). "
                                  . "Faisalabad / South Asian audience. No text overlay.";
                    $imgResult = $media->forBusiness($business?->id)->generateAdCreative($visualPrompt, $platform);
                    if (! empty($imgResult['storage_key'])) {
                        $imageMetadata = [
                            'storage_key' => $imgResult['storage_key'],
                            'size'        => $imgResult['size']        ?? null,
                            'source'      => $imgResult['source']      ?? 'dall-e',
                            'public_url'  => $imgResult['public_url']  ?? null,
                        ];
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('[EnrichCalendarEntry] image gen failed (continuing without)', [
                    'entry' => $entry->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Video generation for video-first platforms (TikTok, IG Reels, YT Shorts).
        // Skipped when the owner provided a manual upload (metadata.video.storage_key
        // pre-populated from the Calendar entry form). Cost-gated at $0.10/video.
        // Goes through OpenMontageService, which — absent a headless full-pipeline
        // entry point in OpenMontage itself — writes a production brief rather than
        // a finished mp4 (see OpenMontageService docblock); the cost gate still
        // applies since a future agent-driven run against that brief does spend.
        $videoMetadata = $entry->metadata['video'] ?? null;
        $isVideoFirst  = $platform === 'tiktok'
            || ($platform === 'instagram' && in_array($entry->content_type, ['reel', 'video'], true))
            || ($platform === 'youtube'   && in_array($entry->content_type, ['short', 'video'], true));

        $videoVerdict = ($isVideoFirst && empty($videoMetadata['storage_key'])) ? $costs->canSpend($business, 0.10) : 'ok';
        $costs->notifyIfNeeded($business, $videoVerdict, 'Video generation');
        if ($isVideoFirst && empty($videoMetadata['storage_key']) && $videoVerdict !== 'capped') {
            try {
                $videoPrompt = "Vertical 9:16 social video for {$businessName} in {$location}. "
                             . "Topic: " . mb_substr($refined, 0, 240) . " "
                             . "Visual style: warm professional healthcare setting, calm teal and soft green palette, "
                             . "natural lighting, smooth slow camera movement, clean modern clinic environment. "
                             . "South Asian / Pakistani context. No text overlay, no logos, no on-screen captions.";
                $vidResult = $media->forBusiness($business?->id)->generateVideo($videoPrompt, [
                    'duration_sec' => 5,
                    'aspect_ratio' => '9:16',
                ]);
                if (! empty($vidResult['storage_key'])) {
                    $videoMetadata = [
                        'storage_key' => $vidResult['storage_key'],
                        'source'      => $vidResult['source'] ?? 'openmontage',
                        'duration'    => 5,
                    ];
                }
            } catch (\Throwable $e) {
                Log::warning('[EnrichCalendarEntry] video gen failed (continuing without)', [
                    'entry' => $entry->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $entry->draft_content     = $refined;
        $entry->hashtags          = array_values(array_unique(array_filter($hashtags)));
        $entry->metadata          = array_merge((array) $entry->metadata, [
            'enriched_at' => now()->toIso8601String(),
            'compliance'  => $complianceResult,
            'image'       => $imageMetadata,
            'video'       => $videoMetadata,
        ]);

        // Whether this needs a human is a POLICY decision, not a constant. It
        // was hard-coded to 'pending' here while other creation paths defaulted
        // to 'auto_approved', so whether a draft got reviewed depended on which
        // code happened to make it. AutonomyPolicy decides once, from the
        // client's autonomy level (capped by readiness) and the content's risk —
        // and records the reason so the approval queue can explain itself.
        // Routine on-brand copy that cleared compliance is the "evergreen" case
        // the audit says may auto-approve under Guarded Auto. Anything the
        // compliance pass flagged escalates and goes to a person.
        $complianceSeverity = $complianceResult['severity'] ?? 'none';

        $policy = app(\App\Governance\AutonomyPolicy::class);
        [$moderationStatus, $decision] = $policy->moderationStatusFor($entry->business, [
            'text'             => $refined,
            'platform'         => $entry->platform,
            'compliance'       => $complianceSeverity,
            'regulated_claim'  => in_array($complianceSeverity, ['high', 'critical'], true),
            'new_creative'     => ! in_array($complianceSeverity, ['none', 'low'], true),
        ]);

        $entry->moderation_status = $moderationStatus;
        $policy->stamp($entry, $decision);

        // Approved-or-auto-approved must actually become schedulable, or the
        // "auto" half of Guarded Auto never publishes anything — the status
        // column was left at 'draft' here regardless of the moderation
        // outcome, so even an auto-approved entry sat stranded forever.
        // A pending outcome stays 'draft' until a human approves it through
        // CalendarApprovalService, which performs the same transition.
        if (in_array($moderationStatus, ['approved', 'auto_approved'], true)) {
            $entry->status = 'scheduled';
            $entry->scheduled_at ??= now();
        }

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

    /**
     * Choose a REAL business photo for this post when appropriate, preferring
     * the enhanced version. Returns image metadata, or null to fall back to AI.
     *
     *   - facility/showcase topic + >=2 photos → collage of up to 4
     *   - a photo whose description matches the topic → that photo (enhanced)
     *   - else null (let the caller AI-generate)
     */
    private function selectOwnPhoto(?string $businessId, string $topic, string $platform, MediaGenerationService $media): ?array
    {
        if (! $businessId) return null;

        $assets = \App\Models\BusinessMediaAsset::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('media_type', 'image')
            ->latest()
            ->limit(20)
            ->get(['storage_key', 'ai_description', 'metadata']);
        if ($assets->isEmpty()) return null;

        // Prefer the enhanced copy when available.
        $resolved = fn ($a) => $a->metadata['enhanced_key'] ?? $a->storage_key;

        $isShowcase = (bool) preg_match('/\b(tour|facilit|premises|our (clinic|space|setup|centre|center)|inside|reception|walk\s*through|state[- ]of[- ]the[- ]art|brand new|now open|opening)\b/i', $topic);

        if ($isShowcase && $assets->count() >= 2) {
            $keys = $assets->take(4)->map($resolved)->all();
            $collage = $media->forBusiness($businessId)->makeCollage($keys, $platform);
            if (! empty($collage['storage_key'])) {
                return ['storage_key' => $collage['storage_key'], 'size' => null, 'source' => 'owner_collage', 'public_url' => null];
            }
        }

        // Topic-relevant single photo via token overlap on the description.
        $topicTokens = $this->tokens($topic);
        $best = null; $bestSim = 0.0;
        foreach ($assets as $a) {
            $sim = $this->overlap($topicTokens, $this->tokens((string) $a->ai_description));
            if ($sim > $bestSim) { $bestSim = $sim; $best = $a; }
        }
        if ($best && $bestSim >= 0.12) {
            return ['storage_key' => $resolved($best), 'size' => null, 'source' => 'owner_photo', 'public_url' => null];
        }

        return null; // nothing relevant — AI generate instead
    }

    private function tokens(string $t): array
    {
        $w = preg_split('/[^a-z0-9]+/', strtolower($t), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_values(array_unique(array_filter($w, fn ($x) => strlen($x) > 3)));
    }

    private function overlap(array $a, array $b): float
    {
        if (empty($a) || empty($b)) return 0.0;
        return count(array_intersect($a, $b)) / count($a);
    }

    /**
     * Build a short "do not repeat" block from drafts the owner recently rejected
     * for this platform. Returns '' when there are none.
     */
    private function recentlyRejected(?string $businessId, string $platform): string
    {
        if (! $businessId) return '';

        $rejected = ContentCalendar::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('platform', $platform)
            ->where('moderation_status', 'rejected')
            ->where('updated_at', '>=', now()->subDays(60))
            ->latest('updated_at')
            ->limit(5)
            ->pluck('draft_content')
            ->filter()
            ->map(fn ($d) => '- "' . \Illuminate\Support\Str::limit(trim(strip_tags((string) $d)), 160) . '"')
            ->all();

        if (empty($rejected)) return '';

        return "[RECENTLY REJECTED BY THE OWNER — do NOT repeat these angles or phrasings]\n"
            . implode("\n", $rejected)
            . "\nLean toward a clearly different angle unless the brief explicitly asks otherwise.";
    }

    /**
     * One conservative editorial revision. Returns [caption, complianceResult] —
     * the revised caption (+ fresh compliance) when a genuine issue was found, or
     * the originals unchanged. Never degrades already-good copy.
     */
    private function selfCritique(
        AiTierService           $ai,
        ComplianceFilterService $compliance,
        ?Business               $business,
        string                  $platform,
        string                  $caption,
        array                   $complianceResult,
        string                  $directive,
        AiCostTrackerService    $costs,
    ): array {
        $selfCritiqueVerdict = $costs->canSpend($business, 0.03);
        $costs->notifyIfNeeded($business, $selfCritiqueVerdict, 'Self-critique pass');
        if ($selfCritiqueVerdict === 'capped') {
            return [$caption, $complianceResult];
        }

        $bn       = $business?->name ?? 'this business';
        $severity = $complianceResult['severity'] ?? 'none';

        $issuesHint = '';
        if ($severity !== 'none') {
            $previews = collect($complianceResult['issues'] ?? [])->take(5)
                ->map(fn ($i) => '- ' . ($i['why'] ?? ($i['matched'] ?? 'flagged')))
                ->implode("\n");
            $issuesHint .= "Compliance flagged ({$severity}):\n{$previews}\n";
        }
        if ($platform === 'twitter' && mb_strlen($caption) > 280) {
            $issuesHint .= "The caption exceeds X/Twitter's 280-character limit — tighten it under 280 including nothing else.\n";
        }

        $system = <<<SYS
You are a meticulous editor for {$bn}'s {$platform} content.
{$directive}

Review the draft against: brand voice, factual restraint (NEVER invent services,
prices, outcomes, guarantees, or medical claims), {$platform} norms and length
limits, and any flagged issues below.

Be CONSERVATIVE. If the draft is already strong, compliant and on-brand, return it
UNCHANGED with has_issues=false. Only rewrite when there is a genuine problem.
Preserve the author's intent, language, and any real facts. Do not add hashtags.
SYS;

        $user = "Draft:\n\"\"\"\n{$caption}\n\"\"\"\n\n{$issuesHint}\nReturn the final caption.";

        $resp = $ai->forBusiness($business?->id)->chat(
            tier:         'standard',
            messages:     [['role' => 'user', 'content' => $user]],
            systemPrompt: $system,
            maxTokens:    1200,
            temperature:  null,
            jsonSchema:   [
                'name'   => 'critique',
                'schema' => [
                    'type'                 => 'object',
                    'properties'           => [
                        'has_issues'       => ['type' => 'boolean'],
                        'improved_caption' => ['type' => 'string'],
                    ],
                    'required'             => ['has_issues', 'improved_caption'],
                    'additionalProperties' => false,
                ],
            ],
        );

        $hasIssues = (bool) ($resp['has_issues'] ?? false);
        $improved  = trim((string) ($resp['improved_caption'] ?? ''));

        if ($hasIssues && $improved !== '' && $improved !== trim($caption)) {
            $newCompliance = $compliance->evaluate($improved, $business, $platform);
            Log::info('[EnrichCalendarEntry] self-critique revised draft', [
                'platform'        => $platform,
                'before_severity' => $severity,
                'after_severity'  => $newCompliance['severity'] ?? 'none',
            ]);
            return [$improved, $newCompliance];
        }

        return [$caption, $complianceResult];
    }
}
