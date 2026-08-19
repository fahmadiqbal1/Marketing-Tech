# ADR-0001: Tenant Execution Envelope

**Status:** Accepted (2026-08-19) — implementation in progress (Gate 1)
**Related:** `App\Workflows\ExecutionEnvelope` (existing, workflow-scoped only); readiness register G1-1..G1-8

## Context

Tenant identity currently arrives at different layers through different, inconsistent mechanisms:

- `AgentOrchestrator::dispatch()` takes an optional `?string $businessId = null` — most call sites now pass it (fixed 2026-08-19), but the parameter itself is not required, and 12 existing unit tests call it without one.
- Telegram handlers resolve tenant identity by scanning every `Business` row for a matching `telegram_allowed_chat_ids` entry (`Business::forTelegramChat()`), a lookup-by-search-not-carried-identity pattern, repeated at every layer that needs to know "whose request is this."
- `App\Workflows\ExecutionEnvelope` already exists and does this correctly for the workflow subsystem specifically (business/user/chat/campaign/workflow/task/goal/trace identity + a deterministic `idempotencyKey()`) — but it is not required outside that one path.
- Client-owned tables (`ContentCalendar`, `AgentJob`, etc.) allow a nullable `business_id`, enforced only by an application-level model guard (`ContentCalendar::creating`), not a database constraint.
- Cache keys are not consistently tenant-prefixed.
- AI credential resolution (`ApiCredentialService`) is DB-first/env-last by convention, not by a type that makes "wrong tenant's credential" structurally impossible.

The 2026-08-19 remediation pass fixed the specific bugs this caused (tenant-less dispatch on the six primary Telegram commands, the cross-tenant `SocialAccount` lookup in the old dashboard-publish path, credential precedence) but did so as point fixes, not by making the underlying gap structurally impossible. A genuinely adversarial two-tenant test suite is expected to find more of these until identity is carried, not resolved.

## Decision

1. Generalize `ExecutionEnvelope` (or introduce an `ExecutionContext` that wraps it) as the **required** carrier of tenant identity for every client-facing orchestrator dispatch: `businessId`, `actorId`, `source`, `traceId`, `idempotencyKey`, and — once Gate 2 lands — `approvalId` and `budgetId`.
2. `AgentOrchestrator::dispatch()` and `dispatchFromTelegram()` take the envelope, not a bag of loose parameters. A separate, explicitly-named entrypoint exists for genuine system/cron jobs that have no client — it must not be reachable from any client-facing code path.
3. The envelope is threaded through Telegram commands, callback payloads, cache keys, and queue job payloads — not re-resolved downstream. `Business::forTelegramChat()`'s scan-based lookup happens once, at the boundary (the webhook controller), and the result rides in the envelope from there on; it is not called again deeper in the stack.
4. Client-owned tables get a real `business_id` NOT NULL + foreign key constraint, not just an application-level guard — the guard stays as a fast, friendly failure, but the database is the actual enforcement.
5. Cache keys for anything tenant-scoped are prefixed with `businessId`, checked by convention/lint, not by trust.
6. AI credential precedence order is fixed and structurally tenant-scoped: current tenant credential → explicit platform credential → environment default → **never** another tenant's credential. This is enforced by the same envelope carrying `businessId` into every credential lookup.
7. Telegram chat→tenant binding moves from the interim fail-open-until-first-message bootstrap (shipped 2026-08-19 as a stopgap) to an **expiring one-time pairing code**: the operator/owner generates a code (dashboard), sends it to the bot once, and that binds the chat. This closes the simultaneous-first-message race the bootstrap approach accepted, and gives a real audit trail of who paired when.
8. Authorized user IDs and authorized chat IDs are stored as two distinct, explicitly-named settings (not one field checked inconsistently as either) — `telegram_allowed_chat_ids` and, if a user-level allowlist is still needed for the platform-wide singleton path, a separately-named setting for that.

## Consequences

- Every new client-facing code path must accept an envelope; there is no "quick" path that skips it — this is a deliberate ergonomic cost in exchange for making tenant-less dispatch a compile-time/type error rather than a runtime bug that needs auditing to find.
- The DB-constraint change (NOT NULL + FK on `business_id`) is a real migration against production data — must be preceded by a data-integrity pass confirming no existing ownerless rows exist, or a backfill/decision for what happens to them.
- Replacing the first-sender bootstrap with a pairing-code flow is new UI/UX work (dashboard code-generation screen, expiry/rate-limiting), not a pure backend change — sequenced as part of Gate 1.
- The adversarial two-tenant test suite (same Telegram chat structure, same content, different credentials/RAG documents, simultaneous jobs) is the acceptance gate for this ADR, not passing unit tests in isolation.
