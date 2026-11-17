<?php

namespace App\Agents;

use App\Agents\Concerns\HookableTrait;
use App\Agents\Concerns\ValidatesOutput;
use App\Artifacts\ArtifactKind;
use App\Artifacts\ArtifactWriter;
use App\Exceptions\RateLimitException;
use App\Models\AgentJob;
use App\Models\AgentStep;
use App\Models\AiRequest;
use App\Models\Business;
use App\Models\ContentVariation;
use App\Models\GeneratedOutput;
use App\Models\KnowledgeBase;
use App\Services\AI\AIRouter;
use App\Services\AI\AnthropicService;
use App\Services\AI\BanditModelSelector;
use App\Services\AI\GeminiService;
use App\Services\AI\OpenAIService;
use App\Services\AI\SwarmOrchestratorService;
use App\Services\AiCostTrackerService;
use App\Services\ApiCredentialService;
use App\Services\CampaignContextService;
use App\Services\Intelligence\PatternDistiller;
use App\Services\IterationEngineService;
use App\Services\Knowledge\VectorStoreService;
use App\Services\LocalizationService;
use App\Services\McpToolService;
use App\Services\Memory\ContextAssembler;
use App\Services\PromptTemplateService;
use App\Services\Reliability\BreakerScope;
use App\Services\Reliability\CircuitBreaker;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

abstract class BaseAgent
{
    use HookableTrait;
    use ValidatesOutput;

    protected string $agentType;

    protected string $provider = 'openai';

    protected string $model;

    protected int $maxSteps = 15;

    protected array $tools = [];

    protected string $systemPrompt = '';

    /** Per-agent rate limit (requests per minute). 0 = unlimited. */
    private int $rateLimitPerMinute = 0;

    /** Tracks the current running job ID for AIRouter cost attribution. */
    private ?string $currentJobId = null;

    private ?string $currentWorkflowId = null;

    /**
     * Gate 4, G4-1/ADR-0003: without this, every agent-loop AIRouter::chat()
     * call resolved tenant context (API key AND cost attribution) via
     * AnthropicService/OpenAIService's own Auth-based 'auto' fallback — null
     * outside an authenticated HTTP request, i.e. every real agent run.
     * protected (not private, unlike currentJobId/currentWorkflowId above) —
     * subclasses that make their own direct AIRouter/provider calls (e.g.
     * ContentAgent::classifyAsSocial()) need it too.
     */
    protected ?string $currentBusinessId = null;

    /** Tool result cache TTL in seconds. 0 = no cache. */
    private int $toolCacheTtl = 0;

    /** Minimum RAG similarity score to include a chunk. */
    private float $ragThreshold = 0.75;

    /** Max tool retries on failure. */
    private int $toolMaxRetries = 2;

    /** Compress history after this many steps to prevent unbounded context growth. */
    private int $maxHistorySteps = 8;

    /** Total context budget in characters (configurable per agent). */
    private int $contextBudgetChars = 8000;

    /** Characters reserved for the LLM response. */
    private int $contextReservedChars = 2000;

    // Not readonly — self-initialised below when subclasses omit them from parent::__construct()
    protected ?PromptTemplateService $promptTemplate = null;

    protected ?McpToolService $mcpTools = null;

    public function __construct(
        protected readonly OpenAIService $openai,
        protected readonly AnthropicService $anthropic,
        protected readonly GeminiService $gemini,
        protected readonly TelegramBotService $telegram,
        protected readonly VectorStoreService $knowledge,
        protected readonly ApiCredentialService $credentials,
        protected readonly IterationEngineService $iterationEngine,
        protected readonly CampaignContextService $campaignContext,
        protected readonly ?AIRouter $aiRouter = null,
        protected readonly ?SwarmOrchestratorService $swarm = null,
        ?PromptTemplateService $promptTemplate = null,
        ?McpToolService $mcpTools = null,
    ) {
        $config = config("agents.agents.{$this->agentType}", []);
        $this->provider = $config['provider'] ?? $this->provider;
        $this->model = $config['model'] ?? 'gpt-4o';
        $this->model = BanditModelSelector::chooseCompatible(
            $this->agentType, $this->provider, $this->model
        );
        $this->maxSteps = $config['max_steps'] ?? $this->maxSteps;
        $this->systemPrompt = $config['system_prompt'] ?? $this->systemPrompt;
        $this->tools = $config['tools'] ?? $this->tools;
        $this->rateLimitPerMinute = $config['rate_limit_per_minute'] ?? 0;
        $this->toolCacheTtl = $config['tool_cache_ttl'] ?? 0;
        $this->maxHistorySteps = $config['max_history_steps'] ?? 8;
        $this->contextBudgetChars = $config['context_budget_chars'] ?? 8000;
        $this->contextReservedChars = $config['context_reserved_chars'] ?? 2000;
        $this->ragThreshold = (float) config('agents.knowledge.similarity_threshold', 0.75);

        // Ensure these are always available regardless of whether subclass threads them through.
        // Both services have zero constructor dependencies so direct instantiation is safe.
        $this->promptTemplate ??= $promptTemplate ?? new PromptTemplateService;
        $this->mcpTools ??= $mcpTools ?? new McpToolService;
    }

    /**
     * Categories to scope RAG searches for this agent.
     * Override in subclasses to restrict or broaden the search.
     * Returns [] (empty) to search all categories.
     */
    protected function getRagCategories(): array
    {
        // 'brand' included so BrandBrainService identity is always present in agent context
        // The canonical agent manifest is selected deterministically below;
        // it must not compete with unrelated agents' manifests in the shared
        // top-K knowledge search.
        return array_filter([$this->agentType, 'general', 'brand']);
    }

