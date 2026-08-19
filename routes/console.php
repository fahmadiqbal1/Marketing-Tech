<?php

use App\Jobs\AutoReplenishContent;
use App\Jobs\CheckAllSocialAccountHealth;
use App\Jobs\DispatchScheduledPosts;
use App\Jobs\FetchSocialMetrics;
use App\Jobs\ProcessTrends;
use App\Jobs\ReconcileSocialPublishes;
use App\Jobs\RefreshSocialTokens;
use App\Jobs\RepurposeContent;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

// Prune old agent memories daily at 2am
Schedule::command('agent:prune-memories')->dailyAt('02:00');

// Memory: keep the pgvector semantic store warm — embed new knowledge + lessons
// (idempotent; powers ContextAssembler's cheap vector-first retrieval).
Schedule::command('memory:backfill-embeddings')->everySixHours();

// Social: check for due scheduled posts every minute (queue: social)
Schedule::job(new DispatchScheduledPosts, 'social')->everyMinute();

// Social: reconcile ambiguous publish attempts against platform truth.
// SocialPublisher refuses to retry an unverified publish (duplicate risk);
// this is what unsticks those entries — never disable it while auto-post is on.
Schedule::job(new ReconcileSocialPublishes, 'social')->everyFiveMinutes();

// Social: auto-replenish content calendar when platforms run low (queue: low)
Schedule::job(new AutoReplenishContent, 'low')->dailyAt('08:00');

// Social: fetch real metrics for published posts (queue: low)
Schedule::job(new FetchSocialMetrics, 'low')->dailyAt('06:00');

// Social: repurpose top-performing content across platforms (queue: low)
Schedule::job(new RepurposeContent, 'low')->weekly();

// Social: analyse knowledge base patterns and create draft trend content (queue: low)
Schedule::job(new ProcessTrends, 'low')->everyFourHours();

// Social: refresh OAuth tokens expiring within 24h (queue: low)
Schedule::job(new RefreshSocialTokens, 'low')->dailyAt('03:00');

// Social: re-validate connected account tokens every hour (queue: low)
Schedule::job(new CheckAllSocialAccountHealth, 'low')->hourly();

// Intelligence: re-earn each client's learned patterns from measured
// performance and retire the ones whose evidence aged out. Running this is what
// makes expiry real — an unsupported pattern simply stops being renewed.
Schedule::job(new \App\Jobs\DistilLearnedPatterns, 'low')->dailyAt('04:45');

// Governance: close the decision journal's loop — attach what actually happened
// to decisions made a week ago, and state the lesson (queue: low).
Schedule::job(new \App\Jobs\SettleDecisionOutcomes, 'low')->dailyAt('05:00');

// Governance: quality-drift sweep. Only clients on Guarded Auto are checked —
// anyone on Approval Required already has a human in the loop. One-way: this
// only ever REDUCES autonomy; restoring it is an operator decision.
Schedule::job(new \App\Jobs\DetectQualityDrift, 'low')->dailyAt('06:15');

// Outcomes: pull activity + enquiries into the outcome ledger (queue: low).
// Runs before the weekly review so Monday's report reads a fresh ledger.
// Overlapping 7-day window; every ledger write is idempotent.
Schedule::job(new \App\Jobs\IngestOutcomes, 'low')->dailyAt('05:30');

// Reporting: weekly operating review per client + portfolio roll-up (queue: low).
// Monday 07:00 so the review covers a complete Mon–Sun week and is on the
// operator's desk before the working week starts.
Schedule::job(new \App\Jobs\GenerateWeeklyReviews, 'low')->weeklyOn(1, '07:00');

// Hiring: prune rejected candidates older than 30 days (queue: low)
use App\Jobs\PruneRejectedCandidates;
Schedule::job(new PruneRejectedCandidates, 'low')->dailyAt('02:30');

// Hiring: daily top-5 candidate digest to each business (queue: low)
use App\Jobs\SendCandidateDigest;
Schedule::job(new SendCandidateDigest, 'low')->dailyAt('17:00');

// Intelligence: extract strategic insights from outcome patterns (daily at 04:00)
use App\Jobs\ExtractStrategicInsights;
Schedule::job(new ExtractStrategicInsights, 'low')->dailyAt('04:00');

// Intelligence: score unscored strategic decisions + recalculate domain ROI (every 30 min)
use App\Jobs\ScoreStrategicDecisions;
Schedule::job(new ScoreStrategicDecisions, 'low')->everyThirtyMinutes();

