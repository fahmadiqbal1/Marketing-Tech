<?php

namespace App\Http\Controllers;

use App\Jobs\EvaluateSocialAccount;
use App\Jobs\TestSocialConnectionJob;
use App\Jobs\GenerateCampaignConceptJob;
use App\Jobs\IngestAiPlatformCapabilities;
use App\Jobs\IngestGitHubRepo;
use App\Jobs\IngestMcpServerCapabilities;
use App\Models\McpServer;
use App\Models\AgentJob;
use App\Models\Campaign;
use App\Models\SystemEvent;
use App\Models\Candidate;
use App\Models\ContentCalendar;
use App\Models\ContentItem;
use App\Models\CustomAiPlatform;
use App\Models\HashtagSet;
use App\Models\SocialAccount;
use App\Services\IterationEngineService;
use App\Services\Social\SocialPlatformService;
use App\Services\Social\Platforms\InstagramService;
use App\Services\Social\Platforms\TwitterService;
use App\Services\Social\Platforms\LinkedInService;
use App\Services\Social\Platforms\FacebookService;
use App\Services\Social\Platforms\TikTokService;
use App\Services\Social\Platforms\YouTubeService;
use App\Models\AgentStep;
use App\Models\AgentTask;
use App\Models\ContentVariation;
use App\Models\GeneratedOutput;
use App\Models\KnowledgeBase;
use App\Services\CampaignContextService;
use App\Services\Marketing\CampaignService;
use App\Services\AI\AnthropicService;
use App\Services\AI\GeminiService;
use App\Services\AI\OpenAIService;
use App\Services\ApiCredentialService;
use App\Services\Dashboard\DashboardStatsService;
use App\Services\Knowledge\VectorStoreService;
use App\Workflows\WorkflowDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * DashboardController – thin controller.
 * All query logic lives in DashboardStatsService.
 */
class DashboardController extends Controller
{
    public function __construct(
        private readonly DashboardStatsService  $stats,
        private readonly ApiCredentialService   $credentials,
        private readonly CampaignContextService $campaignContext,
    ) {}

    // ── Page renders ──────────────────────────────────────────────────

    public function overview()   { return view('overview'); }
    public function workflows()  { return view('workflows'); }
    public function jobs()       { return view('jobs'); }
    public function campaigns()  { return view('campaigns'); }
    public function candidates() { return view('candidates'); }
    public function content()    { return view('content'); }
    public function system()     { return view('system'); }
    public function audit()      { return view('audit'); }
    public function pipeline()   { return view('pipeline', ['agents' => config('agents.agents', [])]); }
    public function knowledge()  { return view('knowledge'); }

    // ── API: Overview stats ───────────────────────────────────────────

    public function apiStats(): JsonResponse
    {
        return response()->json($this->stats->getStats());
    }

    // ── API: Workflows ────────────────────────────────────────────────

    public function apiWorkflows(Request $request): JsonResponse
    {
        $workflows = $this->stats->getWorkflows($request->only(['status', 'type', 'search']));
        return response()->json($workflows);
    }

    public function apiWorkflowDetail(string $id): JsonResponse
    {
        return response()->json($this->stats->getWorkflowDetail($id));
    }

    public function apiWorkflowApprove(string $id): JsonResponse
    {
        $approved = app(WorkflowDispatcher::class)->approve($id, 'dashboard');
        return response()->json(['approved' => $approved]);
    }

    public function apiWorkflowCancel(string $id): JsonResponse
    {
        $cancelled = app(WorkflowDispatcher::class)->cancel($id);
        return response()->json(['cancelled' => $cancelled]);
    }

    public function apiWorkflowRetry(string $id): JsonResponse
    {
        $retried = app(WorkflowDispatcher::class)->retry($id);
        return response()->json(['retried' => $retried]);
    }

    // ── API: Agent Jobs ───────────────────────────────────────────────

    public function apiJobs(Request $request): JsonResponse
    {
        $data = $this->stats->getJobs($request->only(['status', 'agent_type']));

        $topReason = AgentJob::where('status', 'failed')
            ->whereNotNull('error_message')
            ->latest()
            ->limit(20)
            ->pluck('error_message')
            ->groupBy(fn ($m) => Str::limit($m, 60))
            ->sortByDesc(fn ($g) => $g->count())
            ->keys()
            ->first();

        $data['top_failure_reason'] = $topReason;

        return response()->json($data);
    }

    // ── API: Campaigns ────────────────────────────────────────────────

    public function apiCampaigns(): JsonResponse
    {
        return response()->json($this->stats->getCampaigns());
    }