    /**
     * Execute the agent loop for a given job.
     */
    final public function run(AgentJob $job): void
    {
        $traceId = $job->id;

        // ── Provider / model overrides from job ───────────────────────
        if (! empty($job->ai_provider)) {
            $this->provider = $job->ai_provider;
        }
        if (! empty($job->model)) {
            $this->model = $job->model;
        }

        // ── Custom system prompt override ─────────────────────────────
        $promptKey = 'AGENT_'.strtoupper($this->agentType).'_PROMPT';
        $customPrompt = $this->credentials->retrieve($promptKey);
        if (! empty($customPrompt)) {
            $this->systemPrompt = $customPrompt;
        }

        // ── Dynamic prompt template rendering ─────────────────────────
        if ($this->promptTemplate !== null) {
            $business = $job->business ?? null;

            // Per-business language directive — applies to every platform unless
            // the agent-specific prompt scopes it further.
            $localization = app(LocalizationService::class);
            $languageDirective = $localization->combinedDirective($business, [
                'linkedin', 'facebook', 'instagram', 'twitter', 'tiktok', 'youtube',
            ]);

            $this->systemPrompt = $this->promptTemplate->render($this->systemPrompt, [
                'date' => now()->toDateString(),
                'business_name' => $business?->name ?? 'your organisation',
                'agent_type' => $this->agentType,
                'language_directive' => $languageDirective,
            ]);

            // Always append the language directive so legacy prompts (without the
            // {language_directive} placeholder) still get tenant-appropriate output.
            if (! str_contains($this->systemPrompt, $languageDirective)) {
                $this->systemPrompt .= "\n\n".$languageDirective;
            }
        }

        $this->currentJobId = $job->id;
        $this->currentWorkflowId = $job->workflow_id ?? null;
        $this->currentBusinessId = $job->business_id ?? null;

        // Gate 4/5, ADR-0003: AnthropicService/OpenAIService are container
        // singletons — this binds tenant context ONCE for every direct
        // ->complete()/->chat() call any tool implementation makes for the
        // REST of this run (many agent subclasses call these services
        // directly inside individual tool methods — toolHashtagStrategy,
        // toolGenerateContent, etc. — 17+ call sites across 6 agent classes,
        // none of which called forBusiness() themselves). Safe because a
        // single Horizon worker processes one job fully to completion before
        // starting the next — no interleaving within one run() call — so
        // binding once here covers the whole run, not just the primary
        // AIRouter::chat() loop (which also binds explicitly per-call as a
        // second layer, in case that assumption ever changes).
        $this->anthropic->forBusiness($this->currentBusinessId);
        $this->openai->forBusiness($this->currentBusinessId);

        // Record exactly what this run ran with, so a later quality change can
        // be traced to what moved (model, prompt, tools, policy, schemas)
        // instead of being an unexplained regression. See RunManifest.
        $job->update([
            'status' => 'running',
            'started_at' => now(),
            'run_manifest' => RunManifest::capture(
                job: $job,
                agentType: $this->agentType,
                provider: $this->provider,
                model: $this->model,
                systemPrompt: $this->systemPrompt,
                toolNames: collect($this->getAllToolDefinitions())
                    ->map(fn ($t) => $t['function']['name'] ?? ($t['name'] ?? 'unknown'))
                    ->all(),
                maxSteps: $this->maxSteps,
            ),
        ]);

        $this->notifyUser($job, "⚡ *{$this->agentType}* agent started...");

        $this->fireHook('before_run', $job);

        [$messages, $knowledgeScores] = $this->buildInitialMessages($job);
        $stepCount = 0;
        $totalTokens = 0;
        $result = null;

        try {
            while ($stepCount < $this->maxSteps) {
                // ── Pause / cancel check ───────────────────────────────
                $job->refresh();
                if (in_array($job->status, ['paused', 'cancelled'])) {
                    Log::info('Agent loop halted', [
                        'trace_id' => $traceId,
                        'status' => $job->status,
                        'agent' => $this->agentType,
                    ]);

                    return;
                }

                $tokenCeiling = (int) ($job->metadata['max_tokens'] ?? config('agents.max_tokens_per_job', 50000));
                $usdCeiling = (float) ($job->metadata['max_usd'] ?? config('agents.max_usd_per_job', 1.00));
                $jobSpend = (float) AiRequest::withoutGlobalScopes()
                    ->where('agent_run_id', $job->id)
                    ->sum('cost_usd');
                if ($totalTokens >= $tokenCeiling || $jobSpend >= $usdCeiling) {
                    throw new \RuntimeException(sprintf(
                        'Per-job AI ceiling reached (tokens %d/%d, USD %.4f/%.4f).',
                        $totalTokens, $tokenCeiling, $jobSpend, $usdCeiling
                    ));
                }

                // ── Economic guardrail ─────────────────────────────────
                // canSpend() was previously only checked by the JOBS that
                // dispatch an agent (calendar planning, enrichment, ...) —
                // once inside this loop, a run was economically unbounded
                // regardless of the monthly cap for up to maxSteps (25 for
                // growth/knowledge). Checked every step: canSpend() is one
                // cheap indexed sum query, and this correctly reflects the
                // run's own already-recorded spend from earlier steps too.
                // Fails the job explicitly (mirroring step-exhaustion below)
                // rather than breaking into the normal completion path —
                // $result would be a plain string here, not a real answer,
                // and letting it flow through assertOutput()/status=completed
                // would report success the run never actually reached.
                $costTracker = app(AiCostTrackerService::class);
                $costVerdict = $costTracker->canSpend($job->business, 0.02);
                $costTracker->notifyIfNeeded($job->business, $costVerdict, ucfirst($this->agentType).' agent');
                // reserve() is the atomic gate (Gate 4, G4-1/ADR-0003) —
                // canSpend() above is check-then-act and exists here only to
                // drive notifyIfNeeded()'s warn/capped messaging. A tight
                // loop checking every step is exactly where two overlapping
                // runs racing the same read is a real scenario, not a
                // theoretical one, so the actual gate is the atomic reserve.
                if ($costVerdict !== 'capped' && ! $costTracker->reserve($job->business, 0.02)) {
                    $costVerdict = 'capped';
                }
                if ($costVerdict === 'capped') {
                    $capMessage = "Stopped at step {$stepCount}: this month's AI budget cap was reached.";
                    Log::warning('BaseAgent: stopping mid-run — AI budget cap reached', [
                        'trace_id' => $traceId,
                        'agent' => $this->agentType,
                        'step' => $stepCount,
                    ]);
                    $this->fireHook('after_run', $job, 'BUDGET_CAPPED');

                    $job->update([
                        'status' => 'failed',
                        'error_message' => $capMessage,
                        'steps_taken' => $stepCount,
                        'total_tokens' => $totalTokens,
                        'completed_at' => now(),
                    ]);

                    $this->notifyUser($job, "⚠️ *{$this->agentType}* stopped: ".$capMessage);

                    return;
                }

                // ── Rate limiting ──────────────────────────────────────
                if ($this->rateLimitPerMinute > 0) {
                    $this->enforceRateLimit($traceId, $job->business_id);
                }

                // ── History compression — prevent unbounded token growth ──
                if ($stepCount > 0 && $stepCount % $this->maxHistorySteps === 0) {
                    $this->compressHistory($messages, $traceId);
                }

                $stepCount++;

                Log::debug('Agent step', [
                    'trace_id' => $traceId,
                    'step' => $stepCount,
                    'agent' => $this->agentType,
                    'provider' => $this->provider,
                    'model' => $this->model,
                ]);

                // ── Call AI model ─────────────────────────────────────
                $aiStart = (int) round(microtime(true) * 1000);
                try {
                    $response = $this->callAI($messages, $this->getAllToolDefinitions());
                } finally {
                    $costTracker->releaseReservation($job->business, 0.02);
                }
                $aiLatency = (int) round(microtime(true) * 1000) - $aiStart;
                $tokensUsed = $this->extractTokensUsed($response);
                $totalTokens += $tokensUsed;

                $thought = $this->extractThought($response);
                $toolCalls = $this->extractToolCalls($response);

                if (empty($toolCalls)) {
                    $result = $this->extractText($response);

                    $this->recordStep(
                        job: $job,
                        stepNumber: $stepCount,
                        action: 'finish',
                        thought: $thought,
                        parameters: [],
                        result: $result,
                        tokensUsed: $tokensUsed,
                        latencyMs: $aiLatency,
                        knowledgeScores: $knowledgeScores,
                        fromCache: false,
                        toolSuccess: true,
                        toolError: null,
                    );
                    break;
                }

                $messages[] = $this->buildAssistantMessage($response);
                $toolResults = [];

                foreach ($toolCalls as $toolCall) {
                    $toolStart = (int) round(microtime(true) * 1000);

                    // ── Tool result cache ─────────────────────────────
                    $fromCache = false;
                    $cacheKey = null;
                    $toolResult = null;
                    $toolSuccess = true;
                    $toolError = null;

                    $isCacheable = $this->toolCacheTtl > 0
                        && ! $this->isTimeSensitiveTool($toolCall['name']);

                    if ($isCacheable) {
                        // Tenant-scoped: several tools (search_knowledge, keyword_research,
                        // check_seo, ...) return business-specific data even when their
                        // arguments look generic across tenants. Without business_id in the
                        // key, one client's tool result could be served to another within
                        // the TTL window (up to 600s for the growth agent).
                        $cacheKey = 'agent_tool:'.$job->business_id.':'
                            .md5($toolCall['name'].json_encode($toolCall['arguments']));
                        $toolResult = Cache::get($cacheKey);
                        if ($toolResult !== null) {
                            $fromCache = true;
                            Log::debug('Tool result served from cache', [
                                'trace_id' => $traceId,
                                'tool' => $toolCall['name'],
                            ]);
                        }
                    }

                    if ($toolResult === null) {
                        // ── Tool reliability: retry + fallback ────────
                        [$toolResult, $toolSuccess, $toolError] = $this->executeToolWithReliability(
                            name: $toolCall['name'],
                            args: $toolCall['arguments'],
                            job: $job,
                        );

                        if ($isCacheable && $toolSuccess && $cacheKey !== null) {
                            Cache::put($cacheKey, $toolResult, $this->toolCacheTtl);
                        }
                    }

                    $toolLatency = (int) round(microtime(true) * 1000) - $toolStart;
                    $resultStr = is_string($toolResult) ? $toolResult : json_encode($toolResult);

                    $toolResults[] = [
                        'tool_call_id' => $toolCall['id'],
                        'name' => $toolCall['name'],
                        'content' => $resultStr,
                    ];

                    $this->recordStep(
                        job: $job,
                        stepNumber: $stepCount,
                        action: $toolCall['name'],
                        thought: $thought,
                        parameters: $toolCall['arguments'],
                        result: $resultStr,
                        tokensUsed: $tokensUsed,
                        latencyMs: $aiLatency + $toolLatency,
                        knowledgeScores: $knowledgeScores,
                        fromCache: $fromCache,
                        toolSuccess: $toolSuccess,
                        toolError: $toolError,
                    );

                    Log::info('Tool executed', [
                        'trace_id' => $traceId,
                        'tool' => $toolCall['name'],
                        'success' => $toolSuccess,
                        'from_cache' => $fromCache,
                        'latency_ms' => $toolLatency,
                    ]);

                    // Knowledge scores only relevant on first step
                    $knowledgeScores = [];
                }

                $messages[] = $this->buildToolResultMessage($toolResults);

                $job->update([
                    'steps_taken' => $stepCount,
                    'last_tool' => $toolCalls[0]['name'] ?? null,
                ]);
            }

            // ── Step exhaustion is a FAILURE, not a completion ─────────
            // It used to be written to agent_dead_letters and then saved with
            // status 'completed', so an agent that never reached an answer
            // still unblocked dependent workflow steps and notified the user
            // with a success tick. Nothing downstream could tell the difference.
            if ($stepCount >= $this->maxSteps && $result === null) {
                $exhaustion = "Agent reached maximum steps ({$this->maxSteps}) without producing a final answer.";
                Log::warning('Agent hit max steps', ['trace_id' => $traceId, 'agent' => $this->agentType]);
                $this->fireHook('after_run', $job, 'EXHAUSTED');

                // Gate 3, G3-3: business_id + context are captured here (not
                // joined from agent_jobs at read time) so a retry/inspect
                // action doesn't depend on that row still existing.
                DB::table('agent_dead_letters')->insert([
                    'agent_job_id' => $job->id,
                    'business_id' => $job->business_id,
                    'agent_type' => $this->agentType,
                    'reason' => 'max_steps_exhausted',
                    'last_step' => $stepCount,
                    'context' => json_encode([
                        'agent_class' => $job->agent_class,
                        'instruction' => $job->instruction,
                        'chat_id' => $job->chat_id,
                        'user_id' => $job->user_id,
                        'actor_user_id' => $job->actor_user_id,
                        'campaign_id' => $job->campaign_id,
                    ]),
                    'status' => 'open',
                    'created_at' => now(),
                ]);

                $job->update([
                    'status' => 'failed',
                    'error_message' => $exhaustion,
                    'steps_taken' => $stepCount,
                    'total_tokens' => $totalTokens,
                    'completed_at' => now(),
                ]);

                $this->notifyUser($job, "⚠️ *{$this->agentType}* stopped: ".$exhaustion);

                // No throw: retrying an exhausted loop just burns the same budget
                // again. RunAgentJob reads the failed status and fails the
                // workflow task from there.
                return;
            }

            // ── Verify BEFORE committing ───────────────────────────────
            // Validation used to run ~50 lines below this point, after the job
            // was marked completed, the output persisted and the workflow
            // advanced — so a contract violation was detected only once the bad
            // output had already been published downstream.
            if ($result !== null) {
                $result = $this->assertOutput($result);
            }

            $job->update([
                'status' => 'completed',
                'result' => $result,
                'steps_taken' => $stepCount,
                'total_tokens' => $totalTokens,
                'completed_at' => now(),
            ]);

            // ── Store final output ─────────────────────────────────────
            if ($result !== null) {
                $outputType = $this->inferOutputType();
                try {
                    // Link to any prior output from a previous attempt (version lineage)
                    $parentOutputId = GeneratedOutput::where('agent_job_id', $job->id)
                        ->orderByDesc('created_at')
                        ->value('id');

                    // Link to any existing variation for this job (earliest wins)
                    $contentVariationId = ContentVariation::where('agent_job_id', $job->id)
                        ->orderBy('created_at')
                        ->value('id');

                    if ($contentVariationId) {
                        $this->iterationEngine->storeOutput(
                            agentJobId: $job->id,
                            content: $result,
                            type: $outputType,
                            metadata: ['agent_type' => $this->agentType, 'steps' => $stepCount],
                            parentOutputId: $parentOutputId,
                            contentVariationId: $contentVariationId,
                        );
                    } else {
                        // No variation to link — ContentAgent already stored outputs atomically.
                        // Other agent types don't produce GeneratedOutput entries.
                        Log::debug('BaseAgent: skipping storeOutput — no variation found for job', [
                            'job_id' => $job->id,
                            'agent_type' => $this->agentType,
                        ]);
                    }

                    // The audit's "weakest wire": marketing, growth, knowledge and
                    // hiring conclusions used to end their life as a job-result
                    // string, queryable by nothing. Every completed run now leaves
                    // a typed, tenant-stamped artifact. Never throws — bookkeeping
                    // must not fail a run that already succeeded.
                    app(ArtifactWriter::class)
                        ->recordAgentConclusion($job, $result, $this->artifactKind());
                } catch (\Throwable $e) {
                    Log::warning('Failed to store generated output', ['trace_id' => $traceId, 'error' => $e->getMessage()]);
                }
            }

            // ── Bust campaign context cache ────────────────────────────
            if ($job->campaign_id) {
                $this->campaignContext->bustCache($job->campaign_id);
            }

            Log::info('Agent completed', [
                'trace_id' => $traceId,
                'agent' => $this->agentType,
                'steps' => $stepCount,
                'total_tokens' => $totalTokens,
            ]);

            $this->fireHook('after_run', $job, $result);
            $this->notifyUser($job, "✅ *{$this->agentType}* completed:\n\n{$result}");

            // ── Persist cross-job learnings to knowledge base ──────────
            $this->persistSessionLearnings($job, $result ?? '', $stepCount);

        } catch (\Throwable $e) {
            $errorMsg = $e->getMessage();

            Log::error('Agent failed', [
                'trace_id' => $traceId,
                'agent' => $this->agentType,
                'error' => $errorMsg,
                'trace' => $e->getTraceAsString(),
            ]);

            $job->update([
                'status' => 'failed',
                'error_message' => $errorMsg,
                'total_tokens' => $totalTokens,
                'completed_at' => now(),
            ]);

            $this->notifyUser($job, "❌ *{$this->agentType}* failed: ".Str::limit($errorMsg, 200));

            throw $e;
        }
    }