// Intelligence: recalculate UCB1 model scores + rebalance budgets (nightly at 01:00)
use App\Jobs\RecalculateModelScores;
Schedule::job(new RecalculateModelScores, 'low')->dailyAt('01:00');

// ---------------------------------------------------------------------------
// Migrated from app/Console/Kernel.php (2026-08-19): that class extended
// Illuminate\Foundation\Console\Kernel but was never bound in bootstrap/app.php
// (this app uses the Laravel 11 native routes/console.php scheduler exclusively —
// see withRouting(commands: ...) below). Its schedule() method was 100% dead
// code; none of these ever ran in production. Do not add new schedule entries
// to app/Console/Kernel.php — it is being removed. Add them here instead.
// ---------------------------------------------------------------------------

// Supervisor monitoring — stuck workflow/job detection, dead-letter processing,
// pending Telegram alert sweep, health metrics. Every minute.
Schedule::command('supervisor:tick')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground()
    ->onFailure(function () {
        Log::error('supervisor:tick failed');
    });

// Gate 3, G3-4 — Telegram outbox dispatcher: delivers/retries any Telegram
// send that was recorded as intent but hasn't been confirmed sent yet.
Schedule::command('telegram:dispatch-outbox')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground()
    ->onFailure(function () {
        Log::error('telegram:dispatch-outbox failed');
    });

// Weekly content calendar planner — Sunday 04:00 UTC (= 09:00 Pakistan time).
// Generates next 7 days of drafts per active business; each draft creates a
// TG approval card via the SendCalendarApprovalCardJob saved-hook.
Schedule::command('calendar:plan-weekly')
    ->weeklyOn(0, '04:00')
    ->withoutOverlapping(30)
    ->onFailure(function () {
        Log::error('calendar:plan-weekly failed');
    });

// Learn from mistakes — distill recurring queue failures into shared
// ReasoningBank lessons every 6 hours. Closes the mistake-learning loop.
Schedule::command('lessons:mine-failures')
    ->everySixHours()
    ->withoutOverlapping(30)
    ->name('mine_failures_into_lessons');

// Autonomous knowledge dedup — keeps the lesson/research store clean without
// manual intervention. Daily at 03:00 UTC.
Schedule::command('knowledge:dedupe')
    ->dailyAt('03:00')
    ->withoutOverlapping(30)
    ->name('knowledge_dedupe');

// NOTE: skills:sync is deliberately NOT scheduled here yet. syncRegistry()
// never sets the NOT NULL `category` column for the 7 App\Skills\Marketing\*
// classes (they have no SkillsRegistrySeeder row), so running it today would
// throw on first sync. The executable skills path (skill_exec) is also
// orphaned — WorkflowDispatcher::dispatch(), its only producer entrypoint, has
// zero callers. Fix both before scheduling this (see remediation plan Phase 3).

// Prune old workflow logs, AI request history, and system events — daily 02:00.
Schedule::call(function () {
    \App\Models\WorkflowLog::where('logged_at', '<', now()->subDays(30))->delete();
    \App\Models\AiRequest::where('requested_at', '<', now()->subDays(90))->delete();
    \App\Models\SystemEvent::where('occurred_at', '<', now()->subDays(30))->delete();
})->dailyAt('02:00')->name('prune_old_records')->withoutOverlapping();

// Check for scheduled email campaigns — every 5 minutes.
Schedule::call(function () {
    \App\Models\Campaign::where('status', 'scheduled')
        ->where('schedule_at', '<=', now())
        ->each(function ($campaign) {
            app(\App\Services\Marketing\CampaignService::class)->sendCampaign($campaign);
        });
})->everyFiveMinutes()->name('send_scheduled_campaigns')->withoutOverlapping();

// Auto-run pending experiment analysis once sample size is reached — every 15 min.
Schedule::call(function () {
    \App\Models\Experiment::where('status', 'running')
        ->where('current_sample_size', '>=', \Illuminate\Support\Facades\DB::raw('min_sample_size'))
        ->each(function ($experiment) {
            app(\App\Services\Growth\ExperimentationEngine::class)->analyze($experiment);
        });
})->everyFifteenMinutes()->name('analyze_experiments')->withoutOverlapping();

// Decay context graph relevance scores — weekly.
Schedule::call(function () {
    \Illuminate\Support\Facades\DB::table('context_graph_nodes')
        ->where('created_at', '<', now()->subDays(7))
        ->update([
            'relevance_decay' => \Illuminate\Support\Facades\DB::raw('GREATEST(0.1, relevance_decay * 0.95)'),
        ]);
})->weekly()->name('decay_context_relevance');
