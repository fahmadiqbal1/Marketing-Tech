# Operator's Tour: Running a Multi-Client AI Marketing Agency

> Audit date: 2026-08-03  
> Perspective: a senior head of marketing operating several client businesses with minimal staff  
> Purpose: explain how the platform actually works, show how modules connect, assess its agent harness, and define the shortest route to launch readiness
>
> **Status note (2026-08-20, Gate 7/G7-7):** this document is the original audit that drove the
> 8-gate remediation plan — it is a **historical snapshot**, not current state. The "6.1/10,
> strong controlled beta" verdict and the specific blockers below (two orchestration paths,
> inconsistent tenant identity, placeholder execution adapter, `sleep(3)` polling, fragmented
> verification, a global-per-tool circuit breaker, Docker-only tests) have all been addressed by
> Gates 0-7 of `docs/readiness-register.md` (`docs/adr/0001`-`0005`) — see that register for the
> current, itemized, DONE/PARTIAL/OPEN state of every finding, including this document's own.
> A full narrative rewrite of this tour reflecting post-remediation state is deliberately **not**
> done in this pass — it is a genuinely separate writing task, on the order of the original
> audit's own size, not a quick edit, and is better done with its own dedicated attention than
> appended hastily at
> the end of an already-large session. Read the register for truth; read this file for the
> reasoning that led here.

## Executive verdict

Marketing Tech already contains most of the machinery of an AI-operated agency: multi-tenant client records, brand onboarding, specialist agents, queued work, campaign concepts, content calendars, human approvals, social publishing, hiring, knowledge retrieval, performance ingestion, learning, retries, supervision, and operator alerts.

The product is not yet one coherent operating system. It is a capable collection of three partially overlapping systems:

1. the **agency operating layer** — admin, client onboarding, dashboard, Telegram, campaigns, calendar, approvals, social accounts, and hiring;
2. the **agent execution layer** — `AgentOrchestrator`, specialist agents, `BaseAgent`, tools, queues, memories, and outputs;
3. the **workflow/intelligence layer** — two workflow paths, skills, context graph, iteration engine, supervisor, experiments, metrics, and lessons.

The next-generational upgrade is not adding another agent. It is joining these layers into a single, observable client-goal loop:

**client goal → strategy → portfolio plan → approved production → distribution → measured business outcome → diagnosis → next action**.

Current overall launch-readiness score: **6.1/10 — strong controlled beta, not yet safe for unattended multi-client operation**.

The most important blockers are:

- two orchestration paths with different lifecycle guarantees;
- tenant identity is not carried consistently through workflows and DAG jobs;
- the full state machine's execution adapter is a placeholder, so “execution” can complete without performing the promised external action;
- workflow task execution polls with `sleep(3)`, tying up queue workers;
- verification is fragmented across prompts, tool schemas, moderation, tests, and approval screens rather than expressed as one policy-driven verification interface;
- the circuit breaker exists, but it is global per tool, has no half-open probe, and can allow one client's failure to block every client;
- tests require Docker service hostnames and two feature suites are quarantined, so the local release signal is incomplete.

## The operator's story

### Monday: open the agency, not six separate client accounts

The operator starts at `/admin`. Every client is a `Business` tenant. From the operator console they create the business and owner, set the plan, add staff, configure the brand voice, rescan the client's website, set a careers domain, inspect onboarding readiness, and impersonate the client to enter its workspace.

This is the correct agency model: clients do not need to self-register, and staff are attached to a business. The working day should begin with a portfolio command centre answering five questions across all clients:

1. What needs approval today?
2. What is scheduled in the next 24 hours?
3. Which campaigns are underperforming or overspending?
4. Which integrations, queues, or workflows are unhealthy?
5. Which client needs a strategic decision from the operator?

The code has much of the underlying data, but the UI still makes the operator enter individual tenant workspaces for the full picture. `/admin` is primarily tenant administration, while `/dashboard` is primarily one-client execution. The missing product surface is an **agency portfolio cockpit** with cross-client priorities and exceptions.

### Client onboarding: build a usable client brain

For a new client, the operator should complete an onboarding contract, not merely fill a profile:

