<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\PipelineActionController;
use App\Http\Controllers\SettingsController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::get('/', fn() => redirect('/dashboard'));

// ── Public legal pages (required by Meta App Review, OAuth providers) ───────
Route::view('/privacy', 'legal.privacy')->name('legal.privacy');
Route::view('/terms',   'legal.terms')->name('legal.terms');

// ── Public careers pages (per-tenant; no auth) ─────────────────────────────
Route::get ('/careers/{businessSlug}',               [\App\Http\Controllers\CareersController::class, 'index'])->name('careers.index');
Route::get ('/careers/{businessSlug}/{job}',         [\App\Http\Controllers\CareersController::class, 'show'])->name('careers.show');
Route::post('/careers/{businessSlug}/{job}/apply',   [\App\Http\Controllers\CareersController::class, 'apply'])
    ->middleware('throttle:10,1')->name('careers.apply');

// ── Custom careers-domain routing (CNAME) ──────────────────────────────────
// Served at the ROOT of a client's own careers_domain. ResolveCareersDomain
// (global, pre-routing) rewrites a matching-Host request under this prefix and
// tags it with the resolved business; `careers-domain` 404s any un-tagged hit.
// Not linked directly — the prefix is an internal rewrite target only.
Route::middleware('careers-domain')->prefix('_careers-domain')->group(function () {
    Route::get ('/',              [\App\Http\Controllers\CareersController::class, 'domainIndex'])->name('careers.domain.index');
    Route::post('/{job}/apply',   [\App\Http\Controllers\CareersController::class, 'domainApply'])
        ->middleware('throttle:10,1')->name('careers.domain.apply');
    Route::get ('/{job}',         [\App\Http\Controllers\CareersController::class, 'domainShow'])->name('careers.domain.show');
});

// ── Authentication routes ─────────────────────────────────────────────────────
Route::get('/login',    [AuthController::class, 'showLogin'])->name('login');
Route::post('/login',   [AuthController::class, 'login'])->middleware('throttle:20,1');
Route::post('/logout',  [AuthController::class, 'logout'])->name('logout');
Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
Route::post('/register',[AuthController::class, 'register'])->middleware('throttle:10,1');

// ── Password reset (guest) ────────────────────────────────────────────────────
Route::middleware('throttle:10,1')->group(function () {
    Route::get ('/forgot-password',  [\App\Http\Controllers\Auth\PasswordResetController::class, 'showForgot'])->name('password.request');
    Route::post('/forgot-password',  [\App\Http\Controllers\Auth\PasswordResetController::class, 'sendLink'])->name('password.email');
    Route::get ('/reset-password/{token}', [\App\Http\Controllers\Auth\PasswordResetController::class, 'showReset'])->name('password.reset');
    Route::post('/reset-password',   [\App\Http\Controllers\Auth\PasswordResetController::class, 'reset'])->name('password.update');
});

// ── Email verification (authenticated) ────────────────────────────────────────
Route::middleware('auth')->group(function () {
    Route::get ('/email/verify', [\App\Http\Controllers\Auth\EmailVerificationController::class, 'notice'])->name('verification.notice');
    Route::get ('/email/verify/{id}/{hash}', [\App\Http\Controllers\Auth\EmailVerificationController::class, 'verify'])
        ->middleware('signed')->name('verification.verify');
    Route::post('/email/verification-notification', [\App\Http\Controllers\Auth\EmailVerificationController::class, 'resend'])
        ->middleware('throttle:6,1')->name('verification.send');
});