    public function apiCreateCampaign(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name'        => 'required|string|max:255',
            'type'        => 'required|in:email,social,sms,push,ads',
            'audience'    => 'nullable|string|max:255',
            'subject'     => 'nullable|string|max:500',
            'schedule_at' => 'nullable|date',
            'brief'       => 'nullable|string|max:2000',
            'generate'    => 'nullable|boolean',
        ]);

        // Campaign::booted() auto-fills business_id from the authenticated user
        // (same pattern as every other tenant-scoped model) — no need to set it here.
        $generate = (bool) ($validated['generate'] ?? false);
        unset($validated['generate']);

        $campaign = Campaign::create(array_merge($validated, [
            'status' => $generate ? 'generating' : 'draft',
        ]));

        if ($generate) {
            GenerateCampaignConceptJob::dispatch($campaign->id);
        }

        return response()->json($campaign, 201);
    }

    public function apiPauseCampaign(string $id): JsonResponse
    {
        $campaign = Campaign::findOrFail($id);
        $campaign->update(['status' => 'paused']);

        return response()->json($campaign->fresh());
    }

    public function apiResumeCampaign(string $id): JsonResponse
    {
        $campaign = Campaign::findOrFail($id);
        $campaign->update(['status' => 'active']);

        return response()->json($campaign->fresh());
    }

    /**
     * Accept the AI-generated concept: each sample post becomes a
     * pending-moderation ContentCalendar draft — the SAME approval pipeline
     * every other content path uses (never auto-approved). See
     * HiringController::apiPromoteJob for the identical pattern.
     */
    public function apiAcceptCampaign(string $id): JsonResponse
    {
        $campaign = Campaign::findOrFail($id);
        if ($campaign->status !== 'review') {
            return response()->json(['error' => 'Campaign is not awaiting review.'], 422);
        }

        // Read the canonical typed brief (adapts a legacy concept-only campaign).
        // publishableDeliverables() already enforces the content_calendar
        // platform enum and drops empty copy.
        $brief = $campaign->brief();

        if (! $brief) {
            return response()->json(['error' => 'This campaign has no brief to accept.'], 422);
        }

        // Accepting only creates PENDING drafts — nothing reaches a platform, so
        // this is not gated as an outbound action (SocialPublisher owns that).
        // What the brief does drive is per-item risk: a campaign committing a
        // budget or making a proof claim must not auto-approve its drafts just
        // because the individual posts read calmly.
        $context = $brief->policyContext();

        $created = 0;
        foreach ($brief->publishableDeliverables() as $deliverable) {
            $entry = new ContentCalendar([
                'business_id'   => $campaign->business_id,
                'title'         => Str::limit($campaign->name . ' — ' . ucfirst($deliverable['platform']), 120),
                'platform'      => $deliverable['platform'],
                'content_type'  => $deliverable['content_type'],
                'status'        => 'draft',
                'draft_content' => $deliverable['draft'],
                'hashtags'      => $deliverable['hashtags'],
                'campaign_id'   => $campaign->id,
                'metadata'      => [
                    'source'         => 'campaign_brief',
                    'campaign_id'    => $campaign->id,
                    'brief_version'  => $brief->schemaVersion,
                ],
            ]);

            // Per-item decision so the approval queue can state the reason.
            // applyInitialModeration() is the one place that decides whether
            // approved/auto_approved also becomes schedulable — see
            // CalendarApprovalService.
            app(\App\Services\Content\CalendarApprovalService::class)->applyInitialModeration(
                $entry,
                $context + ['text' => $deliverable['draft']],
            );

            $entry->save();

            $created++;
        }

        $campaign->update(['status' => 'active']);

        SystemEvent::emit(
            'campaign.accepted',
            "Campaign \"{$campaign->name}\" accepted — {$created} draft(s) created for approval.",
            'info',
            'marketing',
            $campaign->id,
            Campaign::class,
            ['created' => $created, 'brief_version' => $brief->schemaVersion, 'gaps' => $brief->gaps()],
        );

        return response()->json($campaign->fresh());
    }

    /**
     * Push operator feedback into revision history and regenerate the concept.
     * GenerateCampaignConceptJob reads the latest concept.revisions entry to
     * build the "address every point" prompt — no separate payload needed.
     */
    public function apiImproveCampaign(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'comments' => 'required|string|max:2000',
        ]);

        $campaign = Campaign::findOrFail($id);
        if ($campaign->status !== 'review') {
            return response()->json(['error' => 'Campaign is not awaiting review.'], 422);
        }

        $concept   = (array) ($campaign->concept ?? []);
        $revisions = (array) ($concept['revisions'] ?? []);
        $revisions[] = [
            'comments'         => $validated['comments'],
            'at'               => now()->toIso8601String(),
            'concept_snapshot' => Arr::except($concept, ['revisions']),
        ];
        $concept['revisions'] = $revisions;

        $campaign->update([
            'concept' => $concept,
            'status'  => 'generating',
        ]);

        GenerateCampaignConceptJob::dispatch($campaign->id);

        return response()->json($campaign->fresh());
    }

    /** Archive the campaign; reason is kept on the concept for the learning loop. */
    public function apiDenyCampaign(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'nullable|string|max:2000',
        ]);

        $campaign = Campaign::findOrFail($id);
        if ($campaign->status !== 'review') {
            return response()->json(['error' => 'Campaign is not awaiting review.'], 422);
        }

        $concept = (array) ($campaign->concept ?? []);
        $concept['denied'] = [
            'reason' => $validated['reason'] ?? null,
            'at'     => now()->toIso8601String(),
        ];

        $campaign->update([
            'concept' => $concept,
            'status'  => 'archived',
        ]);

        SystemEvent::emit(
            'campaign.denied',
            "Campaign \"{$campaign->name}\" denied" . (! empty($validated['reason']) ? ": {$validated['reason']}" : '.'),
            'info',
            'marketing',
            $campaign->id,
            Campaign::class,
            ['reason' => $validated['reason'] ?? null],
        );

        return response()->json($campaign->fresh());
    }

    // ── API: Candidates ───────────────────────────────────────────────

    public function apiCandidates(Request $request): JsonResponse
    {
        return response()->json($this->stats->getCandidates($request->only(['search', 'pipeline_stage', 'min_score'])));
    }

    public function apiCandidateDetail(string $id): JsonResponse
    {
        try {
            $candidate = Candidate::findOrFail($id);
            return response()->json(['candidate' => $candidate]);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Not found'], 404);
        }
    }

    public function apiPatchCandidate(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'pipeline_stage' => 'sometimes|string|in:new,screening,interview,offer,hired,rejected',
            'pipeline_notes' => 'sometimes|nullable|string|max:2000',
            'score'          => 'sometimes|numeric|min:0|max:100',
        ]);

        try {
            $candidate = Candidate::findOrFail($id);

            if (isset($validated['pipeline_stage'])) {
                $validated['stage_updated_at'] = now();
            }

            $candidate->update($validated);

            return response()->json(['success' => true, 'candidate' => $candidate->fresh()]);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Not found'], 404);
        }
    }

    /**
     * Resume intake API: Accepts candidate application, parses CV, scores, updates pipeline, notifies via Telegram.
     */
    public function apiCandidateApply(Request $request): JsonResponse
    {
        $request->validate([
            'cv_text' => 'required|string',
            'candidate_name' => 'nullable|string',
            'source' => 'nullable|string',
            'job_id' => 'required|uuid|exists:job_postings,id',
        ]);

        $args = [
            'cv_text' => $request->input('cv_text'),
            'candidate_name' => $request->input('candidate_name'),
            'source' => $request->input('source', 'direct'),
            'job_id' => $request->input('job_id'),
        ];

        // 1. Parse CV and create candidate
        $agent = app(\App\Agents\HiringAgent::class);
        $parseResult = json_decode($agent->toolParseCV($args), true);
        if (!($parseResult['success'] ?? false)) {
            return response()->json(['error' => $parseResult['error'] ?? 'Failed to parse CV'], 422);
        }
        $candidateId = $parseResult['data']['candidate_id'] ?? null;
        if (!$candidateId) {
            return response()->json(['error' => 'Candidate creation failed'], 500);
        }

        // 2. Score candidate
        $scoreResult = json_decode($agent->toolScoreCandidate([
            'candidate_id' => $candidateId,
            'job_id' => $args['job_id'],
        ]), true);
        if (!($scoreResult['success'] ?? false)) {
            return response()->json(['error' => $scoreResult['error'] ?? 'Failed to score candidate'], 500);
        }

        // 3. Update pipeline stage to 'screening'
        $agent->toolUpdatePipeline([
            'candidate_id' => $candidateId,
            'stage' => 'screening',
            'notes' => 'Auto-screened on application',
        ]);

        // 4. Notify via Telegram (if enabled)
        // Was sendMessage([...]) — an array where sendMessage(int $chatId, string
        // $text) expects an int, a guaranteed TypeError silently swallowed by
        // this catch. Candidate-application alerts never reached the owner.
        try {
            $jobPosting = \App\Models\JobPosting::find($args['job_id']);
            $business   = $jobPosting?->business_id ? \App\Models\Business::find($jobPosting->business_id) : null;
            $allowed    = (array) ($business?->settings['telegram_allowed_chat_ids'] ?? []);

            if ($business && ! empty($allowed)) {
                $tenantBot = $agent->telegram->forBusiness($business, app(\App\Services\ApiCredentialService::class));
                $text      = "New candidate applied: " . ($parseResult['data']['name'] ?? 'Unknown');
                foreach ($allowed as $chatId) {
                    $tenantBot->sendMessage((int) $chatId, $text);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('apiCandidateApply: failed to notify Telegram', ['error' => $e->getMessage()]);
        }

        return response()->json(['success' => true, 'candidate_id' => $candidateId]);
    }

    // ── API: Content ──────────────────────────────────────────────────

    public function apiContent(Request $request): JsonResponse
    {
        $items = $this->stats->getContent($request->only(['type', 'status', 'search']));
        return response()->json($items);
    }

    public function apiContentDetail(string $id): JsonResponse
    {
        try {
            $item = ContentItem::findOrFail($id);
            return response()->json(['item' => $item]);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Not found'], 404);
        }
    }

    // ── API: System Events ────────────────────────────────────────────

    public function apiSystemEvents(Request $request): JsonResponse
    {
        $events = $this->stats->getSystemEvents($request->only(['level']));
        return response()->json($events);
    }

    // ── API: Audit timeline (SystemEvent + DecisionRecord merged) ──────

    public function apiAuditTimeline(Request $request): JsonResponse
    {
        $timeline = $this->stats->getAuditTimeline($request->only(['kind', 'severity']));
        return response()->json($timeline);
    }

    // ── API: AI Costs ─────────────────────────────────────────────────

    public function apiAiCosts(Request $request): JsonResponse
    {
        $days = (int) $request->query('days', 7);
        return response()->json($this->stats->getAiCosts($days));
    }

    /** Provider health for the System page — cached 5 min inside the service. */
    public function apiKeysDoctor(Request $request, \App\Services\ProviderDoctorService $doctor): JsonResponse
    {
        $rows = $doctor->run(fresh: $request->boolean('fresh'));

        return response()->json([
            'providers'   => $rows,
            'required_ok' => $doctor->allRequiredOk($rows),
        ]);
    }

    // ── API: Pipeline ─────────────────────────────────────────────────

    public function apiPipeline(): JsonResponse
    {
        // Fail fast if schema is not fully migrated — prevents silent degradation
        if (! Schema::hasColumn('agent_steps', 'agent_job_id')) {
            Log::critical('Schema mismatch: agent_job_id missing from agent_steps. Run: php artisan migrate');
            return response()->json([
                'error' => 'System not fully migrated. Please run: php artisan migrate',
            ], 500);
        }

        $agentDefs = config('agents.agents', []);

        // Recent steps across all agents (last 60)
        $recentSteps = AgentStep::latest()
            ->limit(60)
            ->get(['id', 'task_id', 'agent_job_id', 'agent_name', 'action', 'thought', 'status', 'tokens_used', 'latency_ms', 'knowledge_chunks_used', 'knowledge_scores', 'tool_success', 'tool_error', 'from_cache', 'created_at'])
            ->toArray();

        // Group steps by agent name
        $stepsByAgent = collect($recentSteps)->groupBy('agent_name');

        // Running job counts — check both legacy AgentTask and modern AgentJob
        $runningLegacy = AgentTask::where('status', 'running')->count();
        $runningModern = AgentJob::where('status', 'running')->count();
        $totalRunning  = $runningLegacy + $runningModern;

        // Per-agent running counts from modern system (agent_type matches config key)
        $runningPerAgent = AgentJob::where('status', 'running')
            ->selectRaw('agent_type, count(*) as cnt')
            ->groupBy('agent_type')
            ->pluck('cnt', 'agent_type');

        // Count knowledge entries per agent.
        // Agents store knowledge under their own name as category (e.g. 'content', 'marketing').
        // AgentSkillsSeeder also stores entries under 'agent-skills' with title "Agent Skills: {Name}".
        // We count both to give an accurate picture of what knowledge exists for each agent.
        $knowledgeCounts = KnowledgeBase::selectRaw('category, count(*) as cnt')
            ->groupBy('category')
            ->pluck('cnt', 'category');

        // Count agent-skills entries per agent name (title contains agent name, case-insensitive)
        $agentNames    = array_keys($agentDefs);
        $skillCounts   = [];
        if (! empty($agentNames) && KnowledgeBase::where('category', 'agent-skills')->exists()) {
            foreach ($agentNames as $agentName) {
                $skillCounts[$agentName] = KnowledgeBase::where('category', 'agent-skills')
                    ->whereRaw('lower(title) like ?', ['%' . strtolower($agentName) . '%'])
                    ->count();
            }
        }

        $totalKnowledge = KnowledgeBase::count();

        $agents = [];
        foreach ($agentDefs as $name => $def) {
            $promptKey    = 'AGENT_' . strtoupper($name) . '_PROMPT';
            $customPrompt = $this->credentials->retrieve($promptKey);
            $agents[]     = [
                'name'            => $name,
                'provider'        => $def['provider'] ?? 'openai',
                'model'           => $def['model'] ?? 'gpt-4o',
                'queue'           => $def['queue'] ?? $name,
                'max_steps'       => $def['max_steps'] ?? 15,
                'tools'           => $def['tools'] ?? [],
                'system_prompt'   => $customPrompt ?? ($def['system_prompt'] ?? ''),
                'knowledge_count' => (int) ($knowledgeCounts[$name] ?? 0) + (int) ($skillCounts[strtolower($name)] ?? 0),
                'recent_steps'    => $stepsByAgent->get($name, collect())->take(5)->values()->toArray(),
                'active_jobs'     => (int) ($runningPerAgent[$name] ?? 0),
            ];
        }

        return response()->json([
            'agents'            => $agents,
            'total_running'     => $totalRunning,
            'total_steps_today' => AgentStep::whereDate('created_at', today())->count(),
            'total_knowledge'   => $totalKnowledge,
        ]);
    }

    // ── API: Campaign Detail ──────────────────────────────────────────

    public function campaignDetail(string $id)
    {
        return view('campaign-detail', ['campaignId' => $id]);
    }

    public function apiCampaignDetail(string $id): JsonResponse
    {
        $campaign = Campaign::findOrFail($id);

        $jobs = AgentJob::where('campaign_id', $id)
            ->latest()
            ->get(['id', 'agent_type', 'ai_provider', 'instruction', 'status', 'steps_taken', 'total_tokens', 'created_at', 'completed_at']);

        $outputs = GeneratedOutput::query()
            ->join('agent_jobs', 'generated_outputs.agent_job_id', '=', 'agent_jobs.id')
            ->where('agent_jobs.campaign_id', $id)
            ->orderByDesc('generated_outputs.created_at')
            ->limit(20)
            ->get(['generated_outputs.id', 'generated_outputs.type', 'generated_outputs.version',
                   'generated_outputs.is_winner', 'generated_outputs.metadata', 'generated_outputs.created_at',
                   'generated_outputs.agent_job_id']);

        // Drafts created by accept() — lets the detail page link straight
        // through to the approval inbox once a concept has been actioned.
        $calendarEntries = ContentCalendar::where('campaign_id', $id)
            ->latest()
            ->limit(20)
            ->get(['id', 'title', 'platform', 'status', 'moderation_status', 'created_at']);

        return response()->json([
            'campaign_id'      => $id,
            'campaign'         => $campaign,
            'jobs'             => $jobs,
            'outputs'          => $outputs,
            'best_assets'      => $this->campaignContext->getBestPerformingAssets($id),
            'context'          => $this->campaignContext->getCampaignContext($id),
            'calendar_entries' => $calendarEntries,
        ]);
    }

    // ── API: Knowledge ────────────────────────────────────────────────

    public function apiKnowledge(Request $request): JsonResponse
    {
        $query = KnowledgeBase::whereNull('parent_id') // top-level entries only
            ->select(['id', 'title', 'category', 'tags', 'chunk_index', 'access_count', 'last_accessed_at', 'created_at']);

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', "%{$search}%")
                  ->orWhere('content', 'ilike', "%{$search}%");
            });
        }

        if ($category = $request->query('category')) {
            $query->where('category', $category);
        }

        $paginated = $query->latest()->paginate(20);

        // Stats
        $totalEntries = KnowledgeBase::whereNull('parent_id')->count();
        $totalChunks  = KnowledgeBase::whereNotNull('parent_id')->count() + $totalEntries;
        $categories   = KnowledgeBase::whereNull('parent_id')
            ->distinct('category')
            ->pluck('category')
            ->filter()
            ->values();

        // Agent skill cards — one per agent type from config
        $agentSkillCards = collect(config('agent_skills.agents', []))
            ->map(fn ($def, $name) => [
                'agent'       => $name,
                'skill_count' => KnowledgeBase::where('category', 'agent-skills')
                    ->whereRaw('lower(title) like ?', ['%' . strtolower($name) . '%'])
                    ->whereNull('deleted_at')
                    ->count(),
                'tools'       => array_keys($def['skills'] ?? []),
                'mcp_tools'   => $def['mcp_tools'] ?? [],
            ])->values();

        // Category breakdown (top-level entries only, no soft-deleted)
        $categoryBreakdown = KnowledgeBase::whereNull('parent_id')
            ->whereNull('deleted_at')
            ->selectRaw('category, count(*) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        return response()->json([
            'data'              => $paginated->items(),
            'total'             => $paginated->total(),
            'per_page'          => $paginated->perPage(),
            'current_page'      => $paginated->currentPage(),
            'last_page'         => $paginated->lastPage(),
            'stats'             => [
                'total_entries' => $totalEntries,
                'total_chunks'  => $totalChunks,
                'categories'    => $categories,
            ],
            'agent_skill_cards' => $agentSkillCards,
            'category_breakdown'=> $categoryBreakdown,
            'meta'              => ['database_available' => true],
        ]);
    }

    public function apiKnowledgeCreate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title'    => 'required|string|max:255',
            'content'  => 'required|string',
            'category' => 'nullable|string|max:100',
            'tags'     => 'nullable|array',
        ]);

        try {
            $vectorStore = app(VectorStoreService::class);
            $id = $vectorStore->store(
                title:      $validated['title'],
                content:    $validated['content'],
                tags:       $validated['tags'] ?? [],
                category:   $validated['category'] ?? 'general',
                businessId: \Illuminate\Support\Facades\Auth::user()->business_id,
            );
            return response()->json(['id' => $id, 'message' => 'Knowledge stored successfully.'], 201);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Failed to store knowledge: ' . $e->getMessage()], 500);
        }
    }

    public function apiKnowledgeGitHub(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'repo_url'     => 'required|string|url',
            'category'     => 'nullable|string|max:100',
            'github_token' => 'nullable|string|max:255',
            'branch'       => 'nullable|string|max:100',
        ]);

        // Ensure it's a GitHub URL
        if (! str_contains($validated['repo_url'], 'github.com')) {
            return response()->json(['error' => 'Only GitHub repository URLs are supported.'], 422);
        }

        $token = ! empty($validated['github_token'])
            ? $validated['github_token']
            : $this->credentials->retrieve('GITHUB_TOKEN');

        IngestGitHubRepo::dispatch(
            repoUrl:      $validated['repo_url'],
            category:     $validated['category'] ?? 'general',
            extensions:   ['md', 'txt', 'php', 'js', 'ts', 'py', 'json', 'yaml', 'yml'],
            githubToken:  $token,
            branch:       $validated['branch'] ?? 'main',
            businessId:   \Illuminate\Support\Facades\Auth::user()->business_id,
        )->onQueue('low');

        return response()->json([
            'dispatched' => true,
            'message'    => 'Import queued. Files will appear in the knowledge base shortly.',
            'repo'       => $validated['repo_url'],
        ]);
    }

    public function apiKnowledgeImportStatus(Request $request): JsonResponse
    {
        $repoUrl = $request->query('repo_url', '');
        if (empty($repoUrl)) {
            return response()->json(['error' => 'repo_url required'], 422);
        }
        // Normalize before hashing — must match IngestGitHubRepo::normalizeRepoUrl()
        $repoUrl  = strtolower(rtrim(preg_replace('#\.git$#', '', trim($repoUrl)), '/'));
        $cacheKey = 'github-import:' . md5($repoUrl);
        $status   = Cache::get($cacheKey);
        if (! $status) {
            return response()->json(['status' => 'not_found']);
        }
        return response()->json($status);
    }

    public function apiKnowledgeDelete(string $id): JsonResponse
    {
        // Delete the entry and all its chunks
        $deleted = KnowledgeBase::where('id', $id)
            ->orWhere('parent_id', $id)
            ->delete();

        return response()->json(['deleted' => $deleted > 0]);
    }

    // ── API: Agent Prompt Override ────────────────────────────────────

    // ── API: Test Connection ──────────────────────────────────────────

    public function testConnection(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'provider' => 'required|string|max:100',
        ]);

        $provider = $validated['provider'];
        $start    = (int) round(microtime(true) * 1000);

        try {
            switch ($provider) {
                case 'openai':
                    $key = $this->credentials->retrieve('OPENAI_API_KEY') ?? '';
                    if (empty($key) || str_contains($key, 'CHANGE_ME')) {
                        throw new \RuntimeException('OpenAI API key is not configured.');
                    }
                    $response = Http::withToken($key)
                        ->timeout(10)
                        ->get('https://api.openai.com/v1/models');
                    if ($response->failed()) {
                        throw new \RuntimeException('OpenAI responded with HTTP ' . $response->status() . ': ' . ($response->json('error.message') ?? 'Unknown error'));
                    }
                    $modelCount = count($response->json('data') ?? []);
                    $message = "Connected. {$modelCount} models available.";
                    break;

                case 'anthropic':
                    $key = $this->credentials->retrieve('ANTHROPIC_API_KEY') ?? '';
                    if (empty($key) || str_contains($key, 'CHANGE_ME')) {
                        throw new \RuntimeException('Anthropic API key is not configured.');
                    }
                    $response = Http::withHeaders([
                        'x-api-key'         => $key,
                        'anthropic-version' => '2023-06-01',
                        'content-type'      => 'application/json',
                    ])->timeout(10)->post('https://api.anthropic.com/v1/messages/count_tokens', [
                        'model'    => 'claude-haiku-4-5-20251001',
                        'messages' => [['role' => 'user', 'content' => 'ping']],
                    ]);
                    if ($response->failed()) {
                        throw new \RuntimeException('Anthropic responded with HTTP ' . $response->status() . ': ' . ($response->json('error.message') ?? 'Unknown error'));
                    }
                    $tokens = $response->json('input_tokens') ?? '?';
                    $message = "Connected. Token count: {$tokens}.";
                    break;

                case 'gemini':
                    $key = $this->credentials->retrieve('GEMINI_API_KEY') ?? '';
                    if (empty($key) || str_contains($key, 'CHANGE_ME')) {
                        throw new \RuntimeException('Gemini API key is not configured.');
                    }
                    $response = Http::timeout(10)
                        ->get("https://generativelanguage.googleapis.com/v1beta/models?key={$key}");
                    if ($response->failed()) {
                        throw new \RuntimeException('Gemini responded with HTTP ' . $response->status() . ': ' . ($response->json('error.message') ?? 'Unknown error'));
                    }
                    $modelCount = count($response->json('models') ?? []);
                    $message = "Connected. {$modelCount} models available.";
                    break;

                case 'omnivoice':
                    // Local, self-hosted, no API key — cheap GET /health probe.
                    $baseUrl = rtrim((string) config('media.omnivoice.base_url', 'http://127.0.0.1:3900'), '/');
                    $response = Http::timeout(10)->get($baseUrl . '/health');
                    if ($response->failed() || $response->json('status') !== 'ok') {
                        throw new \RuntimeException('OmniVoice responded with HTTP ' . $response->status() . ' — container may not be running.');
                    }
                    $message = 'Connected. Version: ' . ($response->json('version') ?? 'unknown') . '.';
                    break;

                case 'telegram':
                    $token = $this->credentials->retrieve('TELEGRAM_BOT_TOKEN') ?? '';
                    if (empty($token) || str_contains($token, 'CHANGE_ME')) {
                        throw new \RuntimeException('Telegram bot token is not configured.');
                    }
                    $response = Http::timeout(10)
                        ->get("https://api.telegram.org/bot{$token}/getMe");
                    if ($response->failed()) {
                        throw new \RuntimeException('Telegram responded with HTTP ' . $response->status());
                    }
                    if (! ($response->json('ok') ?? false)) {
                        throw new \RuntimeException('Telegram error: ' . ($response->json('description') ?? 'Unknown'));
                    }
                    $botName = $response->json('result.username') ?? 'unknown';
                    $message = "Connected. Bot: @{$botName}.";
                    break;

                default:
                    // Custom platform (Grok, Ollama, any OpenAI-compatible).
                    $platform = CustomAiPlatform::where('name', $provider)->where('is_active', true)->first();
                    if (! $platform) {
                        throw new \RuntimeException("Unknown provider: {$provider}. Register it under Custom Platforms first.");
                    }
                    // Same fallback chain as AIRouter — auth-scoped → platform-wide.
                    $apiKey = $this->credentials->retrieve($platform->api_key_env)
                        ?? $this->credentials->retrieveAnyStored($platform->api_key_env)
                        ?? '';
                    if (empty($apiKey)) {
                        throw new \RuntimeException("API key for {$platform->name} is not configured.");
                    }
                    $headers = ['Content-Type' => 'application/json'];
                    if ($platform->auth_type === 'x-api-key') {
                        $headers[$platform->auth_header ?: 'X-API-Key'] = $apiKey;
                    } else {
                        $headers['Authorization'] = "Bearer {$apiKey}";
                    }
                    $resp = Http::withHeaders($headers)->timeout(10)->post(
                        rtrim($platform->api_base_url, '/') . '/chat/completions',
                        ['model' => $platform->default_model, 'messages' => [['role' => 'user', 'content' => 'ping']], 'max_tokens' => 5]
                    );
                    if ($resp->failed()) {
                        throw new \RuntimeException("{$platform->name} responded HTTP {$resp->status()}");
                    }
                    if (empty($resp->json('choices.0.message.content'))) {
                        throw new \RuntimeException("{$platform->name} returned unexpected response shape");
                    }
                    $message = "Connected to {$platform->name}.";
                    break;
            }

            $latencyMs = (int) round(microtime(true) * 1000) - $start;

            return response()->json([
                'success'    => true,
                'provider'   => $provider,
                'message'    => $message,
                'latency_ms' => $latencyMs,
            ]);

        } catch (\Throwable $e) {
            $latencyMs = (int) round(microtime(true) * 1000) - $start;

            return response()->json([
                'success'    => false,
                'provider'   => $provider,
                'message'    => $e->getMessage(),
                'latency_ms' => $latencyMs,
            ], 422);
        }
    }

    // ── API: Agent Prompt Override ────────────────────────────────────

    public function apiUpdatePrompt(Request $request, string $name): JsonResponse
    {
        $agents = array_keys(config('agents.agents', []));
        if (! in_array($name, $agents)) {
            return response()->json(['error' => 'Unknown agent: ' . $name], 404);
        }

        $validated = $request->validate(['prompt' => 'required|string|min:10|max:5000']);

        $promptKey = 'AGENT_' . strtoupper($name) . '_PROMPT';
        $this->credentials->store($name, $promptKey, $validated['prompt']);

        return response()->json(['saved' => true, 'agent' => $name]);
    }

    // ── API: Save Platform Config ─────────────────────────────────────

    public function savePlatform(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'provider' => 'required|string|max:100',
            'api_key'  => 'required|string|min:10',
            'model'    => 'nullable|string|max:100',
        ]);

        $provider = $validated['provider'];

        $envKey = match($provider) {
            'anthropic'  => 'ANTHROPIC_API_KEY',
            'gemini'     => 'GEMINI_API_KEY',
            'openai'     => 'OPENAI_API_KEY',
            default      => CustomAiPlatform::where('name', $provider)->value('api_key_env'),
        };

        // Safety: never silently fall back to OPENAI_API_KEY for an unknown
        // provider — that previously caused Grok keys to overwrite OpenAI ones.
        if (empty($envKey)) {
            return response()->json([
                'error' => "Unknown provider \"{$provider}\". Register it under Custom Platforms first (or pick one of the built-in providers).",
            ], 422);
        }

        $this->credentials->store($provider, $envKey, $validated['api_key']);

        if (! empty($validated['model'])) {
            $modelKey = match($provider) {
                'anthropic' => 'ANTHROPIC_DEFAULT_MODEL',
                'gemini'    => 'GEMINI_DEFAULT_MODEL',
                default     => 'OPENAI_DEFAULT_MODEL',
            };
            $this->credentials->store($provider, $modelKey, $validated['model']);
        }

        return response()->json(['saved' => true, 'provider' => $provider]);
    }

    // ── API: Custom AI Platforms ──────────────────────────────────────

    public function apiCustomPlatforms(): JsonResponse
    {
        $platforms = CustomAiPlatform::orderBy('name')->get()->map(fn ($p) => [
            'id'           => $p->id,
            'name'         => $p->name,
            'website_url'  => $p->website_url,
            'api_base_url' => $p->api_base_url,
            'default_model' => $p->default_model,
            'api_key_env'  => $p->api_key_env,
            'auth_type'    => $p->auth_type,
            'is_active'    => $p->is_active,
            'configured'   => ! empty($this->credentials->retrieve($p->api_key_env)),
        ]);

        return response()->json(['data' => $platforms]);
    }

    public function apiCustomPlatformCreate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name'          => 'required|string|max:80|unique:custom_ai_platforms,name',
            'website_url'   => 'nullable|url|max:255',
            'api_base_url'  => 'required|url|max:255',
            'default_model' => 'required|string|max:100',
            'api_key'       => 'required|string|min:8|max:500',
            'auth_type'     => 'required|in:bearer,x-api-key',
            'auth_header'   => 'nullable|string|max:100',
        ]);

        // Derive the internal env-key pointer from the platform name — the user
        // pastes the actual API key (fixes the Groq bug: the form used to demand
        // an ENV VAR NAME while inviting a pasted key, so real keys never got
        // stored anywhere the app could read them back from).
        $envKey = 'CUSTOM_' . Str::upper(Str::slug($validated['name'], '_')) . '_API_KEY';

        if (CustomAiPlatform::where('api_key_env', $envKey)->exists()) {
            return response()->json([
                'error' => "A platform already uses the internal key \"{$envKey}\" (derived from this name). Choose a more distinct platform name.",
            ], 422);
        }

        $platform = CustomAiPlatform::create([
            'name'          => $validated['name'],
            'website_url'   => $validated['website_url'] ?? null,
            'api_base_url'  => $validated['api_base_url'],
            'default_model' => $validated['default_model'],
            'api_key_env'   => $envKey,
            'auth_type'     => $validated['auth_type'],
            'auth_header'   => $validated['auth_header'] ?? null,
        ]);

        // Platform-level (business_id null) — matches AIRouter/CustomAiPlatform's
        // fallback chain, and marks the credential valid immediately.
        $this->credentials->store($platform->name, $envKey, $validated['api_key'], null);

        IngestAiPlatformCapabilities::dispatch($platform->id);

        return response()->json(['created' => true, 'id' => $platform->id], 201);
    }

    public function apiCustomPlatformDelete(string $id): JsonResponse
    {
        $platform = CustomAiPlatform::findOrFail($id);
        $platform->delete();

        return response()->json(['deleted' => true]);
    }

    // ─── MCP Servers ─────────────────────────────────────────────────────────

    public function apiMcpServers(): JsonResponse
    {
        // Own servers + platform-wide ones (business_id IS NULL, e.g. the
        // OmniVoice server media:register-mcp installs) — never another
        // tenant's. See McpServer's docblock for why this is filtered here
        // rather than via a global scope.
        $businessId = \Illuminate\Support\Facades\Auth::user()->business_id;

        $servers = McpServer::where(function ($q) use ($businessId) {
            $q->whereNull('business_id');
            if ($businessId) {
                $q->orWhere('business_id', $businessId);
            }
        })->orderBy('name')->get();

        return response()->json($servers);
    }

    public function apiMcpServerCreate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name'      => 'required|string|max:100',
            'transport' => 'required|in:stdio,sse,http',
            'command'   => 'nullable|string|max:500',
            'url'       => 'nullable|url|max:500',
            'args'      => 'nullable|array',
            'env_vars'  => 'nullable|array',
        ]);

        // A server created from a tenant's own dashboard is theirs alone —
        // platform-wide (business_id null) servers are operator-provisioned
        // only (e.g. media:register-mcp), never created through this endpoint.
        $validated['business_id'] = \Illuminate\Support\Facades\Auth::user()->business_id;

        $server = McpServer::create($validated);
        IngestMcpServerCapabilities::dispatch($server->id);

        return response()->json(['created' => true, 'id' => $server->id], 201);
    }

    public function apiMcpServerDelete(string $id): JsonResponse
    {
        // Only a server this tenant owns — never a platform-wide (null) one,
        // never another tenant's.
        $businessId = \Illuminate\Support\Facades\Auth::user()->business_id;

        McpServer::where('id', $id)->where('business_id', $businessId)->firstOrFail()->delete();

        return response()->json(['deleted' => true]);
    }

    // ─── Social Media — Page & OAuth ─────────────────────────────────────────

    public function social(): \Illuminate\View\View
    {
        return view('social');
    }

    /**
     * Push the current business's saved credentials into config('services.{platform}.*')
     * so the platform service classes (LinkedInService, InstagramService, etc.) — which
     * read from config — see the tenant-correct values during this request.
     *
     * Without this, the OAuth redirect controllers report "credentials not configured"
     * because the per-business credentials saved in api_credentials never reach config.
     */
    private function loadTenantCredentialsIntoConfig(string $platform): void
    {
        $businessId = \Illuminate\Support\Facades\Auth::user()?->business_id;
        if (! $businessId) {
            return;
        }

        $idEnvKey     = $platform === 'tiktok' ? 'SOCIAL_TIKTOK_CLIENT_KEY' : 'SOCIAL_' . strtoupper($platform) . '_CLIENT_ID';
        $secretEnvKey = 'SOCIAL_' . strtoupper($platform) . '_CLIENT_SECRET';

        $clientId     = $this->credentials->retrieve($idEnvKey, $businessId);
        $clientSecret = $this->credentials->retrieve($secretEnvKey, $businessId);

        if (! $clientId || ! $clientSecret) {
            return;
        }

        $idConfigKey = $platform === 'tiktok' ? 'services.tiktok.client_key' : "services.{$platform}.client_id";
        config([
            $idConfigKey                       => $clientId,
            "services.{$platform}.client_secret" => $clientSecret,
        ]);

        // Twitter has an extra bearer token
        if ($platform === 'twitter') {
            $bearer = $this->credentials->retrieve('SOCIAL_TWITTER_BEARER_TOKEN', $businessId);
            if ($bearer) {
                config(['services.twitter.bearer_token' => $bearer]);
            }
        }
    }

    public function socialInstagramRedirect(): \Illuminate\Http\RedirectResponse
    {
        $this->loadTenantCredentialsIntoConfig('instagram');
        $instagram = new InstagramService();

        if (! $instagram->isConfigured()) {
            return redirect('/dashboard/social')->with('error', 'Instagram API credentials are not configured. Set SOCIAL_INSTAGRAM_CLIENT_ID and SOCIAL_INSTAGRAM_CLIENT_SECRET in .env');
        }

        $data = $instagram->getAuthorizationUrl();
        session(['oauth_instagram_state' => $data['state']]);

        return redirect($data['url']);
    }

    public function socialInstagramCallback(Request $request): \Illuminate\Http\RedirectResponse
    {
        $this->loadTenantCredentialsIntoConfig('instagram');

        if ($request->has('error')) {
            return redirect('/dashboard/social')->with('error', 'Instagram authorization denied: ' . $request->get('error_description'));
        }

        if ($request->get('state') !== session('oauth_instagram_state')) {
            return redirect('/dashboard/social')->with('error', 'Instagram OAuth state mismatch — possible CSRF.');
        }
        session()->forget('oauth_instagram_state');

        $code      = $request->get('code');
        $instagram = new InstagramService();

        try {
            $tokenData = $instagram->exchangeCode($code);

            // Fetch user profile to get platform_user_id and handle
            $profile = \Illuminate\Support\Facades\Http::get('https://graph.instagram.com/me', [
                'fields'       => 'id,username',
                'access_token' => $tokenData['access_token'],
            ])->json();

            $account = SocialAccount::updateOrCreate(
                ['platform' => 'instagram', 'handle' => $profile['username'] ?? 'unknown'],
                [
                    'platform_user_id' => $profile['id'] ?? null,
                    'access_token'     => $tokenData['access_token'],
                    'token_expires_at' => isset($tokenData['expires_in']) ? now()->addSeconds($tokenData['expires_in']) : null,
                    'is_connected'     => true,
                    'last_error'       => null,
                    'last_synced_at'   => now(),
                ]
            );
            EvaluateSocialAccount::dispatch($account->id, 'instagram');
            TestSocialConnectionJob::dispatch($account);

            return redirect('/dashboard/social')->with('success', 'Instagram connected successfully');
        } catch (\Throwable $e) {
            Log::error('Instagram OAuth callback failed', ['error' => $e->getMessage()]);
            return redirect('/dashboard/social')->with('error', 'Failed to connect Instagram: ' . $e->getMessage());
        }
    }

    // ─── Social OAuth — Twitter ───────────────────────────────────────────────

    public function socialTwitterRedirect(Request $request): \Illuminate\Http\RedirectResponse
    {
        $this->loadTenantCredentialsIntoConfig('twitter');
        $svc = new TwitterService();
        if (! $svc->isConfigured()) {
            return redirect('/dashboard/social')->with('error', 'Twitter API credentials not configured. Save them in the Credentials tab first.');
        }
        $codeVerifier = bin2hex(random_bytes(32));
        $data = $svc->getAuthorizationUrl($codeVerifier);
        session(['oauth_twitter_verifier' => $data['code_verifier'], 'oauth_twitter_state' => $data['state']]);
        return redirect($data['url']);
    }

    public function socialTwitterCallback(Request $request): \Illuminate\Http\RedirectResponse
    {
        $this->loadTenantCredentialsIntoConfig('twitter');
        if ($request->has('error')) {
            return redirect('/dashboard/social')->with('error', 'Twitter authorization denied: ' . $request->get('error_description'));
        }
        if ($request->get('state') !== session('oauth_twitter_state')) {
            return redirect('/dashboard/social')->with('error', 'Twitter OAuth state mismatch — possible CSRF.');
        }
        $svc = new TwitterService();
        try {
            $tokenData    = $svc->exchangeCode($request->get('code'), session('oauth_twitter_verifier'));
            $profile      = \Illuminate\Support\Facades\Http::withToken($tokenData['access_token'])
                ->get('https://api.twitter.com/2/users/me', ['user.fields' => 'username'])->json();
            $userId       = $profile['data']['id']       ?? null;
            $username     = $profile['data']['username'] ?? 'unknown';
            $account = SocialAccount::updateOrCreate(
                ['platform' => 'twitter', 'handle' => $username],
                [
                    'platform_user_id' => $userId,
                    'access_token'     => $tokenData['access_token'],
                    'refresh_token'    => $tokenData['refresh_token'] ?? null,
                    'token_expires_at' => isset($tokenData['expires_in']) ? now()->addSeconds($tokenData['expires_in']) : null,
                    'is_connected'     => true,
                    'last_error'       => null,
                    'last_synced_at'   => now(),
                ]
            );
            EvaluateSocialAccount::dispatch($account->id, 'twitter');
            TestSocialConnectionJob::dispatch($account);
            session()->forget(['oauth_twitter_verifier', 'oauth_twitter_state']);
            return redirect('/dashboard/social')->with('success', 'Twitter / X connected successfully.');
        } catch (\Throwable $e) {
            Log::error('Twitter OAuth callback failed', ['error' => $e->getMessage()]);
            return redirect('/dashboard/social')->with('error', 'Failed to connect Twitter: ' . $e->getMessage());
        }
    }

    // ─── Social OAuth — LinkedIn ──────────────────────────────────────────────

    public function socialLinkedInRedirect(): \Illuminate\Http\RedirectResponse
    {
        $this->loadTenantCredentialsIntoConfig('linkedin');
        $svc = new LinkedInService();
        if (! $svc->isConfigured()) {
            return redirect('/dashboard/social')->with('error', 'LinkedIn API credentials not configured. Save them in the Credentials tab first.');
        }
        $data = $svc->getAuthorizationUrl();
        session(['oauth_linkedin_state' => $data['state']]);
        return redirect($data['url']);
    }

    public function socialLinkedInCallback(Request $request): \Illuminate\Http\RedirectResponse
    {
        $this->loadTenantCredentialsIntoConfig('linkedin');
        if ($request->has('error')) {
            return redirect('/dashboard/social')->with('error', 'LinkedIn authorization denied: ' . $request->get('error_description'));
        }
        if ($request->get('state') !== session('oauth_linkedin_state')) {
            return redirect('/dashboard/social')->with('error', 'LinkedIn OAuth state mismatch — possible CSRF.');
        }
        $svc = new LinkedInService();
        try {
            $tokenData = $svc->exchangeCode($request->get('code'));
            // OIDC userinfo endpoint — works with the modern openid+profile+email scopes.
            // Old /v2/me required deprecated r_liteprofile.
            $profile   = \Illuminate\Support\Facades\Http::withToken($tokenData['access_token'])
                ->get('https://api.linkedin.com/v2/userinfo')->json();
            $userId    = $profile['sub']  ?? null;  // OIDC subject = LinkedIn person URN suffix
            $name      = $profile['name'] ?? trim(($profile['given_name'] ?? '') . ' ' . ($profile['family_name'] ?? '')) ?: 'unknown';

            // Fetch organizations the user admins — store for org selection
            $orgsResponse = \Illuminate\Support\Facades\Http::withToken($tokenData['access_token'])
                ->withHeaders(['X-Restli-Protocol-Version' => '2.0.0'])
                ->get('https://api.linkedin.com/v2/organizationAcls', [
                    'q'    => 'roleAssignee',
                    'role' => 'ADMINISTRATOR',
                ]);

            $organizations = [];
            if ($orgsResponse->ok()) {
                foreach ($orgsResponse->json('elements', []) as $acl) {
                    $orgUrn = $acl['organization'] ?? null;
                    if (! $orgUrn) continue;

                    // Resolve a human-readable name. organizationAcls returns just the URN;
                    // hit /v2/organizations/{id} to get localizedName. Fail open to the URN.
                    $orgId   = (int) str_replace('urn:li:organization:', '', $orgUrn);
                    $orgName = $orgUrn;
                    if ($orgId > 0) {
                        $orgDetail = \Illuminate\Support\Facades\Http::withToken($tokenData['access_token'])
                            ->withHeaders(['X-Restli-Protocol-Version' => '2.0.0'])
                            ->timeout(8)
                            ->get("https://api.linkedin.com/v2/organizations/{$orgId}");
                        if ($orgDetail->ok()) {
                            $orgName = $orgDetail->json('localizedName') ?? $orgDetail->json('vanityName') ?? $orgUrn;
                        }
                    }

                    $organizations[] = ['urn' => $orgUrn, 'id' => $orgId, 'name' => $orgName];
                }
            }

            // Prefer the org whose name fuzzy-matches the business name (e.g.
            // "Aviva Healthcare" tenant → "Aviva Healthcare" LinkedIn page).
            // Fall back to first in list. Owner can switch via the picker.
            $business      = \Illuminate\Support\Facades\Auth::user()->business;
            $businessName  = mb_strtolower($business?->name ?? '');
            $defaultOrgUrn = null;
            foreach ($organizations as $org) {
                if ($businessName && stripos(mb_strtolower($org['name']), $businessName) !== false) {
                    $defaultOrgUrn = $org['urn'];
                    break;
                }
            }
            $defaultOrgUrn ??= $organizations[0]['urn'] ?? null;

            $account = SocialAccount::updateOrCreate(
                ['platform' => 'linkedin', 'handle' => $userId ?? $name],
                [
                    'platform_user_id' => $userId,
                    'display_name'     => $name,
                    'access_token'     => $tokenData['access_token'],
                    'refresh_token'    => $tokenData['refresh_token'] ?? null,
                    'token_expires_at' => isset($tokenData['expires_in']) ? now()->addSeconds($tokenData['expires_in']) : null,
                    'metadata'         => [
                        'organization_urn'  => $defaultOrgUrn,
                        'organizations'     => $organizations,
                    ],
                    'is_connected'     => true,
                    'last_error'       => null,
                    'last_synced_at'   => now(),
                ]
            );
            EvaluateSocialAccount::dispatch($account->id, 'linkedin');
            TestSocialConnectionJob::dispatch($account);
            session()->forget('oauth_linkedin_state');
            $orgMsg = $defaultOrgUrn ? ' (' . count($organizations) . ' organization(s) found)' : '';
            return redirect('/dashboard/social')->with('success', "LinkedIn connected successfully{$orgMsg}.");
        } catch (\Throwable $e) {
            Log::error('LinkedIn OAuth callback failed', ['error' => $e->getMessage()]);
            return redirect('/dashboard/social')->with('error', 'Failed to connect LinkedIn: ' . $e->getMessage());
        }
    }

    // ─── Social OAuth — Facebook ──────────────────────────────────────────────

    public function socialFacebookRedirect(): \Illuminate\Http\RedirectResponse
    {
        $this->loadTenantCredentialsIntoConfig('facebook');
        $svc = new FacebookService();
        if (! $svc->isConfigured()) {
            return redirect('/dashboard/social')->with('error', 'Facebook API credentials not configured. Save them in the Credentials tab first.');
        }
        $data = $svc->getAuthorizationUrl();
        session(['oauth_facebook_state' => $data['state']]);
        return redirect($data['url']);
    }

    public function socialFacebookCallback(Request $request): \Illuminate\Http\RedirectResponse
    {
        $this->loadTenantCredentialsIntoConfig('facebook');
        if ($request->has('error')) {
            return redirect('/dashboard/social')->with('error', 'Facebook authorization denied: ' . $request->get('error_description'));
        }
        $receivedState = (string) $request->get('state');
        $expectedState = (string) session('oauth_facebook_state');
        if ($receivedState !== $expectedState) {
            \Illuminate\Support\Facades\Log::warning('[FB OAuth] state mismatch', [
                'received_present' => $receivedState !== '',
                'expected_present' => $expectedState !== '',
                'received_len'     => strlen($receivedState),
                'expected_len'     => strlen($expectedState),
                'session_id'       => session()->getId(),
            ]);
            $hint = $expectedState === ''
                ? 'no stored state in this session — likely opened in a new tab or session expired'
                : ($receivedState === ''
                    ? 'Facebook returned no state parameter'
                    : 'states differ — likely a stale retry, click Connect once more from a single fresh tab');
            return redirect('/dashboard/social')->with('error', "Facebook OAuth state mismatch ({$hint}).");
        }
        $svc = new FacebookService();
        try {
            $tokenData   = $svc->exchangeCode($request->get('code'));
            $userToken   = $tokenData['user_access_token'];

            // Fetch ALL managed pages and create/update a SocialAccount per page
            $pagesResponse = \Illuminate\Support\Facades\Http::get(
                'https://graph.facebook.com/v19.0/me/accounts',
                ['access_token' => $userToken]
            );

            $pages     = $pagesResponse->ok() ? $pagesResponse->json('data', []) : [];
            $pageCount = 0;

            $igCount = 0;
            foreach ($pages as $page) {
                $pageId    = $page['id'];
                $pageName  = $page['name'] ?? 'Facebook Page';
                $pageToken = $page['access_token'] ?? $userToken;

                $fbAccount = SocialAccount::updateOrCreate(
                    ['platform' => 'facebook', 'handle' => $pageId],
                    [
                        'platform_user_id' => $pageId,
                        'display_name'     => $pageName,
                        'access_token'     => $pageToken,
                        'token_expires_at' => null, // page tokens don't expire
                        'metadata'         => [
                            'user_access_token' => $userToken,
                            'page_id'           => $pageId,
                            'page_name'         => $pageName,
                        ],
                        'is_connected'  => true,
                        'last_error'    => null,
                        'last_synced_at'=> now(),
                    ]
                );
                EvaluateSocialAccount::dispatch($fbAccount->id, 'facebook');
                TestSocialConnectionJob::dispatch($fbAccount);
                $pageCount++;

                // Auto-discover an Instagram Business account linked to this page.
                // IG Business accounts MUST be linked to an FB Page (Meta policy),
                // so this is how Postiz/Buffer/Hootsuite handle IG — no separate
                // IG OAuth flow needed. The page access token is used for posting.
                try {
                    $igLinkResp = \Illuminate\Support\Facades\Http::get(
                        "https://graph.facebook.com/v19.0/{$pageId}",
                        ['fields' => 'instagram_business_account', 'access_token' => $pageToken]
                    );
                    $igId = $igLinkResp->json('instagram_business_account.id');
                    if ($igId) {
                        $igInfo = \Illuminate\Support\Facades\Http::get(
                            "https://graph.facebook.com/v19.0/{$igId}",
                            ['fields' => 'username,name,profile_picture_url,followers_count', 'access_token' => $pageToken]
                        )->json();
                        $igHandle = $igInfo['username'] ?? $igId;
                        $igAccount = SocialAccount::updateOrCreate(
                            ['platform' => 'instagram', 'handle' => $igHandle],
                            [
                                'platform_user_id' => $igId,
                                'display_name'     => $igInfo['name'] ?? $igInfo['username'] ?? $igHandle,
                                'access_token'     => $pageToken, // page token grants IG access
                                'token_expires_at' => null,
                                'follower_count'   => (int) ($igInfo['followers_count'] ?? 0),
                                'metadata'         => [
                                    'ig_business_id'    => $igId,
                                    'linked_page_id'    => $pageId,
                                    'linked_page_name'  => $pageName,
                                    'profile_picture'   => $igInfo['profile_picture_url'] ?? null,
                                ],
                                'is_connected'  => true,
                                'last_error'    => null,
                                'last_synced_at'=> now(),
                            ]
                        );
                        EvaluateSocialAccount::dispatch($igAccount->id, 'instagram');
                        TestSocialConnectionJob::dispatch($igAccount);
                        $igCount++;
                    }
                } catch (\Throwable $e) {
                    Log::warning("[Instagram] auto-link failed for page {$pageId}: " . $e->getMessage());
                }
            }

            // Fallback: if no pages returned, store with the single page from exchangeCode
            if ($pageCount === 0) {
                $pageId   = $tokenData['page_id']   ?? 'page';
                $pageName = $tokenData['page_name'] ?? 'Facebook Page';
                $fbAccount = SocialAccount::updateOrCreate(
                    ['platform' => 'facebook', 'handle' => $pageId],
                    [
                        'platform_user_id' => $pageId,
                        'display_name'     => $pageName,
                        'access_token'     => $tokenData['page_access_token'],
                        'token_expires_at' => null,
                        'metadata'         => ['user_access_token' => $userToken, 'page_id' => $pageId, 'page_name' => $pageName],
                        'is_connected'     => true,
                        'last_error'       => null,
                        'last_synced_at'   => now(),
                    ]
                );
                EvaluateSocialAccount::dispatch($fbAccount->id, 'facebook');
                TestSocialConnectionJob::dispatch($fbAccount);
                $pageCount = 1;
            }

            session()->forget('oauth_facebook_state');
            $igSuffix = ($igCount ?? 0) > 0 ? " · {$igCount} Instagram account(s) auto-linked" : '';
            return redirect('/dashboard/social')->with('success', "Facebook connected: {$pageCount} page(s) linked{$igSuffix}.");
        } catch (\Throwable $e) {
            Log::error('Facebook OAuth callback failed', ['error' => $e->getMessage()]);
            return redirect('/dashboard/social')->with('error', 'Failed to connect Facebook: ' . $e->getMessage());
        }
    }

    // ─── Social OAuth — TikTok ────────────────────────────────────────────────

    public function socialTikTokRedirect(Request $request): \Illuminate\Http\RedirectResponse
    {
        $this->loadTenantCredentialsIntoConfig('tiktok');
        $svc = new TikTokService();
        if (! $svc->isConfigured()) {
            return redirect('/dashboard/social')->with('error', 'TikTok API credentials not configured. Save them in the Credentials tab first.');
        }
        $codeVerifier = bin2hex(random_bytes(32));
        $data = $svc->getAuthorizationUrl($codeVerifier);
        session(['oauth_tiktok_verifier' => $data['code_verifier'], 'oauth_tiktok_state' => $data['state']]);
        return redirect($data['url']);
    }

    public function socialTikTokCallback(Request $request): \Illuminate\Http\RedirectResponse
    {
        $this->loadTenantCredentialsIntoConfig('tiktok');
        if ($request->has('error')) {
            return redirect('/dashboard/social')->with('error', 'TikTok authorization denied: ' . $request->get('error_description', $request->get('error')));
        }
        if ($request->get('state') !== session('oauth_tiktok_state')) {
            return redirect('/dashboard/social')->with('error', 'TikTok OAuth state mismatch — possible CSRF.');
        }
        $svc = new TikTokService();
        try {
            $tokenData = $svc->exchangeCode($request->get('code'), session('oauth_tiktok_verifier'));
            $openId    = $tokenData['open_id'] ?? null;
            // Fetch creator info — v2 endpoint is GET on open.tiktokapis.com with
            // `fields` as a query parameter. The legacy open.tiktok.com host 404s.
            $profile   = \Illuminate\Support\Facades\Http::withToken($tokenData['access_token'])
                ->get('https://open.tiktokapis.com/v2/user/info/', ['fields' => 'open_id,display_name,avatar_url'])
                ->json('data.user', []);
            $handle    = $openId ?? 'tiktok_user';
            $account = SocialAccount::updateOrCreate(
                ['platform' => 'tiktok', 'handle' => $handle],
                [
                    'platform_user_id' => $openId,
                    'display_name'     => $profile['display_name'] ?? null,
                    'access_token'     => $tokenData['access_token'],
                    'refresh_token'    => $tokenData['refresh_token'] ?? null,
                    'token_expires_at' => isset($tokenData['expires_in']) ? now()->addSeconds($tokenData['expires_in']) : null,
                    'is_connected'     => true,
                    'last_error'       => null,
                    'last_synced_at'   => now(),
                ]
            );
            EvaluateSocialAccount::dispatch($account->id, 'tiktok');
            TestSocialConnectionJob::dispatch($account);
            session()->forget(['oauth_tiktok_verifier', 'oauth_tiktok_state']);
            return redirect('/dashboard/social')->with('success', 'TikTok connected successfully.');
        } catch (\Throwable $e) {
            Log::error('TikTok OAuth callback failed', ['error' => $e->getMessage()]);
            return redirect('/dashboard/social')->with('error', 'Failed to connect TikTok: ' . $e->getMessage());
        }
    }

    // ─── Social OAuth — YouTube ───────────────────────────────────────────────

    public function socialYouTubeRedirect(): \Illuminate\Http\RedirectResponse
    {
        $this->loadTenantCredentialsIntoConfig('youtube');
        $svc = new YouTubeService();
        if (! $svc->isConfigured()) {
            return redirect('/dashboard/social')->with('error', 'YouTube API credentials not configured. Save them in the Credentials tab first.');
        }
        $data = $svc->getAuthorizationUrl();
        session(['oauth_youtube_state' => $data['state']]);
        return redirect($data['url']);
    }

    public function socialYouTubeCallback(Request $request): \Illuminate\Http\RedirectResponse
    {
        $this->loadTenantCredentialsIntoConfig('youtube');
        if ($request->has('error')) {
            return redirect('/dashboard/social')->with('error', 'YouTube authorization denied: ' . $request->get('error'));
        }
        if ($request->get('state') !== session('oauth_youtube_state')) {
            return redirect('/dashboard/social')->with('error', 'YouTube OAuth state mismatch — possible CSRF.');
        }
        $svc = new YouTubeService();
        try {
            $tokenData = $svc->exchangeCode($request->get('code'));
            // Fetch channel info
            $channel   = \Illuminate\Support\Facades\Http::withToken($tokenData['access_token'])
                ->get('https://www.googleapis.com/youtube/v3/channels', ['part' => 'snippet', 'mine' => 'true'])
                ->json('items.0', []);
            $channelId    = $channel['id']                       ?? null;
            $channelTitle = $channel['snippet']['title']         ?? 'YouTube Channel';
            $handle       = $channel['snippet']['customUrl']     ?? $channelId ?? 'youtube';
            $account = SocialAccount::updateOrCreate(
                ['platform' => 'youtube', 'handle' => ltrim($handle, '@')],
                [
                    'platform_user_id' => $channelId,
                    'display_name'     => $channelTitle,
                    'access_token'     => $tokenData['access_token'],
                    'refresh_token'    => $tokenData['refresh_token'] ?? null,
                    'token_expires_at' => isset($tokenData['expires_in']) ? now()->addSeconds($tokenData['expires_in']) : null,
                    'is_connected'     => true,
                    'last_error'       => null,
                    'last_synced_at'   => now(),
                ]
            );
            EvaluateSocialAccount::dispatch($account->id, 'youtube');
            TestSocialConnectionJob::dispatch($account);
            session()->forget('oauth_youtube_state');
            return redirect('/dashboard/social')->with('success', "YouTube channel \"{$channelTitle}\" connected successfully.");
        } catch (\Throwable $e) {
            Log::error('YouTube OAuth callback failed', ['error' => $e->getMessage()]);
            return redirect('/dashboard/social')->with('error', 'Failed to connect YouTube: ' . $e->getMessage());
        }
    }

    // ─── Social Media — Content Calendar ─────────────────────────────────────

    public function apiContentCalendar(Request $request): JsonResponse
    {
        $query = ContentCalendar::withoutTrashed();

        if ($platform = $request->get('platform')) {
            $query->where('platform', $platform);
        }

        if ($status = $request->get('status')) {
            $query->where('status', $status);
        }

        // 'scope=all' / 'scope=inbox' bypasses the week filter so the user can
        // see every draft regardless of when it's scheduled. 'inbox' also limits
        // to entries that still need owner action (pending or scheduled).
        $scope = $request->get('scope');
        if ($scope === 'inbox') {
            $query->whereIn('moderation_status', ['pending', 'rejected'])
                  ->orWhere(function ($q) {
                      $q->whereIn('status', ['scheduled', 'draft'])
                        ->whereIn('moderation_status', ['pending', 'approved']);
                  });
        } elseif ($scope !== 'all' && $week = $request->get('week')) {
            try {
                $start = \Carbon\Carbon::parse($week)->startOfWeek();
                $end   = $start->copy()->endOfWeek();
                $query->whereBetween('scheduled_at', [$start, $end]);
            } catch (\Throwable) {}
        }

        $entries = $query->orderBy('scheduled_at')->paginate((int) $request->get('per_page', 50));

        return response()->json($entries);
    }

    public function apiCreateCalendarEntry(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title'             => 'required|string|max:255',
            'platform'          => 'required|in:tiktok,instagram,facebook,twitter,linkedin,youtube',
            'content_type'      => 'required|in:reel,story,post,thread,carousel,live,ad,video,short',
            'draft_content'     => 'nullable|string',
            'status'            => 'in:draft,scheduled,pending_approval',
            'moderation_status' => 'sometimes|in:pending,approved,rejected,auto_approved',
            'scheduled_at'      => 'nullable|date',
            'hashtags'          => 'nullable|array',
            'metadata'          => 'nullable|array',
            'enrich_with_ai'    => 'sometimes|boolean',
            // Optional uploaded video — overrides AI video generation. Max 50MB
            // matches TikTok's published-video limit. Common containers only.
            'video'             => 'nullable|file|mimetypes:video/mp4,video/quicktime,video/webm|max:51200',
        ]);

        // Handle uploaded video — store it and pre-populate metadata.video so the
        // enrich job skips AI generation for this entry.
        if ($request->hasFile('video')) {
            $file       = $request->file('video');
            $storageKey = 'uploads/videos/' . \Illuminate\Support\Str::uuid() . '.' . $file->getClientOriginalExtension();
            try {
                \Illuminate\Support\Facades\Storage::disk('minio')->put($storageKey, file_get_contents($file->getRealPath()));
            } catch (\Throwable) {
                \Illuminate\Support\Facades\Storage::put($storageKey, file_get_contents($file->getRealPath()));
            }
            $validated['metadata']            = (array) ($validated['metadata'] ?? []);
            $validated['metadata']['video']   = [
                'storage_key' => $storageKey,
                'source'      => 'manual_upload',
                'duration'    => null,
            ];
        }
        unset($validated['video']);

        // Interpret scheduled_at in the business's local timezone (Asia/Karachi
        // for Aviva). The HTML datetime-local input has no tz info — without
        // conversion the wall-clock time would be stored as UTC and posts would
        // fire 5 hours late for Pakistan tenants.
        if (! empty($validated['scheduled_at'])) {
            $business = \Illuminate\Support\Facades\Auth::user()?->business;
            $tz = (string) ($business?->settings['timezone'] ?? 'Asia/Karachi');
            try {
                $validated['scheduled_at'] = \Carbon\Carbon::parse($validated['scheduled_at'], $tz)
                    ->setTimezone('UTC');
            } catch (\Throwable) { /* keep as-is if parse fails */ }
        }

        // Default to 'pending' so the owner sees a TG approval card. The DB default
        // is 'auto_approved' (legacy), which silently bypasses review — that's the
        // opposite of what manual creation from the dashboard expects.
        $validated['moderation_status'] ??= 'pending';
        $enrich = (bool) ($validated['enrich_with_ai'] ?? false);
        unset($validated['enrich_with_ai']);

        // Validate platform/content_type combo
        $invalid = [
            'instagram' => ['thread', 'video'],
            'twitter'   => ['reel', 'story', 'carousel', 'video', 'short'],
            'linkedin'  => ['reel', 'story', 'video', 'short'],
            'facebook'  => ['thread', 'short'],
            'youtube'   => ['thread', 'story', 'live', 'ad'],
        ];

        if (isset($invalid[$validated['platform']]) && in_array($validated['content_type'], $invalid[$validated['platform']])) {
            return response()->json([
                'error' => "content_type '{$validated['content_type']}' is not supported on {$validated['platform']}",
            ], 422);
        }

        // Scheduling conflict check: only flag if a USEFUL post is in the window.
        // Don't block on failed posts, rejected drafts, or empty placeholders that
        // are still in the system (so old junk doesn't block fresh entries).
        if (! empty($validated['scheduled_at'])) {
            $time = \Carbon\Carbon::parse($validated['scheduled_at']);
            $conflict = ContentCalendar::where('platform', $validated['platform'])
                ->whereNotIn('status', ['failed', 'draft'])
                ->whereNotIn('moderation_status', ['rejected'])
                ->whereNotNull('draft_content')
                ->where('draft_content', '!=', '')
                ->whereBetween('scheduled_at', [$time->copy()->subMinutes(15), $time->copy()->addMinutes(15)])
                ->exists();
            if ($conflict) {
                return response()->json([
                    'error' => "Another {$validated['platform']} post is already scheduled within 15 minutes of this time. Move or delete it from the Inbox first.",
                ], 422);
            }
        }

        // When the user provides only a title (no draft body), the row is a
        // placeholder awaiting enrichment. Flag it so the empty-draft guard on
        // the model permits it — EnrichCalendarEntryJob (if requested) or a
        // later manual edit fills the caption from the title.
        if (trim((string) ($validated['draft_content'] ?? '')) === '') {
            $validated['metadata'] = array_merge((array) ($validated['metadata'] ?? []), [
                'pending_enrichment' => true,
            ]);
        }

        $entry = ContentCalendar::create($validated);

        // Optional: dispatch the content agent to enrich the draft with hashtags,
        // platform-specific copy refinement, and (if requested) image generation.
        // The agent updates the same calendar entry — owner gets the refined
        // version on their TG approval card.
        if ($enrich) {
            \App\Jobs\EnrichCalendarEntryJob::dispatch($entry->id);
        }

        return response()->json($entry, 201);
    }

    public function apiUpdateCalendarEntry(Request $request, string $id): JsonResponse
    {
        $entry     = ContentCalendar::findOrFail($id);
        // status/moderation_status are deliberately NOT accepted here (ADR-0002,
        // G2-1) — generic edit can no longer set publication state directly.
        // Approve/reject/publish are separate, named commands
        // (CalendarApprovalService, SocialPublisher) that own their own
        // transitions and guard the current state before changing it.
        $validated = $request->validate([
            'title'                => 'sometimes|string|max:255',
            'draft_content'        => 'nullable|string',
            'scheduled_at'         => 'nullable|date',
            'hashtags'             => 'nullable|array',
            'metadata'             => 'nullable|array',
        ]);

        // Same tz handling as create — datetime-local input is wall-clock in
        // the business's tz; convert to UTC before storing.
        if (! empty($validated['scheduled_at'])) {
            $business = \Illuminate\Support\Facades\Auth::user()?->business;
            $tz = (string) ($business?->settings['timezone'] ?? 'Asia/Karachi');
            try {
                $validated['scheduled_at'] = \Carbon\Carbon::parse($validated['scheduled_at'], $tz)
                    ->setTimezone('UTC');
            } catch (\Throwable) {}
        }

        // Scheduling conflict check on reschedule
        if (! empty($validated['scheduled_at'])) {
            $time = \Carbon\Carbon::parse($validated['scheduled_at']);
            $conflict = ContentCalendar::where('platform', $entry->platform)
                ->where('id', '!=', $entry->id)
                ->where('status', '!=', 'failed')
                ->whereBetween('scheduled_at', [$time->copy()->subMinutes(15), $time->copy()->addMinutes(15)])
                ->exists();
            if ($conflict) {
                return response()->json([
                    'error' => "Another {$entry->platform} post is already scheduled within 15 minutes of this time.",
                ], 422);
            }
        }

        // Editing content invalidates a prior approval (ADR-0002, G2-3) —
        // approving text and then silently swapping it before it ships is a
        // policy violation, not a convenience. Only a real content change
        // triggers this, not e.g. a metadata/hashtags-only edit.
        $contentChanged = array_key_exists('draft_content', $validated)
            && $validated['draft_content'] !== $entry->draft_content;

        if ($contentChanged && in_array($entry->moderation_status, ['approved', 'auto_approved'], true)) {
            app(\App\Services\Content\CalendarApprovalService::class)
                ->invalidateApproval($entry, 'draft_content edited after approval');
            $entry->refresh();
        }

        $entry->update($validated);

        return response()->json($entry->fresh());
    }

    public function apiDeleteCalendarEntry(string $id): JsonResponse
    {
        // Allow deleting soft-deleted entries (force-delete) so the user can
        // permanently clear out junk via the Inbox. Bypass BusinessScope just
        // for the lookup, then explicitly check tenancy to keep multi-tenant safe.
        $entry = ContentCalendar::withoutGlobalScopes()
            ->withTrashed()
            ->where('id', $id)
            ->firstOrFail();

        $userBusinessId = \Illuminate\Support\Facades\Auth::user()?->business_id;
        if ($userBusinessId && $entry->business_id && $entry->business_id !== $userBusinessId) {
            return response()->json(['error' => 'Not your entry'], 403);
        }

        if ($entry->trashed()) {
            $entry->forceDelete();
        } else {
            $entry->delete();
        }

        return response()->json(['deleted' => true]);
    }

    public function apiApproveCalendarEntry(string $id): JsonResponse
    {
        $entry = ContentCalendar::findOrFail($id);

        try {
            $entry = app(\App\Services\Content\CalendarApprovalService::class)->approve(
                entry:         $entry,
                operatorEmail: auth()->user()?->email ?? 'operator',
                via:           'dashboard',
            );
        } catch (\DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 409);
        }

        return response()->json(['approved' => true, 'entry' => $entry]);
    }

    /**
     * Fan one approved idea out into platform-native variants.
     *
     * Each variant is a fresh policy decision with its own approval — approving
     * a post for one platform is not approval to publish it everywhere.
     */
    public function apiFanOutCalendarEntry(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'platforms'   => 'required|array|min:1|max:5',
            'platforms.*' => 'required|string|in:tiktok,instagram,facebook,twitter,linkedin',
        ]);

        $entry = ContentCalendar::findOrFail($id);

        if (! in_array($entry->moderation_status, ['approved', 'auto_approved'], true)) {
            return response()->json(['error' => 'Only an approved idea can be fanned out.'], 422);
        }

        $result = app(\App\Services\Creative\CreativeSupplyChain::class)
            ->fanOut($entry, $validated['platforms']);

        return response()->json($result, 201);
    }

    public function apiRejectCalendarEntry(Request $request, string $id): JsonResponse
    {
        $entry = ContentCalendar::findOrFail($id);

        // A rejection is a decision too, and the more informative one: it is the
        // clearest signal the platform gets that output quality slipped.
        try {
            $entry = app(\App\Services\Content\CalendarApprovalService::class)->reject(
                entry:         $entry,
                reason:        $request->get('reason'),
                operatorEmail: auth()->user()?->email ?? 'operator',
                via:           'dashboard',
            );
        } catch (\DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 409);
        }

        return response()->json(['rejected' => true, 'entry' => $entry]);
    }

    /**
     * Manual "Publish now" from the dashboard. Delegates entirely to
     * SocialPublisher — this used to call SocialPlatformService directly,
     * which resolved the account with an unscoped `SocialAccount::connected()
     * ->forPlatform($p)->first()` (the exact cross-tenant bug SocialPublisher
     * exists to prevent), skipped the policy/autonomy gate and execution
     * receipt entirely, and fabricated random impressions/clicks/conversions
     * on a simulated publish while still recording it as a real success.
     * SocialPublisher is now genuinely the only path to a live post.
     */
    public function apiPublishCalendarEntry(string $id): JsonResponse
    {
        $entry = ContentCalendar::findOrFail($id);

        if (in_array($entry->status, ['published', 'simulated'], true)) {
            return response()->json(['error' => 'Already published'], 422);
        }

        // manual: true — an operator clicking this button must be able to
        // publish a fully-approved item even while SOCIAL_AUTO_POST_ENABLED
        // is off (that flag governs the scheduler's unattended behavior).
        $publication = app(\App\Services\Social\SocialPublisher::class)->publishEntry($entry, manual: true);
        $outcome     = $publication['outcome'];

        $succeeded = in_array($outcome, [
            \App\Services\Social\SocialPublisher::OUTCOME_PUBLISHED,
            \App\Services\Social\SocialPublisher::OUTCOME_SIMULATED,
            \App\Services\Social\SocialPublisher::OUTCOME_DUPLICATE,
        ], true);

        if (! $succeeded) {
            return response()->json([
                'error'   => $publication['reason'] ?? "Publish refused: {$outcome}",
                'outcome' => $outcome,
            ], 422);
        }

        return response()->json([
            'published' => true,
            'simulated' => $outcome === \App\Services\Social\SocialPublisher::OUTCOME_SIMULATED,
            'post_id'   => $publication['result']['post_id'] ?? $entry->fresh()->external_post_id,
            'entry'     => $entry->fresh(),
        ]);
    }

    // ─── Social Media — Hashtag Sets ─────────────────────────────────────────

    public function apiHashtagSets(Request $request): JsonResponse
    {
        $platform   = $request->get('platform');
        $businessId = \Illuminate\Support\Facades\Auth::user()->business_id;
        // HashtagSet is BusinessScope-guarded, so the query below is already
        // tenant-correct — but Cache::remember() doesn't know that. Without
        // business_id in the key, the first tenant to hit this endpoint after
        // an hour's TTL expiry would have their hashtag sets served to every
        // other tenant for the next hour.
        $cacheKey = "hashtag-sets:{$businessId}:" . ($platform ?? 'all');

        $sets = Cache::remember($cacheKey, 3600, function () use ($platform) {
            $query = HashtagSet::orderByDesc('usage_count');
            if ($platform) {
                $query->forPlatform($platform);
            }
            return $query->get();
        });

        return response()->json(['data' => $sets]);
    }

    public function apiCreateHashtagSet(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name'       => 'required|string|max:255',
            'platform'   => 'required|in:tiktok,instagram,facebook,twitter,linkedin,youtube',
            'niche'      => 'nullable|string|max:100',
            'tags'       => 'required|array|min:1',
            'tags.*'     => 'string',
            'reach_tier' => 'in:low,medium,high',
        ]);

        $set = HashtagSet::create($validated);

        // Bust cache (tenant-scoped — see apiHashtagSets())
        $businessId = \Illuminate\Support\Facades\Auth::user()->business_id;
        Cache::forget("hashtag-sets:{$businessId}:" . $validated['platform']);
        Cache::forget("hashtag-sets:{$businessId}:all");

        return response()->json($set, 201);
    }

    public function apiDeleteHashtagSet(string $id): JsonResponse
    {
        $set = HashtagSet::findOrFail($id);
        $platform   = $set->platform;
        $businessId = $set->business_id;
        $set->delete();

        Cache::forget("hashtag-sets:{$businessId}:" . $platform);
        Cache::forget("hashtag-sets:{$businessId}:all");

        return response()->json(['deleted' => true]);
    }

    // ─── Social Media — Social Accounts ──────────────────────────────────────

    public function apiSocialAccounts(): JsonResponse
    {
        $accounts = SocialAccount::orderBy('platform')
            ->get()
            ->makeVisible(['platform_user_id', 'token_expires_at', 'last_error', 'last_synced_at'])
            ->map(function ($a) {
                // Surface has_refresh_token (without leaking the token itself) so the UI
                // can suppress "token expires soon" warnings when transparent refresh
                // is available (YouTube/Google, X, LinkedIn — they all auto-renew when
                // a refresh_token is stored).
                $arr = $a->toArray();
                $arr['has_refresh_token'] = ! empty($a->refresh_token);
                return $arr;
            });

        return response()->json(['data' => $accounts]);
    }

    public function apiUpsertSocialAccount(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'platform'         => 'required|in:tiktok,instagram,facebook,twitter,linkedin,youtube',
            'handle'           => 'required|string|max:255',
            'display_name'     => 'nullable|string|max:255',
            'access_token'     => 'nullable|string',
            'follower_count'   => 'nullable|integer|min:0',
            'metadata'         => 'nullable|array',
        ]);

        $account = SocialAccount::updateOrCreate(
            ['platform' => $validated['platform'], 'handle' => $validated['handle']],
            array_merge($validated, [
                'is_connected' => ! empty($validated['access_token']),
            ])
        );

        return response()->json($account, 201);
    }

    public function apiPatchSocialAccount(Request $request, string $id): JsonResponse
    {
        $account   = SocialAccount::findOrFail($id);
        $validated = $request->validate(['metadata' => 'required|array']);

        // Merge into existing metadata so callers can update a single key
        $account->update(['metadata' => array_merge($account->metadata ?? [], $validated['metadata'])]);

        return response()->json($account->fresh());
    }

    public function apiDeleteSocialAccount(string $id): JsonResponse
    {
        $account = SocialAccount::findOrFail($id);
        $account->delete();

        return response()->json(['deleted' => true]);
    }

    // ─── Social Media — Analytics ─────────────────────────────────────────────

    public function apiTrendInsights(Request $request): JsonResponse
    {
        $platform = $request->get('platform', 'all');
        $cacheKey = "trend-insights:{$platform}";

        $insights = Cache::remember($cacheKey, 900, function () use ($platform) {
            $query = KnowledgeBase::whereNull('deleted_at')
                ->latest()
                ->limit(30);

            if ($platform !== 'all') {
                $query->where(function ($q) use ($platform) {
                    $q->where('content', 'ilike', "%{$platform}%")
                        ->orWhere('tags', 'ilike', "%{$platform}%");
                });
            }

            return $query->get(['id', 'title', 'category', 'tags', 'created_at'])
                ->map(fn ($k) => [
                    'type'       => 'analytical_insight',
                    'id'         => $k->id,
                    'title'      => $k->title,
                    'category'   => $k->category,
                    'age_days'   => $k->created_at->diffInDays(now()),
                    'confidence' => $k->created_at->diffInDays(now()) < 7 ? 'high'
                        : ($k->created_at->diffInDays(now()) < 30 ? 'medium' : 'low'),
                ]);
        });

        return response()->json([
            'platform'   => $platform,
            'insights'   => $insights,
            'cached_for' => '15 minutes',
            'note'       => 'Insights derived from knowledge base entries only.',
        ]);
    }

    public function apiSocialHealth(): JsonResponse
    {
        $connectedAccounts = SocialAccount::connected()->get(['platform', 'handle', 'token_expires_at', 'last_synced_at', 'last_error']);

        $scheduledThisWeek  = ContentCalendar::where('status', 'scheduled')
            ->whereBetween('scheduled_at', [now(), now()->addWeek()])
            ->count();

        $pendingApproval = ContentCalendar::where('moderation_status', 'pending')->count();

        $failedPosts = ContentCalendar::where('status', 'failed')
            ->where('updated_at', '>=', now()->subDay())
            ->count();

        $tokensExpiringSoon = $connectedAccounts->filter(fn ($a) => $a->token_expires_at && $a->token_expires_at->lt(now()->addHours(24)))->count();

        return response()->json([
            'connected_accounts'   => $connectedAccounts,
            'scheduled_this_week'  => $scheduledThisWeek,
            'pending_approval'     => $pendingApproval,
            'failed_last_24h'      => $failedPosts,
            'tokens_expiring_soon' => $tokensExpiringSoon,
            'auto_post_enabled'    => config('services.social.auto_post_enabled', false),
            'timestamp'            => now()->toIso8601String(),
        ]);
    }

    // ── API: Social Credentials (OAuth app credentials) ───────────────

    public function apiSocialCredentials(): JsonResponse
    {
        $platforms = [
            'instagram' => ['id_key' => 'SOCIAL_INSTAGRAM_CLIENT_ID', 'secret_key' => 'SOCIAL_INSTAGRAM_CLIENT_SECRET'],
            'twitter'   => ['id_key' => 'SOCIAL_TWITTER_CLIENT_ID',   'secret_key' => 'SOCIAL_TWITTER_CLIENT_SECRET'],
            'linkedin'  => ['id_key' => 'SOCIAL_LINKEDIN_CLIENT_ID',  'secret_key' => 'SOCIAL_LINKEDIN_CLIENT_SECRET'],
            'facebook'  => ['id_key' => 'SOCIAL_FACEBOOK_CLIENT_ID',  'secret_key' => 'SOCIAL_FACEBOOK_CLIENT_SECRET'],
            'tiktok'    => ['id_key' => 'SOCIAL_TIKTOK_CLIENT_KEY',   'secret_key' => 'SOCIAL_TIKTOK_CLIENT_SECRET'],
            'youtube'   => ['id_key' => 'SOCIAL_YOUTUBE_CLIENT_ID',   'secret_key' => 'SOCIAL_YOUTUBE_CLIENT_SECRET'],
        ];

        $callbackBase = config('app.url') . '/oauth';
        $setupGuides  = [
            'twitter'   => 'https://developer.twitter.com/en/portal/dashboard',
            'instagram' => 'https://developers.facebook.com/apps/',
            'facebook'  => 'https://developers.facebook.com/apps/',
            'linkedin'  => 'https://www.linkedin.com/developers/apps',
            'tiktok'    => 'https://developers.tiktok.com/',
            'youtube'   => 'https://console.cloud.google.com/',
        ];

        $businessId = \Illuminate\Support\Facades\Auth::user()->business_id;

        $result = [];
        foreach ($platforms as $platform => $keys) {
            $clientId     = $this->credentials->retrieve($keys['id_key']) ?? '';
            $clientSecret = $this->credentials->retrieve($keys['secret_key']) ?? '';
            $hasValue     = ! empty($clientId) && ! str_contains($clientId, 'CHANGE_ME')
                         && ! empty($clientSecret) && ! str_contains($clientSecret, 'CHANGE_ME');

            $source  = $this->credentials->source($keys['id_key']);
            $credRow = \App\Models\ApiCredential::forBusiness($source === 'business' ? $businessId : null)
                ->where('env_key', $keys['id_key'])
                ->first();

            // End-to-end status: only "live" when an actual OAuth-connected,
            // health-checked SocialAccount exists for THIS business.
            // verified credentials alone (without a connected account) =
            // 'awaiting_connect' (amber, not green) per the "no fake green" rule.
            $liveAccount = \App\Models\SocialAccount::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->where('platform', $platform)
                ->where('is_connected', true)
                ->where(function ($q) {
                    // connection_healthy is nullable; null = not tested yet (treat as OK
                    // until CheckAllSocialAccountHealth runs), false = explicitly bad.
                    $q->whereNull('connection_healthy')->orWhere('connection_healthy', true);
                })
                ->first();

            $status = match (true) {
                ! $hasValue                              => 'not_configured',
                $liveAccount !== null                    => 'live',                 // GREEN — end-to-end working
                $credRow?->is_valid && $credRow?->validated_at => 'awaiting_connect', // AMBER — creds OK, not connected
                $hasValue                                => 'saved',                // AMBER — creds saved, not verified
                default                                  => 'not_configured',
            };

            $result[] = [
                'platform'         => $platform,
                'client_id'        => $hasValue ? substr($clientId, 0, 8) . str_repeat('*', max(0, strlen($clientId) - 8)) : '',
                'client_secret'    => $hasValue ? str_repeat('*', 16) : '',
                'is_configured'    => $hasValue,
                'is_connected'     => $liveAccount !== null,
                'connected_handle' => $liveAccount?->handle,
                'status'           => $status,
                'source'           => $source,
                'validated_at'     => $credRow?->validated_at?->toIso8601String(),
                'last_test_error'  => null,
                'callback_url'     => "{$callbackBase}/{$platform}/callback",
                'setup_guide'      => $setupGuides[$platform] ?? '#',
            ];
        }

        return response()->json($result);
    }

    public function apiStoreSocialCredentials(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'platform'      => 'required|string|in:instagram,twitter,linkedin,facebook,tiktok,youtube',
            'client_id'     => 'required|string|min:4',
            'client_secret' => 'required|string|min:4',
            'bearer_token'  => 'nullable|string|min:4',
        ]);

        $platform = $validated['platform'];

        $idKey     = match ($platform) {
            'tiktok' => 'SOCIAL_TIKTOK_CLIENT_KEY',
            default  => 'SOCIAL_' . strtoupper($platform) . '_CLIENT_ID',
        };
        $secretKey = 'SOCIAL_' . strtoupper($platform) . '_CLIENT_SECRET';

        $this->credentials->store($platform, $idKey, $validated['client_id']);
        $this->credentials->store($platform, $secretKey, $validated['client_secret']);

        if (! empty($validated['bearer_token']) && $platform === 'twitter') {
            $this->credentials->store('twitter', 'SOCIAL_TWITTER_BEARER_TOKEN', $validated['bearer_token']);
        }

        // Push the freshly-saved values into config() for the rest of THIS request
        // (the OAuth redirect handlers read services.*.client_id from config).
        // Subsequent requests pick them up via SocialCredentialServiceProvider::boot().
        $configKeys = [
            'instagram' => ['client_id' => 'services.instagram.client_id', 'client_secret' => 'services.instagram.client_secret'],
            'twitter'   => ['client_id' => 'services.twitter.client_id',   'client_secret' => 'services.twitter.client_secret'],
            'linkedin'  => ['client_id' => 'services.linkedin.client_id',  'client_secret' => 'services.linkedin.client_secret'],
            'facebook'  => ['client_id' => 'services.facebook.client_id',  'client_secret' => 'services.facebook.client_secret'],
            'tiktok'    => ['client_id' => 'services.tiktok.client_key',   'client_secret' => 'services.tiktok.client_secret'],
            'youtube'   => ['client_id' => 'services.youtube.client_id',   'client_secret' => 'services.youtube.client_secret'],
        ][$platform] ?? null;
        if ($configKeys) {
            config([
                $configKeys['client_id']     => $validated['client_id'],
                $configKeys['client_secret'] => $validated['client_secret'],
            ]);
        }

        return $this->apiVerifySocialCredentials($request, $platform);
    }

    public function apiVerifySocialCredentials(Request $request, string $platform): JsonResponse
    {
        $clientId     = $this->credentials->retrieve(match ($platform) {
            'tiktok' => 'SOCIAL_TIKTOK_CLIENT_KEY',
            default  => 'SOCIAL_' . strtoupper($platform) . '_CLIENT_ID',
        });
        $clientSecret = $this->credentials->retrieve('SOCIAL_' . strtoupper($platform) . '_CLIENT_SECRET');

        if (empty($clientId) || empty($clientSecret)) {
            return response()->json(['verified' => false, 'error' => 'Credentials not configured.'], 422);
        }

        try {
            [$verified, $platformUser, $error] = match ($platform) {
                'twitter'   => $this->verifyTwitterAppCredentials($clientId, $clientSecret),
                'instagram' => $this->verifyMetaAppCredentials($clientId, $clientSecret),
                'facebook'  => $this->verifyMetaAppCredentials($clientId, $clientSecret),
                'linkedin'  => $this->verifyLinkedInAppCredentials($clientId, $clientSecret),
                'tiktok'    => $this->verifyTikTokAppCredentials($clientId, $clientSecret),
                // Google doesn't expose a pre-OAuth credential check (no client_credentials
                // grant for Google OAuth 2.0). The only honest verification is the actual
                // OAuth handshake. Accept format-valid credentials and let Connect prove them.
                'youtube'   => $this->verifyYouTubeCredentialsFormat($clientId, $clientSecret),
                default     => [false, null, 'Unknown platform'],
            };
        } catch (\Throwable $e) {
            return response()->json(['verified' => false, 'error' => $e->getMessage()], 422);
        }

        if ($verified) {
            // Mark credential row as validated
            \App\Models\ApiCredential::where('env_key', match ($platform) {
                'tiktok' => 'SOCIAL_TIKTOK_CLIENT_KEY',
                default  => 'SOCIAL_' . strtoupper($platform) . '_CLIENT_ID',
            })->update(['validated_at' => now()]);
        }

        if (! $verified) {
            return response()->json(['verified' => false, 'platform' => $platform, 'error' => $error], 422);
        }

        return response()->json([
            'verified'      => true,
            // 'awaiting_connect' is the honest post-verify state: credentials
            // recognized by the platform, but no OAuth-connected account yet.
            // Only the apiSocialCredentials response promotes this to 'live'
            // once a healthy SocialAccount row exists for the business.
            'status'        => 'awaiting_connect',
            'platform'      => $platform,
            'platform_user' => $platformUser,
            'tested_at'     => now()->toIso8601String(),
        ]);
    }

    /**
     * X (Twitter) OAuth 2.0 PKCE — used by our TwitterService — has NO
     * client_credentials grant. Only authorization_code + refresh_token, both
     * of which require a real user. The legacy oauth2/token endpoint with
     * client_credentials expects the OAuth 1.0a Consumer Key/Secret, NOT the
     * OAuth 2.0 Client ID/Secret we collect — that's why this 403'd.
     *
     * Same pattern as YouTube and TikTok: validate format, let Connect prove.
     *
     * X v2 OAuth 2.0 Client ID is a base64url-encoded string typically ending
     * with ":1:ci" (e.g. WFNpcmt...NjphTpjaQ decodes to ...:1:ci).
     */
    private function verifyTwitterAppCredentials(string $clientId, string $clientSecret): array
    {
        $clientId     = trim($clientId);
        $clientSecret = trim($clientSecret);

        if (! preg_match('#^[A-Za-z0-9_\-]{20,}$#', $clientId)) {
            return [false, null, 'Twitter: Client ID looks malformed (expected base64url, 20+ chars).'];
        }
        if (strlen($clientSecret) < 40) {
            return [false, null, 'Twitter: Client Secret looks too short — re-copy from the X developer portal.'];
        }
        return [true, 'X App — verify via Connect', null];
    }

    private function verifyMetaAppCredentials(string $appId, string $appSecret): array
    {
        $response = Http::timeout(10)->get('https://graph.facebook.com/oauth/access_token', [
            'client_id'     => $appId,
            'client_secret' => $appSecret,
            'grant_type'    => 'client_credentials',
        ]);

        if ($response->successful() && ! empty($response->json('access_token'))) {
            return [true, 'Meta App', null];
        }

        return [false, null, 'Meta: ' . ($response->json('error.message') ?? $response->status())];
    }

    private function verifyLinkedInAppCredentials(string $clientId, string $clientSecret): array
    {
        $response = Http::timeout(10)->asForm()->post('https://www.linkedin.com/oauth/v2/accessToken', [
            'grant_type'    => 'client_credentials',
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
        ]);

        if ($response->successful() && ! empty($response->json('access_token'))) {
            return [true, 'LinkedIn App', null];
        }

        // LinkedIn quirk: standard apps can't use the client_credentials grant
        // (reserved for partner integrations). This specific error means LinkedIn
        // recognized the credentials and just rejected the grant type — the
        // creds are valid for the standard 3-legged OAuth flow which is what
        // we actually use. Treat it as success.
        $errorDesc = (string) ($response->json('error_description') ?? '');
        if (stripos($errorDesc, 'not allowed to create application tokens') !== false
         || stripos($errorDesc, 'unauthorized_client') !== false) {
            return [true, 'LinkedIn App (creds OK — connect via OAuth)', null];
        }

        return [false, null, 'LinkedIn: ' . ($errorDesc ?: $response->status())];
    }

    /**
     * TikTok's OAuth (v2) does NOT support the client_credentials grant — only
     * authorization_code and refresh_token (both require an actual user). So we
     * cannot live-verify app credentials without OAuthing a real user. Same
     * pattern as YouTube: validate format here, let Connect prove them.
     *
     * Sandbox client keys are 18 chars and start with "sb".
     * Production client keys are 18 chars alphanumeric.
     * Client secret is 32 alphanumeric chars in both modes.
     */
    private function verifyTikTokAppCredentials(string $clientKey, string $clientSecret): array
    {
        $clientKey    = trim($clientKey);
        $clientSecret = trim($clientSecret);

        if (! preg_match('/^[a-z0-9]{16,32}$/i', $clientKey)) {
            return [false, null, 'TikTok: Client Key looks malformed (expected 16-32 alphanumeric chars).'];
        }
        if (strlen($clientSecret) < 24) {
            return [false, null, 'TikTok: Client Secret looks too short — re-copy from the TikTok Developer Portal.'];
        }
        $mode = str_starts_with($clientKey, 'sb') ? 'Sandbox' : 'Production';
        return [true, "TikTok App ({$mode}) — verify via Connect", null];
    }

    /**
     * Google's OAuth 2.0 server doesn't accept client_credentials grant for
     * checking a YouTube/Google API client — the only real verification is
     * the user-consent OAuth flow itself. So here we just sanity-check the
     * format of the supplied client_id + secret and let Connect prove them.
     *
     * Expected formats:
     *   client_id     ends with ".apps.googleusercontent.com"
     *   client_secret starts with "GOCSPX-" (current format as of 2024+)
     */
    private function verifyYouTubeCredentialsFormat(string $clientId, string $clientSecret): array
    {
        if (! str_ends_with($clientId, '.apps.googleusercontent.com')) {
            return [false, null, "YouTube: Client ID should end with .apps.googleusercontent.com (got '" . mb_substr($clientId, -40) . "')"];
        }
        if (mb_strlen($clientSecret) < 20) {
            return [false, null, 'YouTube: Client Secret looks too short — re-copy from Google Cloud Console.'];
        }
        // Don't reject on GOCSPX- prefix (older long-lived secrets don't have it).
        return [true, 'YouTube App (verify via Connect)', null];
    }

    public function apiTestSocialAccount(string $id): JsonResponse
    {
        // NEVER withoutGlobalScopes() here — this is an authenticated
        // dashboard endpoint, and SocialAccount's BusinessScope is exactly
        // what's supposed to stop one tenant from testing (and, via the
        // update() below, mutating connection_healthy/last_error on) another
        // tenant's connected account. Found live 2026-08-20 via adversarial
        // audit — confirmed reachable at POST /dashboard/api/social-accounts/{id}/test
        // with only `auth` middleware, no ownership check of its own.
        $account = \App\Models\SocialAccount::findOrFail($id);

        try {
            $result = app(\App\Services\Social\SocialPlatformService::class)
                ->driver($account->platform)
                ->testConnection($account);
        } catch (\Throwable $e) {
            $result = ['healthy' => false, 'error' => $e->getMessage()];
        }

        $account->update([
            'connection_healthy' => $result['healthy'],
            'last_tested_at'     => now(),
            'last_error'         => $result['error'] ?? null,
        ]);

        return response()->json([
            'healthy'    => $result['healthy'],
            'tested_at'  => now()->toIso8601String(),
            'error'      => $result['error'] ?? null,
        ]);
    }

    public function apiSocialQuotaStatus(): JsonResponse
    {
        $platforms = ['twitter', 'instagram', 'linkedin', 'facebook', 'tiktok', 'youtube'];
        $limits    = ['youtube' => 6, 'tiktok' => 200, 'linkedin' => 150, 'instagram' => 200, 'twitter' => 500, 'facebook' => 200];
        $today     = now()->toDateString();
        $result    = [];

        foreach ($platforms as $platform) {
            $used      = (int) \Illuminate\Support\Facades\Redis::get("social:quota:{$platform}:{$today}");
            $limit     = $limits[$platform] ?? 100;
            $retryAfter = \Illuminate\Support\Facades\Redis::get("social:retry_after:{$platform}");
            $result[$platform] = [
                'used'          => $used,
                'limit'         => $limit,
                'resets_at'     => now()->endOfDay()->toIso8601String(),
                'rate_limited'  => (bool) $retryAfter,
                'retry_after_s' => $retryAfter ? (int) $retryAfter : null,
            ];
        }

        return response()->json($result);
    }

    // ── Intelligence Dashboard ────────────────────────────────────

    public function intelligence(): \Illuminate\View\View
    {
        return view('intelligence', [
            'layerEnabled'  => (bool) config('agents.strategic_layer_enabled', false),
            'banditEnabled' => (bool) config('agents.bandit_model_selection', false),
            'strategicMode' => (string) config('agents.strategic_mode', 'shadow'),
        ]);
    }

    public function apiIntelligenceStats(): JsonResponse
    {
        // Strategic decision summary
        $decisions = \Illuminate\Support\Facades\DB::table('strategic_decisions')
            ->selectRaw('
                COUNT(*) as total,
                AVG(confidence) as avg_confidence,
                AVG(outcome_score) as avg_outcome,
                SUM(CASE WHEN action = \'APPROVE\' THEN 1 ELSE 0 END) as approved,
                SUM(CASE WHEN action = \'MODIFY\' THEN 1 ELSE 0 END) as modified,
                SUM(CASE WHEN action = \'REJECT\' THEN 1 ELSE 0 END) as rejected,
                SUM(CASE WHEN action = \'DELAY\' THEN 1 ELSE 0 END) as delayed
            ')
            ->where('created_at', '>=', now()->subDays(30))
            ->first();

        // Model performance leaderboard
        $modelPerformance = \Illuminate\Support\Facades\DB::table('model_performance')
            ->orderByDesc('score')
            ->limit(10)
            ->get(['model_name', 'task_type', 'pulls', 'score', 'avg_latency_ms', 'avg_cost_usd']);

        // Budget status
        $budgets = \App\Services\BudgetAllocator::getStatus();

        // Recent strategic insights
        $insights = \Illuminate\Support\Facades\DB::table('strategic_insights')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByDesc('confidence')
            ->limit(12)
            ->get(['domain', 'insight', 'confidence', 'sample_size', 'extracted_at']);

        // Domain outcome scores (last 30 days)
        $outcomes = \Illuminate\Support\Facades\DB::table('agent_outcomes')
            ->select('domain', \Illuminate\Support\Facades\DB::raw('AVG(value) as avg_score, COUNT(*) as count'))
            ->where('created_at', '>=', now()->subDays(30))
            ->groupBy('domain')
            ->get();

        // User feedback distribution
        $feedback = \Illuminate\Support\Facades\DB::table('agent_feedback')
            ->select('user_action', \Illuminate\Support\Facades\DB::raw('COUNT(*) as count'))
            ->where('created_at', '>=', now()->subDays(30))
            ->groupBy('user_action')
            ->pluck('count', 'user_action');

        return response()->json([
            'decisions'        => $decisions,
            'model_performance'=> $modelPerformance,
            'budgets'          => $budgets,
            'insights'         => $insights,
            'outcomes'         => $outcomes,
            'feedback'         => $feedback,
            'strategic_mode'   => config('agents.strategic_mode', 'shadow'),
            'layer_enabled'    => config('agents.strategic_layer_enabled', false),
            'bandit_enabled'   => config('agents.bandit_model_selection', false),
        ]);
    }

    // ── Bluesky direct-connect (no OAuth — handle + app password) ──────
    public function apiConnectBluesky(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'handle'       => 'required|string|min:3|max:255',
            'app_password' => 'required|string|min:8|max:255',
        ]);

        // Live-verify via login. If creds bad, fail fast and DON'T save.
        try {
            $svc     = new \App\Services\Social\Platforms\BlueskyService();
            $stub    = new SocialAccount(['handle' => $validated['handle'], 'access_token' => $validated['app_password']]);
            $health  = $svc->testConnection($stub);
            if (! ($health['healthy'] ?? false)) {
                return response()->json(['error' => $health['error'] ?? 'Bluesky login failed.'], 422);
            }
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Bluesky verification error: ' . $e->getMessage()], 422);
        }

        $account = SocialAccount::updateOrCreate(
            ['platform' => 'bluesky', 'handle' => $validated['handle']],
            [
                'platform_user_id'    => $validated['handle'],
                'display_name'        => $validated['handle'],
                'access_token'        => $validated['app_password'],
                'refresh_token'       => null,
                'token_expires_at'    => null,
                'is_connected'        => true,
                'connection_healthy'  => true,
                'last_tested_at'      => now(),
                'last_error'          => null,
                'last_synced_at'      => now(),
                'metadata'            => ['source' => 'manual_app_password'],
            ]
        );

        return response()->json(['ok' => true, 'account_id' => $account->id]);
    }

    // ── Mastodon direct-connect (no OAuth — per-instance access token) ──
    public function apiConnectMastodon(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'instance'     => 'required|url|max:255',
            'access_token' => 'required|string|min:20|max:512',
        ]);
        $instance = rtrim($validated['instance'], '/');

        try {
            $svc    = new \App\Services\Social\Platforms\MastodonService();
            $stub   = new SocialAccount([
                'platform'     => 'mastodon',
                'access_token' => $validated['access_token'],
                'metadata'     => ['instance' => $instance],
            ]);
            $health = $svc->testConnection($stub);
            if (! ($health['healthy'] ?? false)) {
                return response()->json(['error' => $health['error'] ?? 'Mastodon verify_credentials failed.'], 422);
            }

            // Pull the verified account info for nice display_name + user_id.
            $info = \Illuminate\Support\Facades\Http::withToken($validated['access_token'])
                ->get($instance . '/api/v1/accounts/verify_credentials')
                ->json();
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Mastodon verification error: ' . $e->getMessage()], 422);
        }

        $handle = ($info['username'] ?? 'user') . '@' . parse_url($instance, PHP_URL_HOST);
        $account = SocialAccount::updateOrCreate(
            ['platform' => 'mastodon', 'handle' => $handle],
            [
                'platform_user_id'   => (string) ($info['id'] ?? $handle),
                'display_name'       => $info['display_name'] ?? $info['username'] ?? $handle,
                'access_token'       => $validated['access_token'],
                'is_connected'       => true,
                'connection_healthy' => true,
                'last_tested_at'     => now(),
                'last_error'         => null,
                'last_synced_at'     => now(),
                'metadata'           => ['instance' => $instance, 'username' => $info['username'] ?? null],
            ]
        );

        return response()->json(['ok' => true, 'account_id' => $account->id]);
    }

    // ── Threads OAuth — separate Meta app from Facebook ─────────────────
    public function socialThreadsRedirect(): \Illuminate\Http\RedirectResponse
    {
        $this->loadTenantCredentialsIntoConfig('threads');
        $svc = new \App\Services\Social\Platforms\ThreadsService();
        if (! $svc->isConfigured()) {
            return redirect('/dashboard/social')->with('error', 'Threads API credentials not configured. Save them in the Credentials tab first.');
        }
        $data = $svc->getAuthorizationUrl();
        session(['oauth_threads_state' => $data['state']]);
        return redirect($data['url']);
    }

    public function socialThreadsCallback(Request $request): \Illuminate\Http\RedirectResponse
    {
        $this->loadTenantCredentialsIntoConfig('threads');
        if ($request->has('error')) {
            return redirect('/dashboard/social')->with('error', 'Threads authorization denied: ' . $request->get('error_description', $request->get('error')));
        }
        if ($request->get('state') !== session('oauth_threads_state')) {
            return redirect('/dashboard/social')->with('error', 'Threads OAuth state mismatch — possible CSRF.');
        }
        try {
            $svc       = new \App\Services\Social\Platforms\ThreadsService();
            $tokenData = $svc->exchangeCode($request->get('code'));

            $userId = $tokenData['user_id'] ?? 'me';
            $info   = \Illuminate\Support\Facades\Http::get('https://graph.threads.net/v1.0/me', [
                'fields'       => 'id,username,name',
                'access_token' => $tokenData['access_token'],
            ])->json();

            $handle = $info['username'] ?? (string) $userId;
            $account = SocialAccount::updateOrCreate(
                ['platform' => 'threads', 'handle' => $handle],
                [
                    'platform_user_id'   => (string) ($info['id'] ?? $userId),
                    'display_name'       => $info['name'] ?? $info['username'] ?? $handle,
                    'access_token'       => $tokenData['access_token'],
                    'refresh_token'      => null,
                    'token_expires_at'   => now()->addSeconds($tokenData['expires_in'] ?? 5184000),
                    'is_connected'       => true,
                    'last_error'         => null,
                    'last_synced_at'     => now(),
                ]
            );
            EvaluateSocialAccount::dispatch($account->id, 'threads');
            TestSocialConnectionJob::dispatch($account);
            session()->forget('oauth_threads_state');
            return redirect('/dashboard/social')->with('success', "Threads connected (@{$handle}).");
        } catch (\Throwable $e) {
            Log::error('Threads OAuth callback failed', ['error' => $e->getMessage()]);
            return redirect('/dashboard/social')->with('error', 'Failed to connect Threads: ' . $e->getMessage());
        }
    }
}
