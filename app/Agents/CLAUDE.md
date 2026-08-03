# Agent System Rules — Marketing-Tech

> Domain-specific rules for BaseAgent, ContentAgent, and IterationEngineService.
> Root rules: @../../CLAUDE.md

---

## Agent Execution Flow
```
Queue Job (RunAgentJob) → BaseAgent::run()
  → PromptTemplateService::render()   (injects {date}, {business_name}, {agent_type})
  → buildInitialMessages()            (context via ContextAssembler: pgvector-first →
                                       PageIndex/ILIKE fallback when <3 hits;
                                       context FOLDED INTO the cached system prompt,
                                       not user+assistant ACK pairs)
  → AI loop (tool calls):
    → getAllToolDefinitions()          (agent tools + universal mcp_tool)
    → callAI()                        (AIRouter → provider; Anthropic system+tools
                                       prefix cached via cache_control — do not strip)
    → executeToolWithReliability()
        → isToolBlocked()             (circuit breaker check)
        → dispatchTool()              (MCP intercept OR executeTool)
        → validateToolResult()        (schema check — UnexpectedValueException = retry)
        → recordToolOutcome()         (updates failure streak)
    → compressHistory()               (every maxHistorySteps — gpt-4o-mini summary)
  → persistSessionLearnings()         (3 key learnings → knowledge_base 'agent-skills')
  → advanceWorkflowDag()              (if workflow_id — unblocks dependent steps)
```

## Circuit Breaker — `App\Services\Reliability\CircuitBreaker` (rewritten 2026-08-03)

The real breaker is now a scoped closed → open → half-open state machine.
`IterationEngineService::isToolBlocked()` / `recordToolOutcome()` remain only as a
tool-only, tenant-less **compatibility shim** that delegates to it.

- **Scope** = `BreakerScope(tool, tenant, target, operation)`. `BaseAgent` builds it with
  `tenant: $job->business_id, target: $this->provider`. One client's expired credential no
  longer fail-fasts a tool for every other client.
- Each scope also rolls up into a **tenant-less provider breaker** (`globalKey()`) that needs
  `failureThreshold * globalMultiplier` (5 × 4 = 20) failures — that one catches a genuinely
  down provider.
- Defaults: threshold **5**, cooldown **120s**, max cooldown **1800s**, **1** half-open probe,
  state TTL 3600s. Cooldown **doubles on each reopen** (flap damping).
- `allows($scope)` is the gate and grants the probe. `isOpen($scope)` is read-only — use it for
  dashboards so you don't consume a probe.
- A success recorded while OPEN does **not** close the breaker; only a granted half-open probe does.
- `recordFailure($scope, $error, transient: false)` for permanent input/contract errors — see
  `BaseAgent::isPermanentToolError()` (UnexpectedValueException / InvalidArgumentException /
  DomainException / non-408/429 4xx). Those never count toward opening.
- Read-modify-write is serialised with `Cache::lock` — parallel workers no longer race the counter.
- State + `snapshot()` are surfaced on **/dashboard/operations**; opening/flapping emits a
  `circuit_breaker.*` SystemEvent.
- Never modify thresholds without updating this doc.

## Non-idempotent tools are never retried
`BaseAgent::nonIdempotentTools()` (default `publish_content`, `send_campaign`,
`send_outreach_email`) sets `maxRetries = 0` in `executeToolWithReliability()`. A retried
publish is a duplicate post, not a recovered one. **Extend this list whenever you add a tool
that writes to an external system.**

## Output contract is validated BEFORE completion
`BaseAgent::run()` calls `assertOutput()` *before* `status => completed`, before `storeOutput()`,
before `notifyUser()` and before the workflow advances. It used to validate ~50 lines later, so a
contract violation was only detected once the bad output had already been persisted and shipped
downstream.

## Max-steps exhaustion is a FAILURE
Hitting `maxSteps` with no final answer writes the dead letter **and sets the job `failed`**
(no exception thrown — retrying just burns the same budget). It used to be saved as `completed`,
so an agent that never reached an answer still unblocked dependent workflow steps and sent the
user a success tick. `RunAgentJob` reads the failed status and fails the workflow task from there.