- business identity, products, locations, audiences, differentiation, offers, prices, proof, and prohibited claims;
- brand voice, visual rules, CTA policy, legal/compliance constraints, and approval authority;
- connected social accounts and credentials;
- website and knowledge ingestion;
- objectives, KPIs, attribution rules, budget limits, and reporting cadence;
- campaign calendar, channel roles, content pillars, and service-level expectations.

Today, `BusinessProfileService`, website understanding jobs, `BrandBrainService`, `KnowledgeBase`, the context graph, vector retrieval, settings, social credential providers, and onboarding views cover substantial pieces of this. The important connection is that `BaseAgent::buildInitialMessages()` retrieves tenant-scoped memory and injects brand/business context before an agent acts.

What is missing is a formal **Client Readiness Gate**. A client should not enter autonomous mode until the system can prove that required facts, credentials, approval policy, KPI definitions, and budgets are present. “Onboarded” should be a versioned capability status, not a one-time form completion.

### Strategy: turn a request into a measurable campaign brief

The operator can issue work from Telegram, the dashboard, or an agent API. Free text is classified by `AgentOrchestrator` into Marketing, Content, Media, Hiring, Growth, or Knowledge. For richer work, the full workflow engine can retrieve context, ask an AI planner for one to five tasks, execute agents/skills/media, review outputs, seek approval, observe, and learn.

A high-quality campaign request should produce a canonical `CampaignBrief`:

- client and campaign identity;
- business objective and measurable target;
- audience and insight;
- offer, promise, proof, and constraints;
- channel plan and funnel stage;
- content deliverables and creative hypothesis;
- budget, dates, owner, approval policy, and stop conditions;
- measurement plan and source-of-truth metrics.

The current planner returns generic task JSON. Campaign, workflow, content, experiment, and agent-job records are linked in places, but there is no single typed brief that all modules consume. This is why modules can work individually while the overall strategic intent becomes diluted between prompts and records.

### Production: specialists operate as one department

The specialist model is sensible:

| Module | Department role | Main input | Main output | Downstream consumer |
|---|---|---|---|---|
| Marketing agent | campaign lead | campaign brief + client context | strategy, campaign, ads/email actions | Content, Media, Campaign service |
| Content agent | copy/content studio | brief + brand voice + platform rules | drafts and variations | Content calendar, approval queue |
| Media agent | creative production | asset brief or upload | processed/generated assets | Content item/calendar, distribution |
| Growth agent | performance analyst | metrics + experiments | diagnosis, experiment/report | operator, next campaign decision |
| Knowledge agent | research librarian | sources and retrieval request | knowledge and graph records | every agent's context assembly |
| Hiring agent | recruitment department | role brief + applicants | job post, scores, outreach, stages | careers site, candidate pipeline |
| Skills registry | standard operating procedures | named skill + typed input | bounded specialist result | task runner or agent |
| MCP registry | external capability bus | server, tool, arguments | external result | calling agent/task |

`BaseAgent` supplies the common execution loop. It renders prompts, injects client context and proven patterns, calls the chosen model, executes tool calls, records every step, compresses history, enforces step limits, validates configured output contracts, saves results, persists learnings, and notifies the user.

The major operating weakness is that agents share tools but not a universal artifact contract. A strategy should create a typed brief; copy should create a typed draft; media should attach a typed asset; review should issue a verification report; publishing should create a receipt; measurement should create an observation. Free-form strings should be the display layer, not the system's internal handoff format.

### Approval: the operator manages exceptions, not every keystroke

Campaign concepts and content-calendar items can be accepted, improved, denied, approved, rejected, and published. Telegram approval cards and web actions are valuable because the operator can work from either channel. The social scheduler only publishes moderation statuses that are approved or auto-approved, and auto-posting/dry-run flags provide rollout control.

Approval should become risk-based:

- **low risk**: pre-approved evergreen content inside brand and compliance rules can auto-approve;
- **medium risk**: new creative, offer, or audience requires one operator approval;
- **high risk**: paid budget changes, regulated claims, account permissions, bulk actions, or destructive changes require explicit preview and approval;
- **critical risk**: never autonomous; require two-person approval or remain disabled.

At present approval logic lives in several places (`WorkflowStateMachine`, campaign approval services, hiring approval, calendar moderation, Telegram callbacks). A single `PolicyDecision` should decide whether an action is allowed, requires approval, or is denied, and should record the reason and policy version.

