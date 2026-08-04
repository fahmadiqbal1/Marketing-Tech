<?php

use App\Jobs\AutoReplenishContent;
use App\Jobs\CheckAllSocialAccountHealth;
use App\Jobs\DispatchScheduledPosts;
use App\Jobs\FetchSocialMetrics;
use App\Jobs\ProcessTrends;
use App\Jobs\ReconcileSocialPublishes;
use App\Jobs\RefreshSocialTokens;
use App\Jobs\RepurposeContent;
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
