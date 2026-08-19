<?php

namespace App\Jobs;

use App\Agents\ContentAgent;
use App\Models\AgentJob;
use App\Models\Business;
use App\Models\KnowledgeBase;
use App\Models\SocialAccount;
use App\Models\SystemEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Detects trending topics from each business's knowledge base and asks its
 * ContentAgent to draft a real, business-scoped post about them.
 *
 * IMPORTANT — this job NEVER creates a ContentCalendar row directly. The old
 * version did, producing hundreds of ownerless rows (business_id=null,
 * draft_content=null) that sat in the calendar forever — the "empty draft
 * tasks" bug. Instead it dispatches at most ONE business-scoped ContentAgent
 * job per business+platform per cooldown window; the agent writes the real
 * content via its create_content_calendar tool (which now sets business_id).
 */
class ProcessTrends implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 60;

    // Confidence threshold: pattern must appear in ≥3 knowledge base entries
    private const MIN_CONFIDENCE_COUNT = 3;

    // Global safety cap on concurrent agent work dispatched from automation.
    private const MAX_RUNNING_JOBS = 5;

    public function __construct()
    {
        $this->onQueue('low');
    }

    public function handle(): void
    {
        // Only act for tenants that can actually post. Group connected accounts
        // by business and skip any account with no business_id (never target the
        // orphan bucket — that was the root of the ownerless-row bug).
        $byBusiness = SocialAccount::connected()
            ->whereNotNull('business_id')
            ->get(['business_id', 'platform'])
            ->groupBy('business_id');

        foreach ($byBusiness as $businessId => $accounts) {
            $business = Business::find($businessId);
            if (! $business || ! $business->is_active) {
                continue;
            }

            $platforms = $accounts->pluck('platform')->unique();
            foreach ($platforms as $platform) {
                $this->analysePlatform($business, $platform);
            }
        }
    }

    private function analysePlatform(Business $business, string $platform): void
    {
        $like = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';

        // Query recent knowledge base entries for this platform, scoped to THIS
        // business's own rows OR shared (business_id IS NULL) knowledge.
        $entries = KnowledgeBase::whereNull('deleted_at')
            ->where(function ($q) use ($business) {
                $q->where('business_id', $business->id)
                    ->orWhereNull('business_id');
            })
            ->where(function ($q) use ($platform, $like) {
                $q->where('content', $like, "%{$platform}%")
                    ->orWhere('tags', $like, "%{$platform}%");
            })
            ->where('created_at', '>=', now()->subDays(30))
            ->latest()
            ->limit(50)
            ->get(['title', 'content', 'category']);

        if ($entries->count() < self::MIN_CONFIDENCE_COUNT) {
            return;
        }

        // Extract simple keyword patterns (no external API — analytical only)
        $wordFrequency = [];
        foreach ($entries as $entry) {
            $words = str_word_count(strtolower($entry->content.' '.$entry->title), 1);
            $stopWords = ['the', 'a', 'an', 'and', 'or', 'but', 'in', 'on', 'at', 'to', 'for', 'of', 'with', 'by', 'is', 'are', 'was', 'be', 'have', 'has', 'it', 'this', 'that'];
            foreach ($words as $word) {
                if (strlen($word) > 4 && ! in_array($word, $stopWords)) {
                    $wordFrequency[$word] = ($wordFrequency[$word] ?? 0) + 1;
                }
            }
        }

        // Sort by frequency and take top topic
        arsort($wordFrequency);
        $topTopics = array_slice(array_keys($wordFrequency), 0, 3);

        foreach ($topTopics as $topic) {
            $frequency = $wordFrequency[$topic] ?? 0;

            // Only act if pattern appears with high confidence (≥ MIN_CONFIDENCE_COUNT entries)
            if ($frequency < self::MIN_CONFIDENCE_COUNT) {
                continue;
            }

            // Cooldown key now includes the business id so one tenant's activity
            // never suppresses another's for the same topic/platform.
            $topicHash = md5("{$business->id}:{$platform}:{$topic}");
            $cooldownKey = "auto-trend-action:{$business->id}:{$platform}:{$topicHash}:last_run";

            // LOG BEFORE ACTING — anti-spam audit trail (include business name).
            SystemEvent::emit(
                type:       'process_trends.detected',
                message:    "ProcessTrends [{$business->name} · {$platform}]: detected pattern '{$topic}' (frequency={$frequency}). ".
                    (Cache::has($cooldownKey) ? 'Cooldown active — skipping.' : 'Dispatching ContentAgent to draft a post.'),
                severity:   'info',
                source:     'social',
                businessId: $business->id,
            );

            if (Cache::has($cooldownKey)) {
                continue;
            }

            // Global running-jobs cap (≤ MAX_RUNNING_JOBS) across all tenants.
            $runningJobs = AgentJob::withoutGlobalScopes()
                ->whereIn('status', ['pending', 'running'])
                ->count();
            if ($runningJobs >= self::MAX_RUNNING_JOBS) {
                Log::info('ProcessTrends: skipped dispatch — too many running agent jobs', ['count' => $runningJobs]);

                return; // back off for this run; try again next schedule
            }

            // Dispatch ONE business-scoped ContentAgent job. The agent drafts the
            // real post about the topic and saves it via create_content_calendar
            // (which writes real content + the business_id we set here). All
            // trend-driven drafts require human approval.
            AgentJob::create([
                'business_id'       => $business->id,
                'agent_type'        => 'content',
                'agent_class'       => ContentAgent::class,
                'task_type'         => 'social',
                'instruction'       => "Draft a single {$platform} post for {$business->name} about '{$topic}' "
                    . "(a trending theme in their knowledge base). Write the full caption and hashtags, then save "
                    . "it as a draft via the create_content_calendar tool so the owner can review and approve it.",
                'short_description' => "Trend-driven content: {$topic} on {$platform}",
                'status'            => 'pending',
                'metadata'          => ['source' => 'process_trends', 'topic' => $topic, 'frequency' => $frequency],
            ]);

            // 12h cooldown per business+platform+topic.
            Cache::put($cooldownKey, true, now()->addHours(12));

            Log::info("ProcessTrends: dispatched ContentAgent for {$business->slug}/{$platform}/{$topic}");
        }
    }
}