### Distribution: the calendar is the operational source of truth

The intended social loop is:

`Campaign concept` → accept → `ContentCalendar` drafts → enrich/self-check → approval card → approved calendar item → scheduled dispatcher → platform adapter → publish receipt → metrics fetch.

`SocialPlatformService` acts as the platform factory and common rate-limit layer. Platform services cover Instagram, X/Twitter, LinkedIn, Facebook, TikTok, YouTube, Threads, Bluesky, and Mastodon. The scheduler checks account health, refreshes tokens, dispatches scheduled posts, and polls asynchronous publishing where needed.

This is close to a real agency production line. It still needs:

- an idempotency key per publish attempt to prevent duplicate posts after retries;
- a normalized `PublishReceipt` containing platform post ID, URL, account, timestamps, attempt, and provider response;
- asset/channel compatibility checks before approval;
- timezone and campaign-flight validation per client;
- per-account and per-tenant circuit breakers, not only a global tool breaker;
- reconciliation jobs that compare calendar state with platform truth;
- an operator-visible exception queue for partial multi-platform success.

### Measurement: distinguish activity from marketing outcomes

`FetchSocialMetrics` feeds content performance. `IterationEngineService` records variations, selects winners after minimum evidence, derives strong hooks/formats, computes tool reliability, and feeds patterns back into prompts. Experiments and `BudgetAllocator` add optimization machinery. `BrandBrainService`, strategic learning, lessons, and context graph persistence aim to make future work smarter.

This closes a content-performance loop, but not yet a complete marketing loop. Impressions, clicks, and engagement are useful signals; a head of marketing also needs leads, qualified leads, pipeline value, revenue, CAC, ROAS, retention, and incrementality. The platform needs a normalized **Outcome Ledger** joining campaign → content → platform post/ad → click/session → lead → conversion/revenue, with confidence and attribution model recorded.

Without that ledger, “winner” can mean the best-performing post rather than the campaign that best advanced the client's business objective.

### Friday: the agency learns and plans the next week

The scheduler mines failures into lessons, deduplicates knowledge, refreshes social metrics, analyzes experiments, and plans the weekly calendar. The ideal Friday review is generated per client and across the portfolio:

- objective versus actual outcome;
- what shipped and what failed;
- winners, losers, and confidence level;
- spend, AI cost, and operator time;
- risks and expiring credentials;
- recommended next actions with expected upside;
- decisions awaiting approval.

The system can assemble parts of this report, but a durable `WeeklyOperatingReview` artifact and cross-client roll-up are missing. This is a high-value agency deliverable and the natural home for human strategic judgment.

## Current system layout

```text
Operator / staff / client
        |
        +-- Admin console --------> Business tenant, users, brand, readiness
        +-- Client dashboard -----> campaigns, content, social, hiring, knowledge
        +-- Telegram -------------> commands, free text, approvals, alerts
        +-- Agent API ------------> direct jobs or DAG workflows
        |
        v
Intake and orchestration
        +-- AgentOrchestrator ----> direct AgentJob / fast agent DAG
        +-- WorkflowDispatcher ---> full WorkflowStateMachine
                                      intake -> context -> plan -> tasks
                                      -> review -> approval -> execute
                                      -> observe -> learn
        |
        v
Execution harness
        BaseAgent -> AI router/model -> native tool / skill / MCP tool
             |             |               |
             |             |               +-> external systems
             |             +-> structured step history
             +-> tenant context, campaign context, failure lessons
        |
        v
Agency artifacts
        Campaign -> ContentVariation / GeneratedOutput / MediaAsset
                 -> ContentCalendar -> approval -> SocialPlatformService
                 -> platform publish -> ContentPerformance
        |
        v
Learning and operations
        IterationEngine -> winners, patterns, tool reliability, circuit breaker
        ContextGraph / VectorStore / BrandBrain / LessonService
        Supervisor -> stuck work, retry, dead letter, health, Telegram alert
```

## Connections between modules

### Core data spine

`Business` must be the root of every client-owned record. Users, profiles, credentials, campaigns, calendars, social accounts, knowledge, media, jobs, outputs, metrics, experiments, and workflows should all resolve back to it.

