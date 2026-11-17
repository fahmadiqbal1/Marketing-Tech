<?php

namespace App\Jobs;

use App\Models\AgentJob;
use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\ContentVariation;
use App\Services\AI\AiTierService;
use App\Services\AiCostTrackerService;
use App\Services\BrandBrainService;
use App\Services\ComplianceFilterService;
use App\Services\LocalizationService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Generates next week's content calendar for one business.
 *
 * Fired weekly per active business (see Console\Kernel::schedule).
 * Output: ContentCalendar rows with moderation_status=pending_approval, which
 * triggers SendCalendarApprovalCardJob (Sprint 2.2) — owner gets tap-to-approve
 * cards in Telegram for every draft.
 *
 * Skips silently if the business has no Telegram bot configured yet (nothing
 * to approve through), no AI keys reachable, or no platforms connected.
 */
class PlanWeeklyCalendarJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public readonly string $businessId,
        public readonly int $daysAhead = 7,
    ) {
        $this->onQueue('low');
    }

    public function handle(
        AiTierService $ai,
        BrandBrainService $brandBrain,
        LocalizationService $localization,
        ComplianceFilterService $compliance,
        AiCostTrackerService $costs,
    ): void {
        $business = Business::find($this->businessId);
        if (! $business || ! $business->is_active) {
            return;
        }

        // Don't waste tokens if the owner can't even approve drafts.
        $allowed = (array) ($business->settings['telegram_allowed_chat_ids'] ?? []);
        if (empty($allowed)) {
            Log::info('[PlanWeeklyCalendar] skipping — no telegram allowed chat ids', ['business' => $business->slug]);

            return;
        }

        // Which platforms is this business actually able to post to?
        $platforms = $business->socialAccounts()
            ->where('is_connected', true)
            ->pluck('platform')
            ->unique()
            ->values()
            ->all();

        if (empty($platforms)) {
            Log::info('[PlanWeeklyCalendar] skipping — no connected platforms', ['business' => $business->slug]);

            return;
        }

        // Don't double-plan a week we already drafted (idempotency on weekly cadence).
        $windowStart = now()->startOfDay();
        $windowEnd = now()->addDays($this->daysAhead)->endOfDay();
        $alreadyDrafted = ContentCalendar::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->whereBetween('scheduled_at', [$windowStart, $windowEnd])
            ->where('metadata->source', 'weekly_planner')
            ->exists();
        if ($alreadyDrafted) {
            Log::info('[PlanWeeklyCalendar] already planned for window', [
                'business' => $business->slug,
                'window' => [$windowStart->toIso8601String(), $windowEnd->toIso8601String()],
            ]);

            return;
        }

        // Pre-flight cost gate — estimate $0.05 per planning run (Sonnet @ 6k out)
        $verdict = $costs->canSpend($business, 0.05);
        $costs->notifyIfNeeded($business, $verdict, 'This week\'s content planning');
        if ($verdict === 'capped') {
            Log::warning('[PlanWeeklyCalendar] skipping — monthly AI cap reached', [
                'business' => $business->slug,
                'spent' => $costs->currentMonthSpend($business->id),
                'cap' => $costs->monthlyCap($business),
            ]);

            return;
        }

        $context = $this->buildContext($business, $platforms, $localization);
        // Bind to this business so the tier service uses their saved key (queue worker has no auth).
        $plan = $this->callPlannerLLM($ai->forBusiness($business->id), $context);

        if (empty($plan['posts'])) {
            Log::warning('[PlanWeeklyCalendar] LLM returned empty plan', ['business' => $business->slug]);

            return;
        }

        $createdCount = 0;
        foreach ($plan['posts'] as $post) {
            try {
                $when = Carbon::parse($post['scheduled_at'] ?? now()->addDay()->setTime(10, 0));
                $caption = $post['draft_content'] ?? '';

                // Synthetic AgentJob (one per draft) so the variation has a
                // real parent and IterationEngine can attribute real-world
                // performance back to the planner's output.
                $syntheticJob = AgentJob::create([
                    'id' => (string) Str::uuid(),
                    'business_id' => $business->id,
                    'agent_type' => 'planner',
                    'agent_class' => __CLASS__,
                    'instruction' => Str::limit("Weekly planner draft for {$post['platform']}: {$caption}", 200),
                    'short_description' => Str::limit("Planner draft: {$post['platform']} {$when->toDateString()}", 80),
                    'status' => 'completed',
                    'started_at' => now(),
                    'completed_at' => now(),
                    'metadata' => ['source' => 'weekly_planner'],
                ]);

                $variation = ContentVariation::create([
                    'id' => (string) Str::uuid(),
                    'agent_job_id' => $syntheticJob->id,
                    'variation_label' => 'A',
                    'content' => $caption,
                    'metadata' => [
                        'source' => 'weekly_planner',
                        'platform' => $post['platform'],
                        'hashtags' => $post['hashtags'] ?? [],
                    ],
                    'is_winner' => true,   // single variation per job → winner by default
                    'created_at' => now(),
                ]);

                $entry = ContentCalendar::create([
                    'id' => (string) Str::uuid(),
                    'business_id' => $business->id,
                    'title' => Str::limit($post['title'] ?? $caption ?: 'Untitled', 200),
                    'platform' => $post['platform'],
                    'content_type' => $post['content_type'] ?? 'post',
                    'draft_content' => $caption,
                    // 'draft', not 'scheduled' — moderation_status is
                    // unconditionally 'pending' here (this job always wants a
                    // human's eyes before a weekly-planned post fires), and
                    // 'scheduled' is reserved for "moderation is settled and
                    // this will actually publish" elsewhere in the state
                    // machine (CalendarApprovalService::approve()). Approving
                    // it via Telegram/dashboard performs the real transition.
                    'status' => 'draft',
                    'moderation_status' => 'pending',  // DB enum: pending|approved|rejected|auto_approved
                    'scheduled_at' => $when,
                    'hashtags' => $post['hashtags'] ?? [],
                    'content_variation_id' => $variation->id,
                    'metadata' => [
                        'source' => 'weekly_planner',
                        'planner_run' => now()->toIso8601String(),
                        'rationale' => $post['rationale'] ?? null,
                        // Filled from the durable canonical-payload assessment
                        // immediately after the entry has its final hashtags.
                        'compliance' => null,
                    ],
                ]);
                $compliancePayload = ComplianceFilterService::publicationText(
                    $entry->draft_content,
                    $entry->hashtags,
                );
                $complianceResult = $compliance->evaluateAndRecord(
                    $compliancePayload, $business, $entry->platform, $entry
                );
                $metadata = $entry->metadata ?? [];
                $metadata['compliance'] = $complianceResult;
                $entry->update(['metadata' => $metadata]);
                $createdCount++;
            } catch (\Throwable $e) {
                Log::warning('[PlanWeeklyCalendar] failed to insert one post', [
                    'business' => $business->slug,
                    'post' => $post,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::info('[PlanWeeklyCalendar] done', [
            'business' => $business->slug,
            'platforms' => $platforms,
            'posts_requested' => count($plan['posts']),
            'posts_created' => $createdCount,
        ]);
    }

    private function buildContext(Business $business, array $platforms, LocalizationService $localization): array
    {
        $brandFields = (array) ($business->settings['brand_brain'] ?? []);
        $goals = (string) ($business->settings['marketing_goals'] ?? 'brand awareness');
        $services = (string) ($business->settings['services'] ?? '');
        $audience = (string) ($business->settings['audience'] ?? '');

        return [
            'business_name' => $business->name,
            'business_slug' => $business->slug,
            'goals' => $goals,
            'services' => $services,
            'audience' => $audience,
            'brand_fields' => $brandFields,
            'platforms' => $platforms,
            'language_directive' => $localization->combinedDirective($business, $platforms),
            'window_start' => now()->addDay()->startOfDay()->toDateString(),
            'window_end' => now()->addDays($this->daysAhead)->endOfDay()->toDateString(),
            'days_ahead' => $this->daysAhead,
        ];
    }

    private function callPlannerLLM(AiTierService $ai, array $ctx): array
    {
        $platformsList = implode(', ', $ctx['platforms']);

        $system = <<<SYS
You are the autonomous marketing planner for {$ctx['business_name']}.

Plan the next {$ctx['days_ahead']} days of social content across these platforms: {$platformsList}.

Business profile:
- Goals: {$ctx['goals']}
- Services: {$ctx['services']}
- Audience: {$ctx['audience']}

{$ctx['language_directive']}

Constraints:
- Mix post types: announcements, educational, behind-the-scenes, testimonials, CTAs.
- Spread posts across the week — avoid clumping on one day.
- One post per platform per day MAX.
- Schedule at sensible local times (9am-9pm UTC+5 / Pakistan time).
- For each post: write the FULL draft caption ready to publish. Include 5-10 hashtags.
- Add a one-line rationale explaining why this post fits the goal.

Output JSON only.
SYS;

        $resp = $ai->chat(
            // 'creative' tier — this writes full publishable captions. One call
            // per business per week, so quality is worth the spend. Config-driven.
            tier: 'creative',
            messages: [
                ['role' => 'user', 'content' => "Plan the calendar from {$ctx['window_start']} to {$ctx['window_end']}."],
            ],
            systemPrompt: $system,
            maxTokens: 6000,
            temperature: null,
            jsonSchema: [
                'name' => 'weekly_content_plan',
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'posts' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'platform' => ['type' => 'string'],
                                    'scheduled_at' => ['type' => 'string', 'description' => 'ISO 8601 UTC datetime'],
                                    'content_type' => ['type' => 'string', 'enum' => ['post', 'reel', 'story', 'carousel', 'thread', 'video']],
                                    'title' => ['type' => 'string'],
                                    'draft_content' => ['type' => 'string'],
                                    'hashtags' => ['type' => 'array', 'items' => ['type' => 'string']],
                                    'rationale' => ['type' => 'string'],
                                ],
                                'required' => ['platform', 'scheduled_at', 'draft_content'],
                                'additionalProperties' => false,
                            ],
                        ],
                    ],
                    'required' => ['posts'],
                    'additionalProperties' => false,
                ],
            ],
        );

        return $resp;
    }
}