## Variation Label Assumptions
Never assume variation label `A` exists. Always query the earliest/any variation for a job:
```php
ContentVariation::where('agent_job_id', $job->id)->orderBy('created_at')->value('id')
```

## New Agent Patterns (added 2026-04-27)

### History Compression
`BaseAgent::compressHistory()` is called every `maxHistorySteps` (default 8). It summarises
the oldest 4 message pairs via gpt-4o-mini (200 tokens), replacing them with a single
`[COMPRESSED HISTORY]` user message. Keeps context bounded without losing agent memory.

### Cross-Job Learning
`BaseAgent::persistSessionLearnings()` is called after every successful agent run. Extracts
3 key learnings via gpt-4o-mini and stores them in `knowledge_base` under category
`agent-skills`. These are retrieved in future runs via `getRagCategories()`.

### MCP Tool Routing
Every agent now has a universal `mcp_tool` in its tool definitions (via `baseToolDefinitions()`).
`dispatchTool()` intercepts `mcp_tool` calls and routes them via `McpToolService::execute()`.
All other tool names fall through to the agent's own `executeTool()`.

### Tool Result Validation
`BaseAgent::validateToolResult()` is called after `dispatchTool()`. Subclasses override
`getToolResultSchemas()` to declare expected keys. `\UnexpectedValueException` causes the
retry loop to re-attempt — same as a runtime exception.

### Configurable Context Budget
No more `const MAX_CONTEXT_CHARS`. Per-agent budgets come from `config/agents.php`:
- `context_budget_chars` — total chars for context building
- `context_reserved_chars` — headroom reserved for the response
Section limits are calculated proportionally at runtime.

### Prompt Templating
All system prompts use `{date}`, `{business_name}`, `{agent_type}` placeholders.
`PromptTemplateService::render()` is called in `run()` before the first AI call.
Add new placeholders by updating the `$vars` array in `BaseAgent::run()`.

### Workflow DAG
`AgentOrchestrator::dispatchWorkflow(steps, userId, chatId, name)` creates a `Workflow` +
`WorkflowTask` rows and dispatches unblocked steps immediately. `RunAgentJob::advanceWorkflowDag()`
checks for newly unblocked dependent tasks on completion. API: `POST /agent/workflows`.

---

## Tool Gating by task_type
ContentAgent social tools are gated. Tool gating order:
1. Check `$this->job->task_type` — if set, use it
2. Fall back to **LLM classification** (`classifyAsSocial()`, cached 1h) for NULL task_type
3. NULL task_type + LLM says false → return helpful error (not silent failure)

Social tools: `hashtag_strategy`, `trend_analysis`, `cross_platform_adapt`,
`create_content_calendar`, `select_hashtags`

Always-available tools: `keyword_research`, `generate_content`, `check_seo`,
`save_to_knowledge`, `search_knowledge`, `publish_content`, `repurpose_content`, `analyse_content`

## Platform/Content-Type Validation Matrix
Some platform/content_type combos are invalid. Check before saving to content_calendar:
```php
$invalid = [
    'instagram' => ['thread'],
    'twitter'   => ['reel', 'story', 'carousel'],
    'linkedin'  => ['reel', 'story'],
    'facebook'  => ['thread'],
];
```
Return a helpful validation error, not a DB constraint error.

## IterationEngine Integration Points
When ContentAgent produces output tied to a calendar entry:
1. Link `content_calendar.content_variation_id` to the variation at creation time
2. On publish: call `IterationEngineService::recordPerformance($variationId, $impressions, $clicks, $conversions, $source)`
3. Source tag: `'real'` when from live API, `'simulated'` when generated
4. RepurposeContent job uses top-performing variations — never repurpose without variation_id link

## ProcessTrends Anti-Spam Rules
- Log BEFORE acting: write SystemEvent with "Would create job for trend: {topic}" first
- Cache key `auto-trend-action:{platform}:{topic_hash}:last_run` — 12h cooldown
- All ProcessTrends-created calendar entries use `moderation_status=pending` (require human approval)
- Never auto-publish from trend analysis — always goes through pending_approval workflow