This is currently inconsistent. `AgentJob` supports `business_id`, and direct Telegram dispatch passes it. `Workflow`, however, does not expose `business_id` in its model contract; `WorkflowDispatcher` does not accept one; `WorkflowTaskRunner::runAgentTask()` calls the orchestrator without one; and the fast DAG creates `AgentJob` records without one. That can strip tenant context from workflow-driven work and is a serious multi-client reliability gap.

### Orchestration split

There are two paths:

| Path | Entry | Lifecycle | Completion behavior |
|---|---|---|---|
| Full state machine | `WorkflowDispatcher` / `ProcessWorkflowJob` | context, planning, task execution, review, approval, execution, observation, learning | strong lifecycle design, but executor currently returns `null` |
| Fast agent DAG | `AgentOrchestrator::dispatchWorkflow` / `RunAgentJob::advanceWorkflowDag` | dependency-linked agent jobs | efficient parallel DAG, but bypasses full review/approval/observation/learning |

These should be merged. The state machine should own lifecycle and policy; a DAG scheduler should be its task-execution strategy. There should be one workflow record, one transition model, and one completion definition.

### Context and learning

`BaseAgent` uses the memory assembler for tenant/shared retrieval, injects high-performing patterns from `IterationEngineService`, retrieves campaign continuity, includes recent failure context, and compresses long tool histories. Workflow planning separately uses `ContextGraphService`, and conversational Telegram context uses `ConversationMemory`.

These are useful but fragmented context planes. A single `ContextEnvelope` should declare:

- tenant and user identity;
- campaign/workflow/task identity;
- goal and acceptance criteria;
- retrieved facts with source, scope, freshness, and confidence;
- brand/policy constraints;
- recent decisions and tool receipts;
- token budget and sections omitted by compression.

### Tools and integrations

Native agent tools are defined inside agent classes/config. Skills are registered in `SkillRegistry` and executed by `SkillExecutorService`. MCP servers are stored in `McpServer`; capabilities are ingested; `McpToolService` supports stdio and HTTP/SSE-style calls; every agent receives a universal `mcp_tool` function.

The registry needs one normalized descriptor for native, skill, and MCP tools: version, owner, input schema, output schema, side-effect class, idempotency support, required permission, timeout, cost, rate limit, verification method, health, and tenant scope. Today discovery and execution exist, but governance and uniform contracts are incomplete.

### Outputs and feedback

Agent steps record thoughts/tool results, final jobs store strings, content agents create variations/outputs, campaign concepts create calendar drafts on acceptance, publishing creates external platform effects, and metric jobs populate performance. `IterationEngineService` feeds learned patterns back into later prompts.

The weakest wire is between final agent output and durable business artifact. The base class deliberately skips `GeneratedOutput` for agents without a content variation. This means useful marketing, growth, knowledge, or hiring conclusions can remain job-result strings rather than typed, queryable artifacts.

## ETCSLV harness engineering assessment

Scoring scale: 0 absent, 5 partial, 8 production-capable with gaps, 10 exemplary and proven under failure.

| Component | Score | Evidence | Principal gap |
|---|---:|---|---|
| Execution loop | 7.0 | bounded agent steps, pause/cancel checks, queue jobs, tool loop, retries, history compression, rate-limit release | two workflow loops; synchronous task polling; max-step exhaustion is saved as a completed job |
| Tool registry | 6.5 | native tool definitions, skill registry, MCP server capability ingestion, universal MCP dispatch | no unified governance schema, side-effect classification, permission policy, version pinning, or typed result requirement for every tool |
| Context manager | 7.0 | tenant vector retrieval, campaign history, learned patterns, failure context, prompt budgets, compression | multiple context systems; provenance/freshness not uniformly enforced; tenant ID can be lost in workflow paths |
| State store | 7.5 | workflows, tasks, jobs, steps, logs, outputs, artifacts, knowledge, performance and Redis operational state | inconsistent source of truth between DAG/state-machine paths; no universal checkpoint/idempotency contract; some critical state is cache-only |
| Lifecycle hooks | 5.5 | before/after run and tool hooks; workflow state handlers; scheduler and job failure callbacks | hook errors are swallowed; no typed event bus, policy hook, compensation hook, verification hook, or durable hook audit |
| Verification interface | 4.5 | tool-result shape checks, optional output contracts, prompt self-checks, moderation, human approvals, PHPUnit | optional and scattered; output is persisted/completed before contract validation; no common acceptance report or verifier registry |
| **ETCSLV total** | **6.3/10** | meaningful harness foundation | needs unification, tenant propagation, typed artifacts, and verification-before-commit |

