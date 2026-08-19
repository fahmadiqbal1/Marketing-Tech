<?php

namespace App\Jobs;

use App\Agents\ContentAgent;
use App\Models\AgentJob;
use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\SocialAccount;
use App\Models\SystemEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Tops up each business's content calendar when it's running thin.
 *
 * Business-scoped by design: it iterates tenants that have connected social
 * accounts and dispatches ContentAgent jobs WITH business_id set, so the agent
 * writes owned content (never the ownerless rows the old global version fed the
 * content pipeline).
 */
class AutoReplenishContent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 60;

    private const MAX_RUNNING_JOBS = 5;

    public function __construct()
    {
        $this->onQueue('low');
    }

    public function handle(): void
    {
        // Group connected accounts by business; skip the orphan (null) bucket.
        $byBusiness = SocialAccount::connected()
            ->whereNotNull('business_id')
            ->get(['business_id', 'platform'])
            ->groupBy('business_id');

        if ($byBusiness->isEmpty()) {
            return;
        }

        foreach ($byBusiness as $businessId => $accounts) {
            $business = Business::find($businessId);
            if (! $business || ! $business->is_active) {
                continue;
            }

            // Safety: don't dispatch more agent jobs if the queue is already busy
            // (checked per iteration so a burst of tenants can't blow past the cap).
            $runningJobs = AgentJob::withoutGlobalScopes()
                ->whereIn('status', ['pending', 'running'])
                ->count();
            if ($runningJobs >= self::MAX_RUNNING_JOBS) {
                Log::info('AutoReplenishContent: skipped — too many running agent jobs', ['count' => $runningJobs]);

                return;
            }

            foreach ($accounts->pluck('platform')->unique() as $platform) {
                $cooldownKey = "auto-replenish:{$business->id}:{$platform}:last_run";

                // 24h cooldown per business+platform
                if (Cache::has($cooldownKey)) {
                    continue;
                }

                // Count THIS business's calendar entries for the next 7 days.
                $upcomingCount = ContentCalendar::withoutGlobalScopes()
                    ->where('business_id', $business->id)
                    ->forPlatform($platform)
                    ->whereIn('status', ['draft', 'scheduled'])
                    ->where('scheduled_at', '>', now())
                    ->where('scheduled_at', '<=', now()->addDays(7))
                    ->count();

                if ($upcomingCount >= 3) {
                    continue;
                }

                // Log action BEFORE dispatching (anti-spam audit trail)
                SystemEvent::emit(
                    type:       'auto_replenish.dispatched',
                    message:    "AutoReplenish [{$business->name} · {$platform}]: dispatching ContentAgent "
                        . "(only {$upcomingCount} entries in next 7 days)",
                    severity:   'info',
                    source:     'social',
                    businessId: $business->id,
                );

                // Set cooldown BEFORE dispatching to prevent duplicate dispatches
                Cache::put($cooldownKey, true, now()->addHours(24));

                // Dispatch a business-scoped ContentAgent job to generate content.
                AgentJob::create([
                    'business_id'       => $business->id,
                    'agent_type'        => 'content',
                    'agent_class'       => ContentAgent::class,
                    'task_type'         => 'social',
                    'instruction'       => "Create 3 engaging {$platform} posts for {$business->name}'s content calendar. "
                        . "Write full captions + hashtags, then save each as a draft via the create_content_calendar tool. "
                        . "Focus on educational and entertaining content pillars.",
                    'short_description' => "Auto-replenish {$platform} content calendar",
                    'status'            => 'pending',
                    'metadata'          => ['source' => 'auto_replenish', 'platform' => $platform],
                ]);

                Log::info("AutoReplenishContent: dispatched ContentAgent for {$business->slug}/{$platform}");
            }
        }
    }
}
