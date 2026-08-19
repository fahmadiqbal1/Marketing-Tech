# ADR-0004: Workflow Delivery Semantics

**Status:** Accepted (2026-08-19) — implementation in progress (Gate 3)
**Related:** `App\Workflows\WorkflowTaskRunner`, `WorkflowStateMachine`; `App\Services\Supervisor\SupervisorService`; readiness register G3-1..G3-6

## Context

The workflow engine's task-claiming logic, before 2026-08-19, was not safe under concurrency: `WorkflowTaskRunner::execute()` claimed a task with an unconditional write, so two `ProcessWorkflowJob` runs triggered near-simultaneously (a realistic event when sibling tasks complete within the same second) could both claim and both dispatch work for the same task. The 2026-08-19 fix made the claim a conditional `WHERE status = 'pending'` update — a real compare-and-swap on status — which closes the specific double-dispatch bug. It is not the full delivery-semantics model a workflow engine needs at production scale: there is no distinct attempt ID per retry (so a late callback from a stale attempt can't be distinguished from the current one), no lease expiry/heartbeat for long-running claimed work (a crashed worker's claim is only recovered by the blunt 30-minute stuck-workflow sweep, which restarts the *whole* workflow from intake, not just the stuck task), and no transactional outbox for external side effects (Telegram sends, social provider calls) — meaning a crash between "the side effect happened" and "we recorded that it happened" is a duplicate-effect risk everywhere except the one path (`SocialPublisher`) that has its own bespoke receipt system.

Separately: the Cache-based dead-letter queue was found to be completely non-functional (its reader could never match its writer's key format) and was removed rather than fixed, since the two real call sites already alert synchronously. That leaves `agent_dead_letters` as the only surviving dead-letter mechanism — a write-only audit table with no replay capability.

## Decision

1. Every workflow execution gets a logical workflow ID (exists today — `Workflow.id`) and, new, every *retry attempt* of a task gets its own distinct attempt ID, not just an incrementing `retry_count`.
2. Task claiming becomes: atomically claim using expected-state + attempt-ID + a lease expiry (not just a status flip) — `UPDATE ... WHERE status = 'pending' AND (leased_until IS NULL OR leased_until < now())`. Long-running tasks heartbeat to extend their lease; a lease that expires without a heartbeat is eligible for reclaim by a *different* attempt, not just re-run of the same one.
3. `recordAsyncCompletion()`/`recordAsyncFailure()` become conditional on the attempt ID that's completing being the *currently active* attempt for that task — a late callback from an attempt that already lost its lease (superseded by a reclaim) is a no-op, not a state corruption.
4. A scheduled reconciler sweeps for tasks whose lease expired without a heartbeat or completion and reclaims them — replacing today's blunt "restart the whole workflow after 30 minutes" behavior with task-level recovery.
5. External side effects (Telegram sends, social-provider calls not already covered by `SocialPublisher`'s receipt system) go through a transactional outbox: the intent to send is recorded in the same transaction as the state change that decided to send it, and a separate dispatcher delivers from the outbox with its own idempotency key and retry policy. This is what makes "the DB says we tried" and "the provider actually received it" reconcilable after a crash.
6. `agent_dead_letters` gains what it's missing to be a real inbox, not just a tombstone: enough payload to replay (the originating job's full context, not just `agent_type`/`reason`/`last_step`), and operator actions — inspect, retry, resolve, abandon — each recorded as its own audited event.
7. Telegram delivery failure becomes retryable through the same outbox mechanism, rather than the current pattern where a failed send is logged and the caller moves on as if it succeeded.

## Consequences

- The lease+heartbeat model is a bigger change than the compare-and-swap fix already shipped — it changes the shape of `WorkflowTask` (new columns: attempt ID, `leased_until`) and the shape of every long-running task handler (needs to heartbeat periodically, not just claim-then-run-to-completion).
- The transactional outbox is new infrastructure — a table, a dispatcher job, and a decision about ordering/at-least-once-delivery guarantees for Telegram specifically (Telegram's API has its own rate limits and retry semantics that the outbox dispatcher needs to respect, echoing the existing per-platform rate-limit dispatcher already built for social providers).
- Rebuilding `agent_dead_letters` into a real inbox is additive (new columns, new UI in the operator exception queue) and lower-risk than the lease/outbox changes — can land earlier within this gate.
- Acceptance requires actually exercising concurrency with real separate processes/connections (two workers racing a claim, a worker crash mid-lease, a crash after provider success but before local completion, a late callback after reclaim, a duplicate webhook, a simulated Telegram/Redis/DB outage, and dead-letter replay) — the kind of test that can't be fully proven by single-threaded PHPUnit assertions alone, which is why the readiness register tracks this gate's regression tests as "new" rather than pointing at existing unit tests.