### Agent-rot controls

The project does include important rot controls:

- maximum steps and dead-letter recording;
- pause/cancel checks;
- bounded context and periodic compression;
- tool retries and reliability history;
- failure lessons and deduplication;
- workflow/task retries and stuck-work detection;
- human approvals and moderation gates;
- model routing, cost tracking, and dry-run flags;
- social account health checks and operational alerts.

However, “rot” is also semantic: agents can complete technically while losing the original goal, using stale facts, producing unverifiable outputs, or optimizing proxy metrics. Add goal/acceptance checkpoints, provenance and freshness rules, shadow evaluations, prompt/model version tracking, regression datasets, outcome drift alerts, and automatic downgrade from autonomy to approval-only mode when quality drops.

## Circuit breaker verdict

Yes, a circuit breaker exists. `BaseAgent::executeToolWithReliability()` checks `IterationEngineService::isToolBlocked()` before execution. `recordToolOutcome()` counts consecutive failures, blocks the tool in cache after the configured threshold, and lets the cache TTL reopen it later.

Keep it, but replace it with a proper scoped state machine:

```text
CLOSED --failure threshold--> OPEN --cooldown--> HALF_OPEN
   ^                                      |          |
   +---------------- successful probe ----+          +--failed probe--> OPEN
```

Required improvements:

1. key by `tenant + provider/account + tool + operation`, with an optional global provider breaker;
2. distinguish permanent input errors from transient provider failures—4xx validation errors should not trip provider health;
3. store `closed/open/half_open`, reason, opened time, next probe, samples, and last error;
4. allow only a bounded half-open probe instead of reopening to all traffic when TTL expires;
5. expose breaker state to the operator and supervisor;
6. define safe fallbacks and prohibit fallback for irreversible actions unless idempotency is proven;
7. emit metrics and alerts when a breaker opens or repeatedly flaps;
8. test concurrency so simultaneous failures do not race the counter.

Current circuit-breaker maturity: **5.5/10**. It is real and useful, but still a cache-based fail-fast switch rather than a production-grade resilience boundary.

## Five-domain assessment

### Domain 1: Agentic Architecture & Orchestration — 6.5/10

Strengths: specialist boundaries, Horizon queues, direct and DAG dispatch, full workflow state model, retries, approval, observation/learning concepts, supervisor.

Gaps: duplicate orchestrators, missing tenant propagation, placeholder workflow executor, polling worker, no canonical campaign brief/artifact protocol, incomplete compensation and idempotency.

### Domain 2: Tool Design & MCP Integration — 6.5/10

Strengths: native tools, skills, MCP discovery and multiple transports, common dispatch path, basic result validation, reliability scoring, retries and breaker.

Gaps: universal MCP tool grants very broad access; schemas and side effects are not governed uniformly; stdio security/sandbox policy is not visible; no tool version compatibility, idempotency declaration, verifier, or per-tenant breaker.

### Domain 3: Claude Code Configuration & Workflow — 6.0/10

Strengths: root and directory `CLAUDE.md` guidance, `AGENTS.md` with GitNexus requirements, Copilot instructions, capability documentation, plans/checklists, indexed code graph.

Gaps: GitNexus refresh currently crashes with a native `Napi::Error`; documentation overlaps and can drift (`MASTER_PLAN`, `FINAL_PLAN`, two upgrade plans, production checklist, memory); no single architecture decision log; no repo-level automated documentation freshness check. This domain evaluates development-agent configuration, not runtime marketing-agent quality.

### Domain 4: Prompt Engineering & Structured Output — 6.0/10

Strengths: detailed role prompts, prompt templates, JSON-mode routing/planning, brand/language injection, context budgets, self-critique instructions, tool definitions, optional output contracts.

Gaps: central outputs remain strings; plan schema is prompt-described rather than rigorously validated; output contracts are optional; final output is marked completed and persisted before validation; prompt versions/evaluation scores are not first-class release artifacts; long prompts risk instruction conflict.