    /**
     * Execute a named tool. Subclasses implement specific tools here.
     * BaseAgent intercepts the 'mcp_tool' universal tool before delegating.
     */
    abstract protected function executeTool(string $name, array $args, AgentJob $job): mixed;

    /**
     * Return tool definitions in OpenAI function-calling format.
     * Subclasses implement agent-specific tools; base appends the universal mcp_tool.
     */
    abstract protected function getToolDefinitions(): array;

    /**
     * Merged tool definitions: agent-specific + universal base tools.
     */
    final protected function getAllToolDefinitions(): array
    {
        return array_merge($this->getToolDefinitions(), $this->baseToolDefinitions());
    }

    /**
     * Universal tools available to every agent (MCP execution, etc.).
     */
    private function baseToolDefinitions(): array
    {
        if ($this->mcpTools === null) {
            return [];
        }

        return [[
            'type' => 'function',
            'function' => [
                'name' => 'mcp_tool',
                'description' => 'Execute a tool on a registered MCP server. Use when you need capabilities not available in your standard tool set.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'server_name' => ['type' => 'string', 'description' => 'Name of the registered MCP server'],
                        'tool_name' => ['type' => 'string', 'description' => 'Name of the tool to execute on the server'],
                        'params' => ['type' => 'object', 'description' => 'Tool-specific parameters', 'additionalProperties' => true],
                    ],
                    'required' => ['server_name', 'tool_name'],
                ],
            ],
        ]];
    }

    /**
     * Route the 'mcp_tool' universal call; all other names delegate to executeTool().
     */
    final protected function dispatchTool(string $name, array $args, AgentJob $job): mixed
    {
        if ($name === 'mcp_tool' && $this->mcpTools !== null) {
            return $this->mcpTools->execute(
                $args['server_name'] ?? '',
                $args['tool_name'] ?? '',
                $args['params'] ?? [],
                $job->business_id,
            );
        }

        return $this->executeTool($name, $args, $job);
    }

    /**
     * Override in subclasses to declare expected result shapes per tool name.
     * Keys are tool names; values are arrays of required keys (for array results).
     */
    protected function getToolResultSchemas(): array
    {
        return [];
    }

    /**
     * Validate tool result against declared schemas. Throws \UnexpectedValueException
     * so executeToolWithReliability's retry logic catches it naturally.
     */
    protected function validateToolResult(string $name, mixed $result): void
    {
        $schemas = $this->getToolResultSchemas();
        if (! isset($schemas[$name])) {
            return;
        }

        $requiredKeys = $schemas[$name];
        if (! is_array($result)) {
            throw new \UnexpectedValueException("Tool {$name} must return an array, got ".gettype($result));
        }

        foreach ($requiredKeys as $key) {
            if (! array_key_exists($key, $result)) {
                throw new \UnexpectedValueException("Tool {$name} result missing required key: {$key}");
            }
        }
    }

    // ─── Tool Reliability ─────────────────────────────────────────

    /**
     * Execute a tool with retry logic and fallback.
     * Returns [result, success, error_message].
     */
    private function executeToolWithReliability(string $name, array $args, AgentJob $job): array
    {
        $breaker = app(CircuitBreaker::class);

        // Scoped per tenant: a client with an expired credential no longer
        // fail-fasts this tool for every other client on the platform.
        $scope = new BreakerScope(
            tool: $name,
            tenant: $job->business_id,
            target: $this->provider,
        );

        // Circuit breaker gate — also grants the bounded half-open probe.
        if (! $breaker->allows($scope)) {
            Log::warning('BaseAgent: tool blocked by circuit breaker, skipping', [
                'tool' => $name,
                'scope' => $scope->key(),
                'job_id' => $job->id,
                'agent_type' => $this->agentType,
            ]);

            return [$this->toolResult(false, null, "Tool {$name} is temporarily disabled due to repeated failures."), false, 'circuit_breaker'];
        }

        // Never retry a tool whose effects are not reversible/idempotent —
        // a retried publish is a duplicate post, not a recovered one.
        $maxRetries = in_array($name, $this->nonIdempotentTools(), true) ? 0 : $this->toolMaxRetries;

        $attempt = 0;
        $lastError = null;

        // Check historical reliability; double backoff for unreliable tools
        $reliability = $this->iterationEngine->getToolReliability($name);
        $extraBackoff = ($reliability > 0.0 && $reliability < 0.6);

        if ($extraBackoff) {
            Log::warning('Low-reliability tool selected', [
                'tool' => $name,
                'reliability' => $reliability,
                'job_id' => $job->id,
            ]);
        }

        while ($attempt <= $maxRetries) {
            $attempt++;
            try {
                $this->fireHook('before_tool', $name, $args);
                $result = $this->dispatchTool($name, $args, $job);

                // Basic validation: result must be non-null and non-empty
                if ($result === null || $result === '' || $result === []) {
                    throw new \RuntimeException("Tool {$name} returned empty result");
                }

                // Structural validation: subclasses may define expected result shapes
                $this->validateToolResult($name, $result);

                $this->fireHook('after_tool', $name, $result);
                $breaker->recordSuccess($scope);

                return [$result, true, null];

            } catch (\Throwable $e) {
                $lastError = $e->getMessage();

                // A malformed argument or a failed schema check says nothing
                // about provider health — record it, but do not let it trip the
                // breaker for every other caller.
                $transient = ! $this->isPermanentToolError($e);
                $breaker->recordFailure($scope, $lastError, $transient);

                Log::warning('Tool execution failed', [
                    'tool' => $name,
                    'attempt' => $attempt,
                    'max' => $maxRetries + 1,
                    'transient' => $transient,
                    'error' => $lastError,
                    'job_id' => $job->id,
                ]);

                if ($attempt <= $maxRetries) {
                    $backoffUs = 500_000 * $attempt; // 0.5s, 1s base backoff
                    if ($extraBackoff) {
                        $backoffUs *= 2; // Double for unreliable tools
                    }
                    usleep($backoffUs);
                }
            }
        }

        // All retries exhausted — return fallback
        $fallback = $this->toolResult(false, null, "Tool {$name} failed after {$maxRetries} retries: {$lastError}");

        return [$fallback, false, $lastError];
    }

    /**
     * The artifact kind this agent's final answer represents.
     *
     * Subclasses override when they produce something more specific than a
     * conclusion — e.g. ContentAgent a Draft, MediaAgent an Asset, GrowthAgent
     * an Observation. The payload contract for each is in ArtifactKind.
     */
    protected function artifactKind(): ArtifactKind
    {
        return ArtifactKind::default();
    }

    /**
     * Tools whose effects cannot be undone or safely repeated. These are never
     * retried inside the agent loop.
     *
     * Subclasses should extend this list whenever they add a tool that writes to
     * an external system.
     */
    protected function nonIdempotentTools(): array
    {
        return ['publish_content', 'send_campaign', 'send_outreach_email'];
    }

    /**
     * Classify a tool failure as permanent (bad input / contract violation) or
     * transient (provider or network). Only transient failures count toward the
     * circuit breaker.
     */
    protected function isPermanentToolError(\Throwable $e): bool
    {
        if ($e instanceof \UnexpectedValueException      // schema validation
            || $e instanceof \InvalidArgumentException   // bad arguments
            || $e instanceof \DomainException) {         // policy/tenant violation
            return true;
        }

        // HTTP 4xx (except 408 timeout / 429 rate limit) is a client-side error.
        $message = $e->getMessage();
        if (preg_match('/\b(4\d{2})\b/', $message, $m)) {
            $code = (int) $m[1];

            return $code !== 408 && $code !== 429;
        }

        return false;
    }

    /**
     * Time-sensitive tools bypass cache (live data only).
     */
    private function isTimeSensitiveTool(string $toolName): bool
    {
        $timeSensitive = ['get_campaign_stats', 'get_metrics', 'get_experiment_results',
            'analyze_funnel', 'get_media_info', 'search_candidates'];

        return in_array($toolName, $timeSensitive);
    }

    // ─── AI Provider Abstraction ──────────────────────────────────

    protected function callAI(array $messages, array $tools = []): array
    {
        // Swarm mode: fan-out to all providers + consensus synthesis (non-Gemini only)
        if ($this->provider !== 'gemini' && $this->swarm?->isEnabled()) {
            return $this->swarm->run(
                messages: $messages,
                system: $this->systemPrompt,
                tools: $tools,
                agentRunId: $this->currentJobId,
            );
        }

        // Gemini stays direct (AIRouter doesn't wrap Gemini yet)
        if ($this->provider === 'gemini') {
            return $this->gemini->chat(
                messages: $messages,
                model: $this->model,
                systemPrompt: $this->systemPrompt,
                tools: $tools,
                maxTokens: config('agents.gemini.max_tokens', 4096),
            );
        }

        // Route through AIRouter when available — enables custom platforms, cost tracking, and fallbacks
        if ($this->aiRouter !== null) {
            return $this->aiRouter->chat(
                messages: $messages,
                model: $this->model,
                maxTokens: config("agents.{$this->provider}.max_tokens", 4096),
                temperature: 0.7,
                system: $this->systemPrompt,
                tools: $tools,
                provider: $this->provider,
                agentRunId: $this->currentJobId,
                workflowId: $this->currentWorkflowId,
                businessId: $this->currentBusinessId,
                taskType: $this->agentType,
            );
        }

        // Legacy direct calls (fallback for agents not yet injecting AIRouter)
        return match ($this->provider) {
            'anthropic' => $this->anthropic->forBusiness($this->currentBusinessId)->chat(
                messages: $messages,
                model: $this->model,
                systemPrompt: $this->systemPrompt,
                tools: $this->convertToolsForAnthropic($tools),
                maxTokens: config('agents.anthropic.max_tokens', 8192),
            ),
            default => $this->openai->forBusiness($this->currentBusinessId)->chat(
                messages: $messages,
                model: $this->model,
                systemPrompt: $this->systemPrompt,
                tools: $tools,
                maxTokens: config('agents.openai.max_tokens', 4096),
            ),
        };
    }

    // ─── Message Building ─────────────────────────────────────────

    /**
     * Per-section character limits as fractions of the total budget.
     * Applied before the global budget guard.
     */
    private function sectionLimits(): array
    {
        // 'global' was allocated 12% of the budget here but no caller ever
        // did addSection('global', ...) — a dead reservation that just sat
        // unused rather than going to any real section.
        $budget = $this->contextBudgetChars - $this->contextReservedChars;

        return [
            'rag' => (int) ($budget * 0.35),
            'patterns' => (int) ($budget * 0.20),
            'campaign' => (int) ($budget * 0.20),
            'failures' => (int) ($budget * 0.13),
        ];
    }

    /** Running total of injected context chars for this request. */
    private int $promptUsed = 0;

    /**
     * Trim a section to its per-section limit, then check against the global
     * budget. Returns trimmed text, or empty string if budget exhausted.
     */
    private function addSection(string $section, string $text): string
    {
        $limits = $this->sectionLimits();
        $sectionMax = $limits[$section] ?? (int) (($this->contextBudgetChars - $this->contextReservedChars) * 0.20);
        $trimmed = mb_substr($text, 0, $sectionMax, 'UTF-8');
        $usableBudget = $this->contextBudgetChars - $this->contextReservedChars;

        if (($this->promptUsed + mb_strlen($trimmed, 'UTF-8')) > $usableBudget) {
            return '';
        }

        $this->promptUsed += mb_strlen($trimmed, 'UTF-8');

        return $trimmed;
    }

    /**
     * Returns [messages array, knowledge_scores array [{id, score}]].
     *
     * Sections are added in priority order with per-section caps plus a global
     * usable budget of 6000 chars (8000 total minus 2000 reserved for response).
     */
    private function buildInitialMessages(AgentJob $job): array
    {
        $this->promptUsed = 0; // reset budget for this run
        $messages = [];
        $knowledgeScores = [];
        $contextSegments = []; // folded into the (cached) system prompt, not chat turns

        // Governed skill selection: exactly one canonical manifest, compatible
        // with this agent, is loaded by stable ID. It no longer competes in a
        // global `agent-skills` top-5 where another agent's prose could win.
        $skill = KnowledgeBase::withoutGlobalScopes()
            ->whereNull('business_id')
            ->where('category', 'agent-skills')
            ->where('title', 'Agent Skills: '.ucfirst($this->agentType))
            ->latest('updated_at')
            ->first();

        if ($skill) {
            preg_match('/^VERSION:\s*(\S+)/mi', (string) $skill->content, $versionMatch);
            $version = $versionMatch[1] ?? 'unknown';
            $manifest = $this->iterationEngine->sanitizeForPrompt((string) $skill->content);
            $trimmed = $this->addSection('rag', "[GOVERNED AGENT SKILL {$skill->id} v{$version}]\n{$manifest}");
            if ($trimmed !== '') {
                $contextSegments[] = $trimmed;
                $knowledgeScores[] = [
                    'id' => $skill->id,
                    'score' => 1.0,
                    'category' => 'agent-skills',
                    'skill_id' => 'agent.'.$this->agentType,
                    'skill_version' => $version,
                ];
            }
        } else {
            throw new \RuntimeException(
                "Required governed manifest agent.{$this->agentType} is not deployed. Run AgentSkillsSeeder."
            );
        }

        // ── 1. RAG context (filtered by similarity threshold, deduplicated) ──
        // Unified memory retrieval: vector-first (cheap ANN, tenant + shared),
        // PageIndex/ILIKE fallback only when vector hits are thin. Replaces the
        // per-run PageIndex LLM reasoning call once the embedding store is warm.
        $rawContext = app(ContextAssembler::class)
            ->retrieve($job->business_id, $job->instruction, 5, $this->getRagCategories());
        $seen = [];
        $usedChunks = [];

        foreach ($rawContext as $item) {
            $similarity = $item['similarity'];

            // PageIndex returns null similarity (reasoning-based, not scored).
            // Only apply the threshold filter for legacy vector results (non-null).
            if ($similarity !== null && (float) $similarity < $this->ragThreshold) {
                continue;
            }

            $hash = md5(mb_substr($item['content'] ?? '', 0, 200, 'UTF-8'));
            if (isset($seen[$hash])) {
                continue;
            }
            $seen[$hash] = true;

            $usedChunks[] = $item;
            if (! empty($item['id'])) {
                // Gate 5, G5-3/ADR-0005 decision 3 — category is the closest
                // proxy this codebase has today to "which skill was selected"
                // (agent-skills manifests ARE category='agent-skills' rows):
                // was previously dropped here, so AgentStep::knowledge_scores
                // could prove WHAT was retrieved but not what KIND of
                // guidance it was.
                $knowledgeScores[] = [
                    'id' => $item['id'],
                    'score' => $similarity !== null ? round((float) $similarity, 4) : 1.0,
                    'category' => $item['category'] ?? null,
                ];
            }
        }

        if (! empty($usedChunks)) {
            $contextText = "[KNOWLEDGE CONTEXT — ranked by relevance]\n\n";
            foreach ($usedChunks as $i => $item) {
                $num = $i + 1;
                $title = $item['title'] ?? 'Unknown';
                $category = $item['category'] ?? 'general';
                $score = $item['similarity'] !== null
                    ? 'Score: '.round((float) $item['similarity'], 2)
                    : 'Relevance: HIGH';
                $sanitized = $this->iterationEngine->sanitizeForPrompt($item['content'] ?? '');
                $contextText .= "{$num}. [Source: {$title} | Category: {$category} | {$score}]\n   {$sanitized}\n\n";
            }
            $trimmed = $this->addSection('rag', $contextText);
            if (! empty($trimmed)) {
                $contextSegments[] = $trimmed;
            }
        }

        // ── 2. Evidence-linked patterns for THIS client ───────────────────
        // Scoped to the tenant (plus platform-wide) and expiring: the previous
        // implementation derived patterns by agent_type across every client, so
        // one client's winning hooks were taught to another client's agents.
        // Each line now carries its sample size, effect and confidence so the
        // model can weigh it instead of obeying it.
        $patterns = app(PatternDistiller::class)
            ->activeFor($this->agentType, $job->business_id);

        if (! empty($patterns)) {
            $trimmed = $this->addSection('patterns', $patterns);
            if (! empty($trimmed)) {
                $contextSegments[] = $trimmed;
            }
        }

        // ── 4. Campaign context: inject prior campaign work ───────────────
        if (! empty($job->campaign_id)) {
            $rawCampaignCtx = $this->campaignContext->getCampaignContext($job->campaign_id);
            if (! empty($rawCampaignCtx)) {
                $campaignCtx = $this->iterationEngine->sanitizeForPrompt($rawCampaignCtx);
                $trimmed = $this->addSection('campaign', $campaignCtx);
                if (! empty($trimmed)) {
                    $contextSegments[] = "[CAMPAIGN HISTORY — ensure continuity with prior work]\n".$trimmed;
                }
            }
        }

        // ── 5. Failure context (retry awareness — max 3 most recent failures) ──
        $failedSteps = AgentStep::where('agent_job_id', $job->id)
            ->where(function ($q) {
                $q->where('tool_success', false)->orWhere('status', 'failed');
            })
            ->orderByDesc('created_at')
            ->limit(3)
            ->get();

        if ($failedSteps->isNotEmpty()) {
            $failureLines = [];
            foreach ($failedSteps as $step) {
                $rawError = $step->tool_error ?? $step->thought ?? 'Unknown error';

                // Strip file paths and Laravel exception class names to reduce noise
                $cleaned = preg_replace('/\/[a-zA-Z0-9_.\/]+\.[a-zA-Z]+/', '[path]', $rawError);
                $cleaned = preg_replace('/[A-Z][a-zA-Z]+Exception/', '[Exception]', $cleaned ?? $rawError);
                $cleaned = preg_replace('/App\\\\[A-Za-z\\\\]+/', '[Class]', $cleaned ?? $rawError);
                $cleaned = trim($cleaned ?? $rawError);

                // Summarize with actionable hint instead of raw dump
                $reason = mb_substr($cleaned, 0, 80, 'UTF-8');
                $hint = match (true) {
                    str_contains(strtolower($reason), 'timeout') => 'Retry with smaller input or fallback.',
                    str_contains(strtolower($reason), 'rate limit') => 'Wait before retrying.',
                    str_contains(strtolower($reason), '404') => 'Resource not found, verify input.',
                    default => 'Review input and retry.',
                };
                $failureLines[] = "- {$step->action} failed ({$reason}). {$hint}";
            }
            $failureContext = "[PREVIOUS ATTEMPT FAILURES — avoid repeating these mistakes]\n"
                .implode("\n", $failureLines);
            $trimmed = $this->addSection('failures', $failureContext);
            if (! empty($trimmed)) {
                $contextSegments[] = $trimmed;
            }
        }

        // ── Fold all context into the (cached) system prompt instead of emitting
        // throwaway user/assistant ACK pairs. This removes ~300-500 tokens of
        // "I have reviewed…" filler that was re-sent on EVERY loop step, and lets
        // Anthropic prompt caching cover the whole stable context prefix (it no
        // longer lives in the mutating messages array). Provider-agnostic: OpenAI
        // and Gemini receive it as the system message all the same.
        if (! empty($contextSegments)) {
            $this->systemPrompt .= "\n\n# CONTEXT FOR THIS TASK\n"
                ."Use the information below to inform your work. Do not repeat it back verbatim.\n\n"
                .implode("\n\n", $contextSegments);
        }

        // ── The actual instruction — the only chat turn we open with ──
        $messages[] = ['role' => 'user', 'content' => $job->instruction];

        return [$messages, $knowledgeScores];
    }

    private function buildAssistantMessage(array $response): array
    {
        if ($this->provider === 'anthropic') {
            return ['role' => 'assistant', 'content' => $response['content']];
        }

        return [
            'role' => 'assistant',
            'content' => $response['choices'][0]['message']['content'] ?? null,
            'tool_calls' => $response['choices'][0]['message']['tool_calls'] ?? [],
        ];
    }

    private function buildToolResultMessage(array $toolResults): array
    {
        if ($this->provider === 'anthropic') {
            $content = array_map(fn ($r) => [
                'type' => 'tool_result',
                'tool_use_id' => $r['tool_call_id'],
                'content' => $r['content'],
            ], $toolResults);

            return ['role' => 'user', 'content' => $content];
        }

        return [
            'role' => 'tool',
            'content' => json_encode($toolResults),
        ];
    }

    // ─── Response Parsing ─────────────────────────────────────────

    private function extractToolCalls(array $response): array
    {
        if ($this->provider === 'anthropic') {
            $toolUses = [];
            foreach ($response['content'] ?? [] as $block) {
                if ($block['type'] === 'tool_use') {
                    $toolUses[] = [
                        'id' => $block['id'],
                        'name' => $block['name'],
                        'arguments' => $block['input'],
                    ];
                }
            }

            return $toolUses;
        }

        $toolCalls = $response['choices'][0]['message']['tool_calls'] ?? [];

        return array_map(fn ($tc) => [
            'id' => $tc['id'],
            'name' => $tc['function']['name'],
            'arguments' => json_decode($tc['function']['arguments'], true) ?? [],
        ], $toolCalls);
    }

    private function extractText(array $response): string
    {
        if ($this->provider === 'anthropic') {
            foreach ($response['content'] ?? [] as $block) {
                if ($block['type'] === 'text') {
                    return $block['text'];
                }
            }

            return '';
        }

        return $response['choices'][0]['message']['content'] ?? '';
    }

    private function extractThought(array $response): ?string
    {
        if ($this->provider === 'anthropic') {
            foreach ($response['content'] ?? [] as $block) {
                if ($block['type'] === 'text' && ! empty($block['text'])) {
                    return Str::limit($block['text'], 500);
                }
            }
        }

        return null;
    }

    private function convertToolsForAnthropic(array $openAiTools): array
    {
        return array_map(fn ($tool) => [
            'name' => $tool['function']['name'],
            'description' => $tool['function']['description'],
            'input_schema' => $tool['function']['parameters'],
        ], $openAiTools);
    }

    // ─── History Management ───────────────────────────────────────

    /**
     * Compress the oldest history pairs to prevent unbounded context growth.
     *
     * Replaces the oldest 4 assistant+tool message pairs with a single
     * [COMPRESSED HISTORY] summary, keeping the initial context messages intact.
     */
    private function compressHistory(array &$messages, string $traceId): void
    {
        // Keep first N messages (initial context injections) + last pair in place.
        // Only compress middle history pairs.
        //
        // $initialCount used to be a COUNT of user/assistant-role messages,
        // used directly as an array_slice/array_splice OFFSET. Once tool
        // calls start appearing, the array also contains role='tool'
        // messages (skipped by this count but still occupying array slots),
        // so the count stops matching the true array position — the
        // "preserved initial block" boundary landed at the wrong index and
        // could fall strictly between an assistant tool-call message and
        // the tool-result message answering it. Track the ACTUAL array
        // index instead of the role-filtered count.
        $initialCount = 0;
        $boundaryIndex = null;
        foreach ($messages as $idx => $msg) {
            if (isset($msg['role']) && in_array($msg['role'], ['user', 'assistant'], true)) {
                $initialCount++;
            }
            if ($initialCount >= 6) {
                $boundaryIndex = $idx + 1;
                break;
            }
        }

        if ($boundaryIndex === null) {
            return; // never reached 6 qualifying messages — nothing safe to compress yet
        }

        $compressible = array_slice($messages, $boundaryIndex, -2); // preserve last pair
        if (count($compressible) < 4) {
            return; // not enough history to compress
        }

        $pairsToCompress = array_slice($compressible, 0, 4);

        // Belt-and-braces: even with the correct boundary, refuse to compress
        // this cycle rather than risk splitting a tool call from its result —
        // a message with role='tool', or an assistant message carrying
        // tool_calls, must never end up on either edge of the compressed
        // slice or immediately after it.
        $touchesToolBoundary = fn (array $m): bool => ($m['role'] ?? null) === 'tool' || ! empty($m['tool_calls']) || ! empty($m['tool_call_id']);

        $afterSlice = $messages[$boundaryIndex + 4] ?? null;
        if ($touchesToolBoundary($pairsToCompress[0])
            || $touchesToolBoundary(end($pairsToCompress))
            || ($afterSlice && $touchesToolBoundary($afterSlice))
        ) {
            Log::debug('BaseAgent: skipping history compression — would split a tool call/result pair', ['trace_id' => $traceId]);

            return;
        }

        $summaryText = '';
        foreach ($pairsToCompress as $m) {
            $content = is_array($m['content'])
                ? json_encode($m['content'])
                : ($m['content'] ?? '');
            $summaryText .= "[{$m['role']}]: ".mb_substr((string) $content, 0, 300, 'UTF-8')."\n";
        }

        try {
            $prompt = "Summarise these agent interaction steps into one concise paragraph (max 150 words) preserving key decisions and results:\n\n{$summaryText}";
            $summary = $this->aiRouter
                ? $this->aiRouter->complete($prompt, 'gpt-4o-mini', 200, 0.0)
                : mb_substr($summaryText, 0, 400, 'UTF-8');

            $summaryMessage = ['role' => 'user', 'content' => "[COMPRESSED HISTORY]\n{$summary}"];
            $ackMessage = ['role' => 'assistant', 'content' => 'Understood — I have the prior context summary.'];

            // Replace the first 4 compressible messages with the summary pair
            array_splice($messages, $boundaryIndex, 4, [$summaryMessage, $ackMessage]);

            Log::debug('BaseAgent: history compressed', [
                'trace_id' => $traceId,
                'agent' => $this->agentType,
                'messages_after' => count($messages),
            ]);
        } catch (\Throwable $e) {
            Log::warning('BaseAgent: history compression failed — continuing without compression', [
                'trace_id' => $traceId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    // ─── Cross-job Memory ─────────────────────────────────────────

    /**
     * Extract and persist key learnings from this job into the shared knowledge base.
     * These feed back into RAG context for future agent runs via the 'agent-skills' category.
     */
    private function persistSessionLearnings(AgentJob $job, string $result, int $steps): void
    {
        if (empty($result) || $steps < 2) {
            return; // Not enough signal to learn from
        }

        try {
            $prompt = <<<PROMPT
You are summarising the key learnings from a completed {$this->agentType} agent job.
Job instruction: {$job->instruction}
Job result (excerpt): {excerpt}
Steps taken: {$steps}

Extract exactly 3 concise, reusable learnings that would help future {$this->agentType} agents do better work.
Format as a JSON array: ["learning 1", "learning 2", "learning 3"]
Each learning must be a single sentence under 100 characters.
Respond with ONLY the JSON array.
PROMPT;
            $excerpt = mb_substr($result, 0, 500, 'UTF-8');
            $prompt = str_replace('{excerpt}', $excerpt, $prompt);

            $raw = $this->aiRouter
                ? $this->aiRouter->complete($prompt, 'gpt-4o-mini', 250, 0.0)
                : null;

            if (empty($raw)) {
                return;
            }

            $clean = trim(preg_replace('/^```(?:json)?\s*/i', '', preg_replace('/\s*```$/i', '', trim($raw))));
            $learnings = json_decode($clean, true);

            if (! is_array($learnings) || empty($learnings)) {
                return;
            }

            $content = implode("\n", array_map(fn ($l, $i) => ($i + 1).". {$l}", $learnings, array_keys($learnings)));
            $this->knowledge->store(
                title: "Agent Learning: {$this->agentType} — ".now()->toDateString(),
                content: $content,
                tags: [$this->agentType, 'auto-learned', "job:{$job->id}"],
                category: 'agent-skills',
                source: "agent_job:{$job->id}",
                // Tenant-scoped — a learning distilled from one client's job
                // outcomes is not automatically true for another client. Same
                // leak class the P2.7 audit fixed for LearnedPattern, but that
                // fix never reached this separate KnowledgeBase write path.
                businessId: $job->business_id,
            );

            Log::debug('BaseAgent: session learnings persisted', [
                'job_id' => $job->id,
                'agent_type' => $this->agentType,
                'learnings' => count($learnings),
            ]);
        } catch (\Throwable $e) {
            Log::warning('BaseAgent: failed to persist session learnings', [
                'job_id' => $job->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    // ─── Helpers ──────────────────────────────────────────────────

    private function recordStep(
        AgentJob $job,
        int $stepNumber,
        string $action,
        ?string $thought,
        array $parameters,
        mixed $result,
        int $tokensUsed,
        int $latencyMs,
        array $knowledgeScores = [],
        bool $fromCache = false,
        ?bool $toolSuccess = null,
        ?string $toolError = null,
    ): void {
        try {
            $chunkIds = array_column($knowledgeScores, 'id');

            AgentStep::create([
                'task_id' => null,
                'agent_job_id' => $job->id,
                'step_number' => $stepNumber,
                'agent_name' => $this->agentType,
                'action' => $action,
                'thought' => $thought,
                'parameters' => $parameters,
                'result' => is_string($result) ? ['output' => $result] : (array) $result,
                'knowledge_chunks_used' => empty($chunkIds) ? null : $chunkIds,
                'knowledge_scores' => empty($knowledgeScores) ? null : $knowledgeScores,
                'from_cache' => $fromCache,
                'tool_success' => $toolSuccess,
                'tool_error' => $toolError,
                'status' => ($toolSuccess === false) ? 'failed' : 'completed',
                'tokens_used' => $tokensUsed,
                'latency_ms' => $latencyMs,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to record agent step', [
                'trace_id' => $job->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function extractTokensUsed(array $response): int
    {
        if (isset($response['usage']['input_tokens'])) {
            return ($response['usage']['input_tokens'] ?? 0) + ($response['usage']['output_tokens'] ?? 0);
        }

        return $response['usage']['total_tokens'] ?? 0;
    }

    private function enforceRateLimit(string $traceId, ?string $businessId): void
    {
        // Tenant-scoped so one client's volume can never throttle another's —
        // AGENT_*_RATE_LIMIT exists to cap a single runaway job/tenant, not to
        // create a shared budget that turns into a noisy-neighbor problem the
        // moment a second tenant is added.
        $key = "agent_rate:{$this->agentType}:{$businessId}:".date('YmdHi');
        $current = (int) Cache::get($key, 0);

        if ($current >= $this->rateLimitPerMinute) {
            $retryAfter = max(1, 60 - (int) date('s'));
            Log::warning('Agent rate limit reached, releasing job', [
                'trace_id' => $traceId,
                'agent' => $this->agentType,
                'retry_after' => $retryAfter,
            ]);
            throw new RateLimitException($retryAfter, $this->agentType);
        }

        Cache::put($key, $current + 1, 120);
    }

    /**
     * Infer the output type from the agent type for GeneratedOutput storage.
     */
    private function inferOutputType(): string
    {
        return match ($this->agentType) {
            'content' => 'content',
            'marketing' => 'campaign',
            'growth' => 'report',
            'hiring' => 'analysis',
            'media' => 'creative',
            'knowledge' => 'strategy',
            default => 'content',
        };
    }

    protected function notifyUser(AgentJob $job, string $message): void
    {
        if (! $job->chat_id) {
            return;
        }

        try {
            // Every other outbound Telegram call site (CommandHandler,
            // ProcessCampaignRequest, SendCalendarApprovalCardJob, ...) binds
            // the tenant's own bot via forBusiness() before sending. This was
            // the one that didn't — it sent through the raw injected
            // TelegramBotService, whose token is config('agents.telegram.token')
            // (a plain env fallback, not ApiCredentialService's DB-first
            // lookup). For any tenant that configured their own bot via the
            // BYO-bot dashboard flow, every agent start/complete/fail
            // notification was silently sent through the wrong bot token —
            // the owner never saw it, with nothing logged as owner-visible.
            $bot = $job->business_id
                ? $this->telegram->forBusiness(Business::findOrFail($job->business_id), $this->credentials)
                : $this->telegram;

            $bot->sendMessage($job->chat_id, $message);
        } catch (\Throwable $e) {
            Log::warning('Failed to notify user', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Format tool result as JSON string for AI context.
     */
    protected function toolResult(bool $success, mixed $data, ?string $error = null): string
    {
        return json_encode([
            'success' => $success,
            'data' => $data,
            'error' => $error,
        ]);
    }
}