// ── Billing / subscriptions (authenticated; reachable even when trial expired) ─
Route::middleware('auth')->group(function () {
    Route::get('/billing',                  [\App\Http\Controllers\BillingController::class, 'pricing'])->name('billing.pricing');
    Route::get('/billing/checkout/{plan:slug}', [\App\Http\Controllers\BillingController::class, 'checkout'])->name('billing.checkout');
    Route::get('/billing/success',          [\App\Http\Controllers\BillingController::class, 'success'])->name('billing.success');
    Route::get('/billing/cancel',           [\App\Http\Controllers\BillingController::class, 'cancel'])->name('billing.cancel');
    Route::get('/billing/portal',           [\App\Http\Controllers\BillingController::class, 'portal'])->name('billing.portal');

    // Reachable by an impersonated (non-admin) user to return to the operator.
    Route::get('/admin/stop-impersonating', [\App\Http\Controllers\AdminController::class, 'stopImpersonate'])->name('admin.stop-impersonate');

    // Account & data (GDPR: export + self-service deletion). Available even
    // before onboarding completes so users always retain control of their data.
    Route::get ('/account',         [\App\Http\Controllers\AccountController::class, 'show'])->name('account');
    Route::get ('/account/export',  [\App\Http\Controllers\AccountController::class, 'export'])->name('account.export')->middleware('throttle:6,1');
    Route::get ('/account/delete',  [\App\Http\Controllers\AccountController::class, 'confirmDelete'])->name('account.delete');
    Route::post('/account/delete',  [\App\Http\Controllers\AccountController::class, 'destroy'])->name('account.destroy');
});

// ── Operator admin console (superadmin only) ──────────────────────────────────
Route::prefix('admin')->name('admin.')
    ->middleware(['auth', \App\Http\Middleware\IsSuperAdmin::class])
    ->group(function () {
        // Portfolio cockpit — the cross-client morning view. Superadmin only:
        // it deliberately reads across tenants.
        Route::get('/portfolio',                     [\App\Http\Controllers\PortfolioController::class, 'index'])->name('portfolio');
        Route::get('/portfolio/overview',            [\App\Http\Controllers\PortfolioController::class, 'apiOverview'])->name('portfolio.overview');

        Route::get('/',                              [\App\Http\Controllers\AdminController::class, 'index'])->name('tenants');
        Route::post('/tenants',                      [\App\Http\Controllers\AdminController::class, 'createTenant'])->name('tenant.create');
        Route::get('/tenants/{business}',            [\App\Http\Controllers\AdminController::class, 'show'])->name('tenant');
        Route::post('/tenants/{business}/suspend',   [\App\Http\Controllers\AdminController::class, 'suspend'])->name('suspend');
        Route::post('/tenants/{business}/restore',   [\App\Http\Controllers\AdminController::class, 'restore'])->name('restore');
        Route::post('/tenants/{business}/users',     [\App\Http\Controllers\AdminController::class, 'addUser'])->name('user.create');
        Route::post('/tenants/{business}/grant-plan', [\App\Http\Controllers\AdminController::class, 'grantPlan'])->name('grant-plan');
        Route::post('/tenants/{business}/extend-trial', [\App\Http\Controllers\AdminController::class, 'extendTrial'])->name('extend-trial');
        Route::post('/tenants/{business}/brand-voice', [\App\Http\Controllers\AdminController::class, 'setBrandVoice'])->name('brand-voice');
        Route::post('/tenants/{business}/compliance-domain', [\App\Http\Controllers\AdminController::class, 'setComplianceDomain'])->name('compliance-domain');
        Route::post('/tenants/{business}/autonomy',    [\App\Http\Controllers\AdminController::class, 'setAutonomy'])->name('autonomy');
        Route::post('/tenants/{business}/autonomy/promote', [\App\Http\Controllers\AdminController::class, 'promoteAutonomy'])->name('autonomy.promote');
        Route::post('/tenants/{business}/careers-domain', [\App\Http\Controllers\AdminController::class, 'setCareersDomain'])->name('careers-domain');
        Route::post('/tenants/{business}/understand', [\App\Http\Controllers\AdminController::class, 'rescanWebsite'])->name('understand');
        Route::post('/tenants/{business}/impersonate', [\App\Http\Controllers\AdminController::class, 'impersonate'])->name('impersonate');
        Route::post('/tenants/{business}/purge',       [\App\Http\Controllers\AdminController::class, 'purgeTenant'])->name('purge');
    });