### Domain 5: Context Management & Reliability — 5.5/10

Strengths: tenant-scoped vector memory in direct jobs, shared/tenant scopes, campaign context, conversation memory, context graph, compression, cache, queue retries, dead letters, supervisor, health checks.

Gaps: workflow tenant loss is a critical issue; context systems are fragmented; full test run is environment-bound; two suites are quarantined; blocking polling reduces queue reliability; dead-letter implementations are split; no end-to-end provenance/freshness contract or restore/replay test.

### Combined score

| Domain | Score |
|---|---:|
| Agentic Architecture & Orchestration | 6.5 |
| Tool Design & MCP Integration | 6.5 |
| Claude Code Configuration & Workflow | 6.0 |
| Prompt Engineering & Structured Output | 6.0 |
| Context Management & Reliability | 5.5 |
| **Overall** | **6.1/10** |

## Test evidence and confidence

Audit evidence included live source inspection, GitNexus process/symbol queries, route/tool mapping, and a PHPUnit unit-suite attempt.

- GitNexus reported 4,171 symbols, 11,544 relationships, and 300 flows, but its index was two commits stale. The required refresh (`npx gitnexus analyze`) crashed with an uncaught native `Napi::Error`. Graph results were therefore checked against source.
- `vendor/bin/phpunit --testsuite Unit` discovered 30 tests. Fourteen tests completed successfully (20 assertions); 16 database-backed tests errored before their assertions because `phpunit.xml` expects the Docker hostname `postgres`, which was unavailable from the host shell. This is an environment failure, not evidence that those 16 behaviors are defective.
- `DashboardApiTest.php` and `SocialCalendarTest.php` are explicitly excluded because they predate authentication and tenant-scope changes. That is acknowledged test debt in two important launch areas.

Audit confidence: **high for static architecture and wiring, medium for runtime behavior, low for production throughput/failure recovery until the Docker-backed suite and resilience tests run cleanly**.

## What is missing from the product workflow

1. **Agency portfolio command centre** — cross-client approvals, health, budget, performance, deadlines, and exceptions.
2. **Canonical campaign brief** — one typed strategic contract shared by campaign, agents, calendar, ads, experiment, and reporting modules.
3. **Unified workflow engine** — state machine lifecycle with DAG scheduling, not two competing completion paths.
4. **Tenant execution envelope** — immutable tenant/user/campaign/workflow identity passed through every queue job, tool, memory query, artifact, and metric.
5. **Artifact protocol** — typed briefs, drafts, assets, verification reports, approvals, publish receipts, observations, and lessons.
6. **Verification service** — deterministic, model-based, policy, compliance, brand, factuality, asset, and outcome checks behind one interface.
7. **Policy and autonomy engine** — per-client rules for what can auto-run, needs approval, or is prohibited.
8. **Outcome ledger and attribution** — connect marketing activity to leads, revenue, CAC, ROAS, and confidence.
9. **Exception operations** — one queue for failed/partial/stuck/unverified/expired work with safe retry, skip, compensate, or cancel actions.
10. **Client deliverables** — scheduled weekly performance and strategy reports with operator annotations.
11. **Capacity and portfolio planning** — budgets, queue capacity, creative volume, approval SLA, and client priority.
12. **Launch evidence pack** — clean full suite, replay/idempotency tests, tenant isolation tests, load test, backup/restore drill, and platform sandbox publishing tests.

## Optimization plan

### P0 — establish truth and prevent cross-client mistakes

1. Create one `ExecutionEnvelope` carrying `business_id`, user, campaign, workflow, task, trace, goal, policy, and idempotency key.
2. Add tenant ownership to workflows and enforce it in dispatcher, state machine, DAG jobs, tasks, outputs, logs, API queries, and tools.
3. Merge the fast DAG into the full workflow lifecycle. Keep DAG concurrency, remove its independent completion logic.
4. Replace `WorkflowTaskRunner` polling/sleep with event-driven continuation: agent completion dispatches the next workflow transition.
5. Implement real workflow executors and receipts. A workflow cannot enter observation until the external action is confirmed or explicitly simulated.
6. Move output validation before job completion, persistence, notifications, and downstream dispatch.
7. Add publish idempotency and reconciliation before enabling unattended auto-post.

