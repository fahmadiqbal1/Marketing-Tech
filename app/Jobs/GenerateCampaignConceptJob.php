<?php

namespace App\Jobs;

use App\Briefs\CampaignBrief;
use App\Models\Business;
use App\Models\Campaign;
use App\Models\SystemEvent;
use App\Services\AI\AiTierService;
use App\Services\BusinessProfileService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Campaign generate→review→act loop (FINAL_PLAN.md C7).
 *
 * Turns an operator's one-line brief (Campaign::brief) into a full campaign
 * concept — objective/KPI, audience, channel plan, key messages, 3 sample
 * posts, a schedule suggestion, and rationale — written to Campaign::concept.
 * Grounded in the business's brand voice + business-context knowledge via
 * BusinessProfileService::contextFor (same source EnrichCalendarEntryJob uses),
 * so it never invents facts the business hasn't actually told the platform.
 *
 * Dispatched:
 *   - on create (generate=true) — DashboardController::apiCreateCampaign
 *   - on "Improve" — DashboardController::apiImproveCampaign re-dispatches
 *     this same job; it picks up the latest entry in concept.revisions
 *     (comments + a snapshot of the concept being revised) automatically, so
 *     no separate "revision" job/payload is needed.
 *
 * Success  → concept written, status → 'review'.
 * Failure  → (all tries exhausted) status → 'draft' + a SystemEvent error so
 *            the operator isn't left staring at a silently-stuck campaign.
 */
class GenerateCampaignConceptJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 2;
    public int $timeout = 180;

    /** content_calendar.platform is a DB enum — nothing outside this set can be inserted. */
    private const ALLOWED_PLATFORMS = ['tiktok', 'instagram', 'facebook', 'twitter', 'linkedin'];

    public function __construct(public readonly string $campaignId)
    {
        $this->onQueue('marketing');
    }

    public function handle(AiTierService $ai, BusinessProfileService $profileSvc): void
    {
        $campaign = Campaign::withoutGlobalScopes()->find($this->campaignId);
        if (! $campaign) {
            Log::warning('[GenerateCampaignConcept] campaign not found', ['campaign_id' => $this->campaignId]);
            return;
        }

        $business     = $campaign->business_id ? Business::find($campaign->business_id) : null;
        $businessName = $business?->name ?? 'this business';

        $brief = trim((string) $campaign->brief);
        if ($brief === '') {
            $brief = 'No specific brief was provided — propose a sensible, high-impact campaign based solely on the business context below.';
        }

        $contextBlock = $business ? trim($profileSvc->contextFor($business->id)) : '';
        if ($contextBlock === '') {
            $contextBlock = 'No business profile on file yet. Keep every claim generic — do NOT invent services, prices, locations, or outcomes.';
        }

        // Revision support: the improve() action appends {comments, at,
        // concept_snapshot} to concept.revisions and re-dispatches this same
        // job. Pick up the latest entry so every regeneration addresses the
        // operator's actual feedback against what they were just looking at.
        $existingConcept  = (array) ($campaign->concept ?? []);
        $revisions        = (array) ($existingConcept['revisions'] ?? []);
        $latestRevision   = ! empty($revisions) ? end($revisions) : null;
        $feedbackBlock    = '';
        if (is_array($latestRevision) && trim((string) ($latestRevision['comments'] ?? '')) !== '') {
            $priorConcept  = json_encode($latestRevision['concept_snapshot'] ?? [], JSON_PRETTY_PRINT);
            $feedbackBlock = "\n\nOPERATOR FEEDBACK on the previous concept — address every point:\n"
                . trim((string) $latestRevision['comments'])
                . "\n\nPrevious concept (revise from this, keep what already works):\n{$priorConcept}";
        }

        $system = <<<'SYS'
You are a senior campaign strategist producing a complete, actionable CAMPAIGN BRIEF for a marketing operator to review.

CAMPAIGN PLANNING PROCEDURE (apply in order):
1. Objective — pick ONE type: awareness, leads, sales, or retention. State it plainly, and give ONE concrete countable target with a date (e.g. "40 booked consultations by 30 September").
2. Audience — who they are, their pain, and the non-obvious INSIGHT that shapes the creative. Ground this ONLY in the business context provided; never invent details it doesn't support.
3. Offer — the promise, the proof for it, and the constraints. Proof must come from the business context; if there is none, return an empty proof list rather than inventing evidence. Constraints are things this campaign must NOT claim or do.
4. Channel — choose by platform fit and audience presence; 1-3 channels, no more. State the funnel stage.
5. Message — apply a copywriting framework (AIDA, PAS, or Hook-Value-Proof-CTA); every deliverable needs a genuinely different hook, not a reworded duplicate.
6. Creative hypothesis — what you believe will make this work, stated so it could be proved WRONG.
7. Measurement — primary metric, guardrail metrics, where the number is actually read from, and the check-in.
8. Stop conditions — concrete kill rules with numbers, e.g. "stop if cost per lead exceeds $40 after 200 clicks".

DELIVERABLES — exactly 3, each:
- publish-ready copy, platform-native, hook-first (a cold scroller must stop on line one)
- exactly ONE call-to-action
- platform MUST be one of: tiktok, instagram, facebook, twitter, linkedin (no other platform is supported downstream — do not use youtube, email, or anything else)
- hashtags sized per platform: tiktok 3-5, instagram 5-10, facebook 8-12, twitter 2-3, linkedin 3-5 — tag text only, no leading "#"

BANNED — never use these phrases or patterns anywhere in the output: "unlock", "elevate", "game-changer", "in today's fast-paced world", "look no further", "we are thrilled", emoji walls, ALL-CAPS urgency.

Ground every claim in the BUSINESS CONTEXT you're given — never invent services, prices, outcomes, or facts that aren't in it. If the context is thin, keep claims generic rather than fabricating specifics.

Return ONLY the structured result via the tool — no prose outside it.
SYS;

        $user = "Business: {$businessName}\n\n"
            . "OPERATOR BRIEF (what they want this campaign to achieve):\n{$brief}\n\n"
            . "BUSINESS CONTEXT:\n{$contextBlock}"
            . $feedbackBlock
            . "\n\nProduce the full campaign concept now.";

        $resp = $ai->forBusiness($business?->id)->chat(
            tier: 'creative',
            messages: [
                ['role' => 'user', 'content' => $user],
            ],
            systemPrompt: $system,
            maxTokens: 3000,
            temperature: null,
            jsonSchema: CampaignBrief::jsonSchema(),
        );

        if (! is_array($resp) || empty($resp['objective']['statement'])) {
            throw new \RuntimeException('AI returned an unusable campaign brief payload');
        }

        $brief = CampaignBrief::fromArray($resp)
            ->withIdentity($campaign)
            // Revision history is our bookkeeping, not the model's — carry it
            // across regenerations.
            ->withRevisions($revisions);

        if (empty($brief->publishableDeliverables())) {
            throw new \RuntimeException('AI returned no usable deliverables (all had unsupported platforms or empty copy)');
        }

        // brief_data is the single source of truth; `concept` is derived from it
        // so the legacy UI and accept flow cannot drift from the brief.
        $campaign->update([
            'brief_data'    => $brief->toArray(),
            'brief_version' => $brief->schemaVersion,
            'concept'       => $brief->toConcept(),
            'status'        => 'review',
        ]);

        $gaps = $brief->gaps();

        SystemEvent::emit(
            'campaign.concept.generated',
            "Campaign brief ready for \"{$campaign->name}\" — awaiting review."
                . ($gaps ? ' Incomplete: ' . implode(', ', $gaps) . '.' : ''),
            $gaps ? 'warning' : 'info',
            'marketing',
            $campaign->id,
            Campaign::class,
            [
                'channels'     => $brief->plan['channels'] ?? [],
                'deliverables' => count($brief->publishableDeliverables()),
                'gaps'         => $gaps,
            ],
        );

        Log::info('[GenerateCampaignConcept] brief generated', [
            'campaign_id' => $campaign->id,
            'is_revision' => ! empty($revisions),
            'gaps'        => $gaps,
        ]);
    }

    /** All retries exhausted — never leave the campaign stuck in 'generating'. */
    public function failed(\Throwable $e): void
    {
        $campaign = Campaign::withoutGlobalScopes()->find($this->campaignId);
        if ($campaign && $campaign->status === 'generating') {
            $campaign->update(['status' => 'draft']);
        }

        SystemEvent::emit(
            'campaign.concept.failed',
            "Campaign concept generation failed" . ($campaign ? " for \"{$campaign->name}\"" : '') . ": {$e->getMessage()}",
            'error',
            'marketing',
            $this->campaignId,
            Campaign::class,
            ['error' => $e->getMessage()],
        );

        Log::error('[GenerateCampaignConcept] failed', [
            'campaign_id' => $this->campaignId,
            'error'       => $e->getMessage(),
        ]);
    }
}