// ── Onboarding wizard (authed, but NOT behind EnsureOnboarded) ────────────────
Route::middleware('auth')->group(function () {
    Route::get ('/onboarding',          [\App\Http\Controllers\OnboardingController::class, 'show'])->name('onboarding');
    Route::get ('/onboarding/state',    [\App\Http\Controllers\OnboardingController::class, 'state']);
    Route::post('/onboarding/complete', [\App\Http\Controllers\OnboardingController::class, 'complete']);
});

// ── Social OAuth — canonical short URLs (matches what the dashboard tells users
// to paste into the platform dev portals). Auth required, NOT EnsureOnboarded.
Route::middleware('auth')->group(function () {
    Route::get('/oauth/instagram/redirect',  [DashboardController::class, 'socialInstagramRedirect']);
    Route::get('/oauth/instagram/callback',  [DashboardController::class, 'socialInstagramCallback']);
    Route::get('/oauth/twitter/redirect',    [DashboardController::class, 'socialTwitterRedirect']);
    Route::get('/oauth/twitter/callback',    [DashboardController::class, 'socialTwitterCallback']);
    Route::get('/oauth/linkedin/redirect',   [DashboardController::class, 'socialLinkedInRedirect']);
    Route::get('/oauth/linkedin/callback',   [DashboardController::class, 'socialLinkedInCallback']);
    Route::get('/oauth/facebook/redirect',   [DashboardController::class, 'socialFacebookRedirect']);
    Route::get('/oauth/facebook/callback',   [DashboardController::class, 'socialFacebookCallback']);
    Route::get('/oauth/tiktok/redirect',     [DashboardController::class, 'socialTikTokRedirect']);
    Route::get('/oauth/tiktok/callback',     [DashboardController::class, 'socialTikTokCallback']);
    Route::get('/oauth/youtube/redirect',    [DashboardController::class, 'socialYouTubeRedirect']);
    Route::get('/oauth/youtube/callback',    [DashboardController::class, 'socialYouTubeCallback']);
    Route::get('/oauth/threads/redirect',    [DashboardController::class, 'socialThreadsRedirect']);
    Route::get('/oauth/threads/callback',    [DashboardController::class, 'socialThreadsCallback']);
});