Exit gate: no workflow can lose tenant scope, claim completion without a verified receipt, or duplicate an irreversible action under retry.

### P1 — make the agency operable by one person

1. Build the portfolio cockpit with cross-client priority inbox.
2. Add a unified approval centre with preview, risk level, policy reason, bulk approval, and expiry.
3. Introduce the canonical campaign brief and artifact schemas.
4. Build client readiness/autonomy levels: Draft Only, Approval Required, Guarded Auto, and Suspended.
5. Consolidate system, jobs, workflows, pipeline, Agent-OS, and intelligence into one exception-oriented Operations view.
6. Generate weekly client and portfolio operating reviews.

Exit gate: the operator can run the morning review, approvals, exceptions, and weekly strategy without visiting engineering pages or manually reconciling modules.

### P2 — create a defensible intelligence loop

1. Add the outcome ledger and CRM/analytics/ad-platform connectors.
2. Tie every variation and experiment to a hypothesis, objective metric, guardrail metric, and confidence.
3. Add verifier registry and evaluation datasets per artifact type.
4. Version prompts, models, tools, policies, context snapshots, and schemas on every run.
5. Add drift detection and automatic autonomy downgrade.
6. Upgrade the circuit breaker to scoped closed/open/half-open behavior.
7. Convert learned patterns into evidence-linked recommendations with expiry, not timeless prompt text.

Exit gate: the platform can explain not only what it did, but why, under which evidence and policy, and whether it improved the client's business outcome.

### P3 — next-generation differentiation

1. **Portfolio strategist:** reallocates operator attention and client budgets by expected value and risk.
2. **Digital marketing twin:** simulates campaign/channel scenarios before spending money.
3. **Creative supply chain:** turns one approved idea into governed platform-native variants, tracks lineage, and learns at component level.
4. **Causal learning layer:** separates correlation from incremental lift where data permits.
5. **Client-specific autonomy:** increases autonomy only after observed reliability and can revoke itself automatically.
6. **Decision journal:** records the goal, evidence, options, decision, approval, result, and lesson for every material marketing decision.

## Recommended north-star workflow

```text
Portfolio signal or operator request
    -> Client readiness + identity gate
    -> Campaign brief and measurable acceptance criteria
    -> Policy/risk decision
    -> Context envelope with cited, fresh evidence
    -> DAG plan inside one lifecycle state machine
    -> Specialist agents produce typed artifacts
    -> Verification report per artifact
    -> Human approval only where policy requires
    -> Idempotent execution and publish receipts
    -> Reconciliation with platform truth
    -> Outcome ledger and experiment analysis
    -> Evidence-linked lesson and next-best action
    -> Portfolio cockpit / weekly client report
```

## Definition of launch-ready

Do not call the platform unattended-production ready until all of the following are true:

- tenant-isolation tests prove no cross-client retrieval, tool use, output, or API leakage;
- one workflow engine owns every lifecycle transition and completion rule;
- all irreversible tools use idempotency keys and return durable receipts;
- every production output type has a required schema and verifier;
- approvals are policy-driven and auditable;
- circuit breakers are scoped and observable;
- queue workers never poll/sleep for dependent jobs;
- dead letters and partial failures are recoverable from one operator screen;
- the complete test suite, including rewritten quarantined tests, passes in CI;
- restore, replay, rate-limit, provider outage, duplicate webhook, and expired-token drills pass;
- sandbox posts succeed on every claimed social platform;
- KPI and attribution definitions are configured for each active client;
- operator runbooks cover morning review, approval, incident, credential expiry, rollback, and weekly reporting.

## Final assessment

The project has the right ambition and a surprisingly substantial foundation. Its strongest idea is the closed loop between production, publishing, performance, and learning. Its biggest danger is **false coherence**: dashboards and modules imply one operating system while lifecycle, tenant scope, outputs, verification, and completion semantics still diverge underneath.

Finalize the spine before expanding the surface. One tenant-safe workflow, one artifact protocol, one policy engine, one verification interface, one outcome ledger, and one operator cockpit will create more industry advantage than adding more models or channels. Once those are in place, the existing agents, skills, social adapters, memory, experiments, and learning services become a genuine compounding agency system rather than a collection of powerful features.
