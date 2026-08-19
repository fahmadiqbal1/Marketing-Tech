# Readiness Register — Marketing-Tech Launch Readiness

Tracks every open finding against the [2026-08-19 gate-based readiness plan](https://github.com/fahmadiqbal1/Marketing-Tech) (Gates 0–7). Findings already fixed by the earlier [remediation plan](/Users/fahmadiqbal/.claude/plans/verdict-the-platform-is-tender-wave.md) (Phases 0–6, branch `claude/master-agent-system-vjyTs`, commits `d687c84..e8ff6c7`) are marked **DONE** with their commit as exit evidence; that plan's own observation IDs (A1, H7, G3, etc.) are cross-referenced in brackets where a gate item subsumes one.

This register is a living document — update `Status` and `Exit Evidence` as work lands. Do not delete a closed row; that's the audit trail.

**Severity:** P0 = blocks any production use · P1 = must fix before broader rollout · P2 = should fix · P3 = tracked, not urgent.

---

## Gate 0 — Control baseline

| ID | Finding | Severity | Owner | Regression Test | Exit Evidence | Status |
|----|---------|----------|-------|------------------|----------------|--------|
| G0-1 | Production must stay in draft/simulation mode until Gates 1–3 land | P0 | Operator | — (config, not code) | `SOCIAL_AUTO_POST_ENABLED` defaults `false` in `.env.example` and `config/services.php` — confirmed. **Operator must verify the live VPS `.env` matches**; not verifiable from this session (no server access). | OPEN — needs operator confirmation |
| G0-2 | Unattended multi-tenant publishing must be disabled until tenant isolation (Gate 1) is proven | P0 | Operator | — | Same flag as G0-1; there is currently one real tenant, so "multi-tenant" risk is latent, not active — still confirm the flag. | OPEN — needs operator confirmation |
| G0-3 | `composer test` / test DB preflight must produce a clean baseline | P0 | Eng | `tests/Feature/ScheduledCommandsTest.php` (ran, 3/3 passing, no DB needed) | `deploy/test-preflight.sh` + `composer.json` `test`/`test:preflight` scripts (commit `df84895`). Full DB-backed suite still **unexecuted** in this sandbox (no local Postgres/Redis) — first real run is CI on push. | DONE (script) / OPEN (full-suite execution unverified) |
| G0-4 | Readiness register must exist and contain every issue below | P0 | Eng | — | This file. | DONE |
| G0-5 | Five ADRs: tenant execution envelope, content lifecycle, AI usage accounting, workflow delivery semantics, canonical skills architecture | P1 | Eng | — | `docs/adr/0001`–`0005` (this commit). | DONE |
| G0-6 | Remove stale GitNexus references | P2 | Eng | `grep -ri gitnexus` returns only historical mentions in dated planning docs, not live tooling instructions | CLAUDE.md/AGENTS.md swapped to Graphify (commit `0857efd`); `.claude/skills/gitnexus/` deleted. Historical mentions remain in `MASTER_PLAN.md`/`MEMORY.md`/`operators_tour.md` — dated project history, not instructions, left intact. | DONE |
| G0-7 | Graphify must be actually indexed/operational, or CLAUDE.md must stop claiming it is | P1 | Eng | `graphify-out/graph.json` exists and is current | Chose honesty over false completeness: running the full Graphify pipeline on this codebase dispatches dozens of parallel subagents for semantic extraction (real, non-trivial token/time cost) — not run speculatively as a side effect of the tooling swap. CLAUDE.md/AGENTS.md now explicitly say "not yet indexed" and describe it as an on-demand tool (builds lazily on first real `/graphify` invocation), matching the skill's own designed usage pattern rather than claiming a live index that doesn't exist. Codex integration (also named in this gate item) was not touched in this pass — no claim of it being operational exists anywhere to correct. | DONE (honest status, not "complete indexing") |

## Gate 1 — Tenant isolation (absolute)

| ID | Finding | Severity | Owner | Regression Test | Exit Evidence | Status |
|----|---------|----------|-------|------------------|----------------|--------|
| G1-1 | No immutable `ExecutionEnvelope`/`ExecutionContext` required at every client-facing dispatch | P0 | Eng | `tests/Unit/AgentOrchestratorTest::test_dispatch_throws_for_empty_business_id` | Fixed at the `AgentOrchestrator` boundary (commit `6ca7c87`): `dispatch()`/`dispatchFromTelegram()`/`handleFileUpload()` all require a non-empty `businessId`. `dispatchWorkflow()` — the 4th entrypoint, deliberately left nullable at the time — is now fixed too: while verifying G1-5's DB constraint would not break its only real caller, found that caller was `AgentController::createWorkflow()` behind the legacy `/agent` Studio API (`routes/agent.php`), a pre-multi-tenancy surface with no auth and no way to resolve a tenant (token-only `CheckAgentToken` middleware, no session). Per operator decision, retired outright rather than patched: `AgentController.php`, `CheckAgentToken.php`, `routes/agent.php`, `resources/views/agent/index.blade.php` deleted; `bootstrap/app.php`'s route registration and `config/agent_system.php`'s now-orphaned `access_token` key removed; the one dangling UI link (`pipeline.blade.php`) fixed. `dispatchWorkflow()` now throws on empty `businessId` like the other three. The FULL generalized `ExecutionEnvelope`-everywhere design (DB constraints, cache keys) per `docs/adr/0001` is covered by G1-5/G1-6, not this row. | DONE (all 4 orchestrator entrypoints) |
| G1-2 | `CommandHandler::dispatchToAgent()` previously omitted `businessId` on all 6 primary slash commands | P0 | Eng | `tests/Unit/AgentOrchestratorTest.php` (updated) | Fixed commit `4e914c1` [remediation A3]; parameter made genuinely required (not just conventionally passed) commit `6ca7c87`. | DONE |
| G1-3 | `Business::forTelegramChat()` full-table scan used for downstream tenant resolution; gate plan wants it removed in favor of envelope-carried identity | P1 | Eng | — | Fixed commit `6ca7c87` for the busiest path: added `TelegramBotService::getBusiness()` (single indexed PK lookup using identity already bound at the webhook boundary) and replaced all 9 `resolveBusinessForChat()` scans in `CommandHandler` + 1 in `TelegramBotService` itself. `Business::forTelegramChat()` itself is kept (still legitimately needed by `ProcessCampaignRequest`/`CampaignApprovalService`, which have no prior binding to carry identity from) — it's the *redundant downstream re-resolution* that's gone, not the helper. | DONE |
| G1-4 | Telegram chat→tenant binding used a fail-open-until-first-message bootstrap | P0 | Eng | New: pairing-code flow test | Bootstrap-to-first-sender shipped (commit `4e914c1`) as an interim fix for the fail-open vulnerability. **Owner decision (this session): replace with an expiring one-time pairing code** — not yet built. | OPEN — supersedes the interim fix |
| G1-5 | Client-owned tables allow nullable `business_id` | P1 | Eng | — (DB-level; no local Postgres in this sandbox to run a live insert-fails test, see G0-3) | Migration `2026_08_19_100007` adds `content_calendar`/`agent_jobs`: check-then-throw on existing orphans (never blind-ALTERs against unverified production data), then `NOT NULL` + `FK ... ON DELETE RESTRICT`. `agent_jobs` had **no** prior application guard at all (unlike `ContentCalendar`'s `creating` hook) — closing it required first fixing `PipelineActionController::rerunFromWinner()` (silently dropped `business_id` when spawning a follow-up job — real bug, not just a constraint gap) and `dispatchWorkflow()` (see G1-1). One test (`ArtifactProtocolTest::test_recording_a_conclusion_never_throws`) deliberately exercised a tenant-less `AgentJob` to prove `ArtifactWriter` degrades gracefully; rewritten to build an **unsaved** instance (`new AgentJob(...)` + `forceFill(['id' => ...])`) so it still exercises that behavior without attempting a now-impossible DB insert. Scope: only these 2 tables — `social_accounts`/`campaigns`/`hashtag_sets`/`candidates`/`job_postings` need the same treatment but weren't audited this pass; `knowledge_base`/`memory_embeddings` must stay nullable (intentional shared-platform-content design). | DONE (2 of ~7 client tables; rest tracked as follow-up) |
| G1-6 | Cache keys don't carry tenant ID uniformly | P2 | Eng | — | Spot-checked, not audited comprehensively. | OPEN |
| G1-7 | AI credential precedence must never fall through to another tenant's credential | P0 | Eng | Two-tenant credential-isolation test | `ApiCredentialService` + `CustomAiPlatform::resolveApiKey()` already DB-first, env-last (documented in root CLAUDE.md) — precedence order matches the gate's requirement in spirit; not adversarially tested. | PARTIAL |
| G1-8 | Authorized user IDs vs chat IDs conflated in one setting/property | P0 | Eng | `tests/Feature/TelegramApproveToPublishTest.php::test_a_chat_not_on_the_allowlist_cannot_approve` | Fixed commit `4e914c1` [remediation A5a] — `isAuthorised()` now consistently checks chat id everywhere. | DONE |

## Gate 2 — Publication governance

| ID | Finding | Severity | Owner | Regression Test | Exit Evidence | Status |
|----|---------|----------|-------|------------------|----------------|--------|
| G2-1 | No single authoritative content state machine — generic CRUD could set moderation/publication state directly | P0 | Eng | New: state-machine transition tests (stale approval after edit, duplicate callbacks, etc.) | `CalendarApprovalService` (commit `4066aed`) centralizes approve/reject and guarantees the one invariant that was actually broken (approved ⇒ schedulable), but is not a full versioned state machine — no CAS, no invalidation on edit, no `publishing` intermediate state. | PARTIAL |
| G2-2 | Approval must never invent a publication time from nothing | P1 | Eng | `TelegramApproveToPublishTest::test_approving_a_content_agent_created_draft_still_publishes` | `CalendarApprovalService::approve()` defaults `scheduled_at` to `now()` when unset — this is a deliberate, documented choice (commit `4066aed`), not "inventing" in the sense the gate plan warns against, but should be reviewed against the gate's stricter model. | PARTIAL |
| G2-3 | Editing content should invalidate approval/compliance | P2 | Eng | New | Not implemented — `apiUpdateCalendarEntry` doesn't reset `moderation_status`. | OPEN |
| G2-4 | Compliance result has no stored hash/version/evidence trail | P2 | Eng | New | `ComplianceFilterService` returns a result attached to `metadata.compliance`; no content-hash/rule-pack-version stamping. | OPEN |
| G2-5 | Regulated-domain compliance failure should be indeterminate, not silently pass | P1 | Eng | New | `healthcare_pk` domain now active for Aviva (commit `8676d21` [remediation H21/F1]); LLM-layer failure behavior (degrades to regex-only) not yet reviewed against "indeterminate, not pass." | PARTIAL |
| G2-6 | `SocialPublisher` must be the *only* route to external providers | P0 | Eng | `TelegramApproveToPublishTest` (exercises the real path end-to-end) | Fixed commit `4066aed` [remediation A2] — `apiPublishCalendarEntry` now delegates entirely to `SocialPublisher`. | DONE |
| G2-7 | Duplicate approve/reject callbacks must be safe | P1 | Eng | New | Not explicitly tested; `CalendarApprovalService` is idempotent in effect (re-approving an already-approved entry re-runs the same update) but has no explicit duplicate-callback test. | PARTIAL |

## Gate 3 — Orchestration determinism & recovery

| ID | Finding | Severity | Owner | Regression Test | Exit Evidence | Status |
|----|---------|----------|-------|------------------|----------------|--------|
| G3-1 | `WorkflowTaskRunner::execute()` claimed tasks with an unconditional write — race allowed double-dispatch | P0 | Eng | `WorkflowLifecycleTest::test_losing_the_claim_race_does_not_double_dispatch` | Fixed commit `60e2a40` [remediation A4] — conditional `WHERE status='pending'` claim. This is a compare-and-swap on status, not the full lease+heartbeat+attempt-ID model the gate plan specifies. | PARTIAL |
| G3-2 | No lease expiry / heartbeat for long-running claimed work | P1 | Eng | New | Not built — `reapTimedOutTasks()` covers gross timeouts via `handleTaskExecution()`, not a lease-renewal model. | OPEN |
| G3-3 | Dead-letter queue was write-only/unreadable (key mismatch) | P1 | Eng | — | Fixed by removal commit `4e914c1` [remediation H8] — broken reader deleted, `agent_dead_letters` kept as a real (if not-yet-replayable) audit trail. Full inbox (inspect/retry/resolve/abandon) not built. | PARTIAL |
| G3-4 | No transactional outbox for Telegram/social-provider side effects | P1 | Eng | New | Not built. `ExecutionReceipt` gives idempotency for social publishes specifically; no general outbox. | OPEN |
| G3-5 | `detectStuckWorkflows()` did nothing when retry budget was exhausted — silent infinite re-detection | P1 | Eng | — | Fixed commit `4e914c1` [remediation, found during Phase 2] — now dead-letters and alerts on terminal exhaustion. | DONE |
| G3-6 | Stuck-agent-job reaping didn't notify the owner or reconcile the WorkflowTask layer | P1 | Eng | — | Notification fixed commit `4e914c1` [remediation H23]. WorkflowTask reconciliation (calling `recordAsyncFailure()` from the supervisor sweep) — **not done**, still a real gap. | PARTIAL |

## Gate 4 — AI economics & token control

| ID | Finding | Severity | Owner | Regression Test | Exit Evidence | Status |
|----|---------|----------|-------|------------------|----------------|--------|
| G4-1 | No per-job economic guardrail — `BaseAgent` never checked spend before Phase 3 | P0 | Eng | New: budget-exceeded mid-run test | Fixed commit `8318430` [remediation G5/G6] — per-step `canSpend()` check with a clean explicit failure. This is a check-then-act cap, not the reserve→execute→settle two-phase model the gate plan specifies. | PARTIAL |
| G4-2 | `ai_usage` vs `ai_requests` / duplicate pricing tables / hardcoded `$0.02`-style estimates | P2 | Eng | New | Not audited/consolidated in this pass. | OPEN |
| G4-3 | `ContentAgent::classifyAsSocial()` bypasses `AIRouter`, uncounted spend | P2 | Eng | New | Known [remediation G8], not yet fixed. | OPEN |
| G4-4 | RAG category scoping silently lost once vector memory warmed up | P1 | Eng | New (category-filter unit test) | Fixed commit `8318430` [remediation B2/B3/G3] — `memory_embeddings.category` added, threaded through `search()`/`retrieve()`, both writers stopped collapsing it. | DONE |
| G4-5 | No quality-per-dollar eval baseline | P2 | Eng | New | Not built — no eval harness exists yet. | OPEN |

## Gate 5 — Skills as an enforceable capability system

| ID | Finding | Severity | Owner | Regression Test | Exit Evidence | Status |
|----|---------|----------|-------|------------------|----------------|--------|
| G5-1 | Two disconnected skills systems (executable `skill_exec`, prose RAG manifests) | P1 | Eng + Owner | — | **Owner decision (this session): retire the executable path**, don't build a third system. Documented commit `72bb104`. This satisfies the gate plan's "remove duplication first" step; the gate's further ask (versioned declarative skills with eval datasets, selection tracing) is new work on top of the *retained* prose/RAG system, not yet built. | PARTIAL |
| G5-2 | `syncRegistry()` NOT NULL crash risk on `skills_registry.category` | P2 | Eng | — | Fixed commit `72bb104` [remediation G1] regardless of the retirement decision. | DONE |
| G5-3 | No selection/execution/validation trace per run | P1 | Eng | New | Not built. | OPEN |
| G5-4 | No skill eval dataset / no-skill baseline comparison | P1 | Eng | New | Not built. | OPEN |
| G5-5 | Contradictory platform rules (e.g. hashtag counts) across prompt/seeder/code | P2 | Eng | — | Instagram hashtag count reconciled to 5-10 everywhere (commit `baaa5ee` [remediation G10/C2/B10]); a full audit for other contradictions not done. | PARTIAL |

## Gate 6 — Operator UX

| ID | Finding | Severity | Owner | Regression Test | Exit Evidence | Status |
|----|---------|----------|-------|------------------|----------------|--------|
| G6-1 | No readiness checklist gating a tenant into draft-only until fully configured | P1 | Eng | New | `ClientReadinessService` exists and caps autonomy level by readiness (pre-existing), but there's no single operator-facing checklist UI matching the gate's 8-item list. | PARTIAL |
| G6-2 | Cost-cap hits were silent to the owner | P0 | Eng | — | Fixed commit `8676d21` [remediation F6] — `AiCostTrackerService::notifyIfNeeded()`. | DONE |
| G6-3 | No single truthful status vocabulary; simulated could read as published | P0 | Eng | `SocialCalendarTest`, `PublishIdempotencyTest` (updated) | `ContentCalendar.status` now has a real `simulated` value distinct from `published` (commit `4066aed`). A unified status vocabulary *across dashboard and Telegram* — not yet audited end-to-end. | PARTIAL |
| G6-4 | Dead-letter / stuck-workflow operator views | P2 | Eng | — | `OperationsController` exception queue already covers open breakers, unverified publishes, stuck tasks, failed workflows, dead letters (pre-existing). Retry/resolve/abandon actions for dead letters specifically — not complete. | PARTIAL |
| G6-5 | No tenant-scoped audit timeline | P2 | Eng | New | `DecisionJournal` + `SystemEvent` give partial audit trail; no single unified timeline view. | OPEN |

## Gate 7 — Production assurance, observability, maintainability

| ID | Finding | Severity | Owner | Regression Test | Exit Evidence | Status |
|----|---------|----------|-------|------------------|----------------|--------|
| G7-1 | `SystemEvent::create(['level' => ...])` recurred at 13+ independent sites | P1 | Eng | `deploy/check-no-level-key.php` (CI gate) | Fixed commit `4e914c1`; CI guard added commit `df84895`. Verified against a synthetic regression. | DONE |
| G7-2 | No distributed tracing connecting operator action → workflow → agent run → provider call | P1 | Eng | New | Not built — no tracing infra in this stack yet. | OPEN |
| G7-3 | No SLO dashboards | P2 | Eng | New | Not built. | OPEN |
| G7-4 | Deployment verification is HTTP-200-only | P2 | Eng | New | `GET /health` checks DB/Redis/storage/cache (pre-existing) but isn't part of the CI/CD gate itself; deploy verify job polls `version.txt`, not `/health`. | PARTIAL |
| G7-5 | `DashboardController`/`TelegramBotService`/`BaseAgent` are hotspot files needing a split | P2 | Eng | Full regression suite before/after | Not started — deliberately sequenced *after* Gates 1–3 land, per the gate plan's own ordering ("do not begin large controller refactors before Gates 1–3"). | OPEN (by design, not yet due) |
| G7-6 | Local test DB/Redis preflight missing | P1 | Eng | `composer test:preflight` | Fixed commit `df84895` [remediation D6]. | DONE |
| G7-7 | `operators_tour.md` / production checklist may drift from verified behavior | P2 | Eng | — | Not regenerated in this pass — flagged for after Gates 1–3 land, since regenerating now would describe a moving target. | OPEN |

---

## Summary counts (at time of writing)

- **DONE**: 11
- **PARTIAL**: 13
- **OPEN**: 20
- **P0 open or partial**: G1-4, G2-1, G2-6 (done), G3-1 (partial), G4-1 (partial), G6-3 (partial) — the tenant-envelope and content-state-machine work (Gate 1–2) carries the highest concentration of remaining P0s, matching the plan's own prioritization. (G1-1 closed this session — all 4 orchestrator entrypoints now require `businessId`.)