Route::get('/health', function () {
    $checks  = [];
    $healthy = true;

    // ── Database ──────────────────────────────────────────────────────────
    try {
        DB::connection()->getPdo();
        $pendingJobs      = DB::table('jobs')->count();
        $failedJobs       = DB::table('failed_jobs')->count();
        $oldestPending    = DB::table('jobs')->orderBy('created_at')->value('created_at');
        $oldestAt         = $oldestPending ? Carbon::createFromTimestamp((int) $oldestPending) : null;
        $queueLagSeconds  = $oldestAt ? now()->diffInSeconds($oldestAt) : 0;

        $lastActivity = \App\Models\AgentTask::whereIn('status', ['completed', 'failed'])
            ->latest('updated_at')->value('updated_at');

        $checks['database'] = [
            'ok'                 => true,
            'pending_jobs'       => $pendingJobs,
            'failed_jobs'        => $failedJobs,
            'queue_lag_seconds'  => $queueLagSeconds,
            'worker_healthy'     => $queueLagSeconds < 300,
            'last_task_activity' => optional($lastActivity)?->toIso8601String(),
        ];

        // Check pgvector extension (PostgreSQL only)
        if (config('database.default') === 'pgsql') {
            $hasVector = DB::selectOne("SELECT COUNT(*) as cnt FROM pg_extension WHERE extname = 'vector'")?->cnt > 0;
            $checks['database']['pgvector'] = $hasVector ? 'enabled' : 'missing';
            if (! $hasVector) {
                $healthy = false;
            }
        }
    } catch (\Throwable $e) {
        $checks['database'] = ['ok' => false, 'error' => $e->getMessage()];
        $healthy = false;
    }

    // ── Redis ─────────────────────────────────────────────────────────────
    try {
        $pong = Redis::ping();
        $pongStr = is_object($pong) ? (string) $pong : (string) $pong;
        $checks['redis'] = ['ok' => str_contains(strtoupper($pongStr), 'PONG')];
    } catch (\Throwable $e) {
        $checks['redis'] = ['ok' => false, 'error' => $e->getMessage()];
        $healthy = false;
    }

    // ── Storage (local write test) ────────────────────────────────────────
    try {
        $testPath = 'health-check-' . time() . '.tmp';
        Storage::put($testPath, 'ok');
        Storage::delete($testPath);
        $checks['storage'] = ['ok' => true, 'disk' => config('filesystems.default')];
    } catch (\Throwable $e) {
        $checks['storage'] = ['ok' => false, 'error' => $e->getMessage()];
        $healthy = false;
    }

    // ── Cache ─────────────────────────────────────────────────────────────
    try {
        Cache::put('health-check', 'ok', 5);
        $val = Cache::get('health-check');
        $checks['cache'] = ['ok' => $val === 'ok', 'driver' => config('cache.default')];
    } catch (\Throwable $e) {
        $checks['cache'] = ['ok' => false, 'error' => $e->getMessage()];
        $healthy = false;
    }

    if (! $healthy) {
        Log::warning('Health check degraded', ['checks' => $checks]);
    }

    return response()->json([
        'status'    => $healthy ? 'healthy' : 'degraded',
        'timestamp' => now()->toIso8601String(),
        'ok'        => $healthy,
        'checks'    => $checks,
    ], $healthy ? 200 : 503);
});

