# ADR-0003: AI Usage Accounting

**Status:** Accepted (2026-08-19) — implementation in progress (Gate 4)
**Related:** `App\Services\AiCostTrackerService`; `App\Services\BudgetAllocator`; readiness register G4-1..G4-5

## Context

AI spend is currently tracked and capped by two independently-evolved mechanisms that don't share a model: `AiCostTrackerService` (monthly, per-business, checked via `canSpend()` before a job starts — as of 2026-08-19, also checked per-step inside `BaseAgent`'s loop) and `BudgetAllocator` (daily, per-domain, advisory-only by default — `BaseAgent` never calls it at all). Neither is a reservation system: `canSpend()` is check-then-act, not atomic, so two concurrent calls can both pass the check and jointly exceed the cap before either records its spend. Several call sites estimate cost with a hardcoded literal (`0.02`, `0.05`, `0.10`) rather than a real token-based estimate. `ContentAgent::classifyAsSocial()` calls OpenAI directly, bypassing `AIRouter` entirely, so that spend is invisible to both trackers. There is no single ledger reconciling recorded spend against actual provider billing, and no quality-per-dollar baseline to evaluate whether a cost-saving change (model routing, compression, caching) is actually a good trade.

"100% token optimization" is not a coherent target — there is no such thing as using zero tokens for a real task. The coherent target is **100% attribution** (every AI call traceable to tenant/job/trace/provider/model), **hard budget enforcement** (a call that would exceed a reservation cannot execute, not just cannot be recorded after the fact), and **quality-per-dollar optimization measured against a baseline**, not an unmeasured "fewer tokens is always better" heuristic.

## Decision

1. One AI gateway wraps every provider operation (chat, embeddings, image generation, swarm fan-out) — no direct provider-service calls from agent/job code. `ContentAgent::classifyAsSocial()`'s direct OpenAI call is the first thing this closes.
2. The gateway's request lifecycle is reserve → execute → settle, not check-then-act:
   - Estimate tokens/cost for the proposed call using real provider-aware token counting (not character-length proxies).
   - Atomically reserve that amount against the tenant's (and job's) budget — a reservation that fails means the call does not happen, full stop.
   - Execute the provider request.
   - Record actual provider, model, tokens (including cache read/write split), latency, and cost.
   - Settle the reservation against the actual cost; release or reconcile the difference.
   - A failed provider call releases its reservation rather than leaving it stuck.
3. Budget ceilings are enforced at four levels, all real (not advisory-by-default the way `BudgetAllocator` currently is): per-call, per-job, daily-per-tenant, monthly-per-tenant.
4. `ai_usage` and `ai_requests` (and any other partial/duplicate accounting table) are merged into one ledger table that the gateway writes to exclusively — nothing else inserts into it.
5. Model routing/fallback (if kept) records the *actual* provider/model used on fallback, not the originally-requested one — cost and quality attribution must reflect what really ran.
6. Context building becomes token-aware: tool results are bounded by real token counts before being added to context (not character counts), and history compression only runs when the projected token savings exceed the cost of the summarization call itself — a check the current `compressHistory()` implementation doesn't make.

## Consequences

- This is a genuinely new subsystem (the "gateway"), not a patch to `AiCostTrackerService` — every agent and job that currently calls a provider service directly needs to move behind it. Large blast radius, sequenced deliberately after Gates 1–3 (tenant isolation and orchestration correctness) because a budget system built on top of an un-isolated tenant boundary would enforce the wrong tenant's cap.
- Real token counting requires either a tokenizer library per provider or reliance on provider-returned usage figures for the *estimate* step (which is circular — the estimate has to happen before the call). Practically: use a fast local estimator (e.g. a tiktoken-equivalent for the relevant model families) for the pre-call reservation, and always settle against the provider's actual reported usage.
- The reservation system needs a place to live that supports atomic increment/decrement under concurrency — likely a DB row with `SELECT ... FOR UPDATE` or a Redis-backed counter with careful failure-mode design (a Redis outage must fail closed, not open, for budget enforcement to mean anything).
- Acceptance is measured, not just tested: 100% of calls attributed; zero calls exceeding an accepted reservation; a real baseline run to compare token/cost/quality against once compression and routing changes land — "30% median token reduction" and "no more than 2% quality regression" are targets to measure against that baseline, not numbers to hit by construction.