Route::prefix('dashboard')->middleware(['auth', \App\Http\Middleware\EnsureActiveBusiness::class, \App\Http\Middleware\EnsureEmailVerified::class, \App\Http\Middleware\EnsureOnboarded::class])->group(function () {
    Route::get('/',           [DashboardController::class, 'overview']);
    Route::get('/workflows',  [DashboardController::class, 'workflows']);
    Route::get('/jobs',       [DashboardController::class, 'jobs']);
    Route::get('/campaigns',          [DashboardController::class, 'campaigns']);
    Route::get('/campaigns/{id}',     [DashboardController::class, 'campaignDetail']);
    Route::get('/candidates', [DashboardController::class, 'candidates']);
    Route::get('/hiring',     [\App\Http\Controllers\HiringController::class, 'index'])->name('dashboard.hiring');
    Route::get('/content',    [DashboardController::class, 'content']);
    Route::get('/system',     [DashboardController::class, 'system']);
    Route::get('/audit',      [DashboardController::class, 'audit'])->name('dashboard.audit');
    Route::get('/operations', [\App\Http\Controllers\OperationsController::class, 'index'])->name('dashboard.operations');
    Route::get('/approvals',  [\App\Http\Controllers\ApprovalController::class, 'index'])->name('dashboard.approvals');
    Route::get('/reviews',    [\App\Http\Controllers\ReviewController::class, 'index'])->name('dashboard.reviews');
    Route::get('/outcomes',   [\App\Http\Controllers\OutcomeController::class, 'index'])->name('dashboard.outcomes');
    Route::get('/settings',   [SettingsController::class,  'index']);
    Route::get('/billing',    [\App\Http\Controllers\BillingController::class, 'settings'])->name('dashboard.billing');
    Route::get('/pipeline',   [DashboardController::class, 'pipeline']);
    Route::get('/knowledge',      [DashboardController::class, 'knowledge']);
    Route::get('/social',         [DashboardController::class, 'social']);
    Route::get('/intelligence',   [DashboardController::class, 'intelligence'])->name('dashboard.intelligence');
    Route::view('/agent-os',      'agent-os')->name('dashboard.agent-os');
    Route::view('/catchment',     'catchment')->name('dashboard.catchment');

    Route::prefix('api')->group(function () {

        // ── Polling / read endpoints ─────────────────────────────────────────────
        Route::middleware('throttle:300,1')->group(function () {
            Route::get('/stats',                       [DashboardController::class, 'apiStats']);
            Route::get('/workflows',                   [DashboardController::class, 'apiWorkflows']);
            Route::get('/workflows/{id}',              [DashboardController::class, 'apiWorkflowDetail']);
            Route::get('/jobs',                        [DashboardController::class, 'apiJobs']);
            Route::get('/campaigns',                   [DashboardController::class, 'apiCampaigns']);
            Route::get('/campaigns/{id}/intelligence', [PipelineActionController::class, 'campaignIntelligence']);
            Route::get('/campaigns/{id}/detail',       [DashboardController::class, 'apiCampaignDetail']);
            Route::get('/candidates',                  [DashboardController::class, 'apiCandidates']);
            Route::get('/candidates/{id}',             [DashboardController::class, 'apiCandidateDetail']);
            Route::get('/content',                     [DashboardController::class, 'apiContent']);
            Route::get('/content/{id}',                [DashboardController::class, 'apiContentDetail']);
            Route::get('/system-events',               [DashboardController::class, 'apiSystemEvents']);
            Route::get('/audit-timeline',               [DashboardController::class, 'apiAuditTimeline']);
            Route::get('/exceptions',                  [\App\Http\Controllers\OperationsController::class, 'apiExceptions']);
            Route::get('/approvals',                   [\App\Http\Controllers\ApprovalController::class, 'apiQueue']);
            Route::get('/reviews',                     [\App\Http\Controllers\ReviewController::class,   'apiIndex']);
            Route::get('/outcomes',                    [\App\Http\Controllers\OutcomeController::class,  'apiSummary']);
            Route::get('/ai-costs',                    [DashboardController::class, 'apiAiCosts']);
            Route::get('/keys-doctor',                 [DashboardController::class, 'apiKeysDoctor']);
            Route::get('/settings',                    [SettingsController::class,  'show']);
            Route::get('/integrations',                [SettingsController::class,  'integrations']);
            Route::get('/pipeline',                    [DashboardController::class, 'apiPipeline']);
            Route::get('/knowledge',                   [DashboardController::class, 'apiKnowledge']);
            Route::get('/knowledge/import-status',     [DashboardController::class, 'apiKnowledgeImportStatus']);
            Route::get('/custom-platforms',            [DashboardController::class, 'apiCustomPlatforms']);
            Route::get('/variations/{jobId}',          [PipelineActionController::class, 'listVariations']);
            Route::get('/mcp-servers',                 [DashboardController::class, 'apiMcpServers']);

            // Social media — reads/polling
            Route::get('/content-calendar',            [DashboardController::class, 'apiContentCalendar']);
            Route::get('/hashtag-sets',                [DashboardController::class, 'apiHashtagSets']);
            Route::get('/social-accounts',             [DashboardController::class, 'apiSocialAccounts']);
            Route::get('/trend-insights',              [DashboardController::class, 'apiTrendInsights']);
            Route::get('/social/health',               [DashboardController::class, 'apiSocialHealth']);
            Route::get('/social-credentials',         [DashboardController::class, 'apiSocialCredentials']);

            // Agent OS — mission control reads
            Route::get('/agent-os/overview',          [\App\Http\Controllers\AgentOsController::class, 'overview']);
            Route::get('/agent-os/processes',         [\App\Http\Controllers\AgentOsController::class, 'processes']);
            Route::get('/agent-os/syscalls',          [\App\Http\Controllers\AgentOsController::class, 'syscalls']);
            Route::get('/agent-os/kernel/scheduler',  [\App\Http\Controllers\AgentOsController::class, 'kernelScheduler']);
            Route::get('/agent-os/kernel/memory',     [\App\Http\Controllers\AgentOsController::class, 'kernelMemory']);
            Route::get('/agent-os/kernel/storage',    [\App\Http\Controllers\AgentOsController::class, 'kernelStorage']);
            Route::get('/agent-os/kernel/tools',      [\App\Http\Controllers\AgentOsController::class, 'kernelTools']);
            Route::get('/agent-os/kernel/context',    [\App\Http\Controllers\AgentOsController::class, 'kernelContext']);
            Route::get('/agent-os/kernel/policy',     [\App\Http\Controllers\AgentOsController::class, 'kernelPolicy']);
            Route::get('/agent-os/capabilities',      [\App\Http\Controllers\AgentOsController::class, 'capabilities']);
            Route::get('/agent-os/onboarding',        [\App\Http\Controllers\AgentOsController::class, 'onboarding']);

            // Patient catchment — reads
            Route::get('/catchment',                  [\App\Http\Controllers\PatientCatchmentController::class, 'index']);
            Route::get('/catchment/markers',          [\App\Http\Controllers\PatientCatchmentController::class, 'markers']);
            Route::get('/catchment/stats',            [\App\Http\Controllers\PatientCatchmentController::class, 'stats']);
        });

        // ── Write / action endpoints ──────────────────────────────────────────────
        Route::middleware('throttle:200,1')->group(function () {
            Route::post('/campaigns',                           [DashboardController::class,      'apiCreateCampaign']);
            Route::post('/campaigns/{id}/pause',               [DashboardController::class,      'apiPauseCampaign']);
            Route::post('/campaigns/{id}/resume',              [DashboardController::class,      'apiResumeCampaign']);
            Route::post('/campaigns/{id}/accept',              [DashboardController::class,      'apiAcceptCampaign']);
            Route::post('/campaigns/{id}/improve',              [DashboardController::class,      'apiImproveCampaign']);
            Route::post('/campaigns/{id}/deny',                 [DashboardController::class,      'apiDenyCampaign']);
            Route::post('/workflows/{id}/approve',              [DashboardController::class,      'apiWorkflowApprove']);
            Route::post('/workflows/{id}/cancel',               [DashboardController::class,      'apiWorkflowCancel']);
            Route::post('/workflows/{id}/retry',                [DashboardController::class,      'apiWorkflowRetry']);

            // Outcome ledger — manual entry for what the platform cannot observe
            // (bookings, sales, their value, offline spend). See OutcomeController.
            Route::post('/outcomes',                            [\App\Http\Controllers\OutcomeController::class, 'apiRecord']);

            // Weekly operating reviews (see ReviewController)
            Route::post('/reviews/generate',                    [\App\Http\Controllers\ReviewController::class, 'apiGenerate']);
            Route::post('/reviews/{id}/annotate',               [\App\Http\Controllers\ReviewController::class, 'apiAnnotate']);

            // Approval centre bulk actions (see ApprovalController)
            Route::post('/approvals/bulk-approve',              [\App\Http\Controllers\ApprovalController::class, 'apiBulkApprove']);
            Route::post('/approvals/dismiss-expired',           [\App\Http\Controllers\ApprovalController::class, 'apiDismissExpired']);

            // Exception queue actions (see OperationsController)
            Route::post('/exceptions/breakers/reset',           [\App\Http\Controllers\OperationsController::class, 'apiResetBreaker']);
            Route::post('/exceptions/reconcile',                [\App\Http\Controllers\OperationsController::class, 'apiReconcileNow']);
            Route::post('/exceptions/receipts/{id}/release',    [\App\Http\Controllers\OperationsController::class, 'apiReleaseReceipt']);
            Route::post('/exceptions/dead-letters/{id}/retry',   [\App\Http\Controllers\OperationsController::class, 'apiRetryDeadLetter']);
            Route::post('/exceptions/dead-letters/{id}/resolve', [\App\Http\Controllers\OperationsController::class, 'apiResolveDeadLetter']);
            Route::post('/exceptions/dead-letters/{id}/abandon', [\App\Http\Controllers\OperationsController::class, 'apiAbandonDeadLetter']);

            // Telegram bot status (its writes are owner-only, in the tenant-admin group below).
            Route::get   ('/telegram-bot',                     [\App\Http\Controllers\TelegramController::class, 'dashboardStatus']);
            Route::post('/knowledge',                           [DashboardController::class,      'apiKnowledgeCreate']);

            // Agent OS — semantic terminal (rate-limited separately below — this is for owner-typed commands).
            Route::post('/agent-os/terminal',                   [\App\Http\Controllers\AgentOsController::class, 'terminal'])
                ->middleware('throttle:30,1');

            // Patient catchment — writes
            Route::post  ('/catchment',                         [\App\Http\Controllers\PatientCatchmentController::class, 'store']);
            Route::patch ('/catchment/{id}',                    [\App\Http\Controllers\PatientCatchmentController::class, 'update']);
            Route::post  ('/catchment/{id}/geocode',            [\App\Http\Controllers\PatientCatchmentController::class, 'geocode']);
            Route::delete('/catchment/{id}',                    [\App\Http\Controllers\PatientCatchmentController::class, 'destroy']);
            Route::delete('/knowledge/{id}',                    [DashboardController::class,      'apiKnowledgeDelete']);
            Route::post('/pipeline/steps/{id}/skip',            [PipelineActionController::class, 'skipStep']);
            Route::post('/pipeline/jobs/{id}/retry',            [PipelineActionController::class, 'retryJob']);
            Route::post('/pipeline/jobs/{id}/promote-winner',   [PipelineActionController::class, 'promoteWinner']);
            Route::post('/pipeline/jobs/{id}/rerun-from-winner',[PipelineActionController::class, 'rerunFromWinner']);
            Route::post('/variations/{id}/performance',         [PipelineActionController::class, 'recordPerformance']);

            // Social media — writes/actions
            Route::post('/content-calendar',                    [DashboardController::class, 'apiCreateCalendarEntry']);
            Route::put('/content-calendar/{id}',                [DashboardController::class, 'apiUpdateCalendarEntry']);
            Route::delete('/content-calendar/{id}',             [DashboardController::class, 'apiDeleteCalendarEntry']);
            Route::post('/content-calendar/{id}/approve',       [DashboardController::class, 'apiApproveCalendarEntry']);
            Route::post('/content-calendar/{id}/reject',        [DashboardController::class, 'apiRejectCalendarEntry']);
            // Creative supply chain: one approved idea → governed platform variants,
            // each with its own policy decision and approval.
            Route::post('/content-calendar/{id}/fan-out',       [DashboardController::class, 'apiFanOutCalendarEntry']);
            Route::post('/hashtag-sets',                        [DashboardController::class, 'apiCreateHashtagSet']);
            Route::delete('/hashtag-sets/{id}',                 [DashboardController::class, 'apiDeleteHashtagSet']);

            // Hiring: candidate resume intake + stage updates
            Route::post('/candidates/apply', [DashboardController::class, 'apiCandidateApply']);
            Route::patch('/candidates/{id}', [DashboardController::class, 'apiPatchCandidate']);
            // Hiring: job-posting management
            Route::get  ('/job-postings',            [\App\Http\Controllers\HiringController::class, 'apiJobPostings']);
            Route::post ('/job-postings',            [\App\Http\Controllers\HiringController::class, 'apiCreateJob']);
            Route::patch('/job-postings/{id}',       [\App\Http\Controllers\HiringController::class, 'apiSetJobStatus']);
            Route::post ('/job-postings/{id}/promote', [\App\Http\Controllers\HiringController::class, 'apiPromoteJob']);
            Route::post ('/job-postings/generate-description', [\App\Http\Controllers\HiringController::class, 'apiGenerateJobDescription']);

            // Social platform OAuth app credentials
            Route::post('/social-accounts/{id}/test', [DashboardController::class, 'apiTestSocialAccount']);
            Route::get('/social/quota-status', [DashboardController::class, 'apiSocialQuotaStatus']);

            // Intelligence layer
            Route::get('/intelligence/stats', [DashboardController::class, 'apiIntelligenceStats']);
        });

        // ── Owner-only: anything that holds a client's keys or widens what agents
        // can reach (see IsTenantAdmin). Staff logins keep the day-to-day work.
        Route::middleware(['tenant-admin', 'throttle:200,1'])->group(function () {
            Route::post('/settings',                            [SettingsController::class,       'update']);
            Route::post('/platform',                           [DashboardController::class,      'savePlatform']);
            Route::post('/test-connection',                     [DashboardController::class,      'testConnection']);
            Route::post('/agents/{name}/prompt',                [DashboardController::class,      'apiUpdatePrompt']);

            // Per-business Telegram bot lifecycle (see TelegramController for tenant scoping).
            Route::post  ('/telegram-bot',                     [\App\Http\Controllers\TelegramController::class, 'dashboardSave']);
            Route::post  ('/telegram-bot/register-webhook',    [\App\Http\Controllers\TelegramController::class, 'dashboardRegister']);
            Route::post  ('/telegram-bot/test',                [\App\Http\Controllers\TelegramController::class, 'dashboardTest']);
            Route::post  ('/telegram-bot/pairing-code',        [\App\Http\Controllers\TelegramController::class, 'dashboardGeneratePairingCode']);
            Route::delete('/telegram-bot',                     [\App\Http\Controllers\TelegramController::class, 'dashboardDisconnect']);

            Route::post('/mcp-servers',                        [DashboardController::class,      'apiMcpServerCreate']);
            Route::delete('/mcp-servers/{id}',                  [DashboardController::class,      'apiMcpServerDelete']);

            Route::post('/social-accounts',                     [DashboardController::class, 'apiUpsertSocialAccount']);
            Route::patch('/social-accounts/{id}',               [DashboardController::class, 'apiPatchSocialAccount']);
            Route::delete('/social-accounts/{id}',              [DashboardController::class, 'apiDeleteSocialAccount']);
            Route::post('/social-credentials', [DashboardController::class, 'apiStoreSocialCredentials']);
            Route::post('/social-credentials/{platform}/verify', [DashboardController::class, 'apiVerifySocialCredentials']);

            // Manual-credential platforms (no OAuth — user supplies handle+password
            // or instance+token). Live-verified before save; never dummy-green.
            Route::post('/social/bluesky/connect',  [DashboardController::class, 'apiConnectBluesky']);
            Route::post('/social/mastodon/connect', [DashboardController::class, 'apiConnectMastodon']);
        });

        // ── Operator-only: platform-wide resources (SMTP/Stripe config, the shared
        // custom AI platform registry). A client owner must never change what every
        // other client depends on, e.g. where password-reset mail is sent.
        Route::middleware([\App\Http\Middleware\IsSuperAdmin::class, 'throttle:200,1'])->group(function () {
            Route::post('/integrations',                        [SettingsController::class,       'saveIntegrations']);
            Route::post('/custom-platforms',                    [DashboardController::class,      'apiCustomPlatformCreate']);
            Route::delete('/custom-platforms/{id}',             [DashboardController::class,      'apiCustomPlatformDelete']);
        });

        // ── Heavy / expensive operations ──────────────────────────────────────────
        Route::middleware('throttle:60,1')->group(function () {
            Route::post('/knowledge/github', [DashboardController::class, 'apiKnowledgeGitHub'])->middleware('tenant-admin');
            // Social media — heavy ops
            Route::post('/content-calendar/{id}/publish',       [DashboardController::class, 'apiPublishCalendarEntry']);
        });
    });
});
