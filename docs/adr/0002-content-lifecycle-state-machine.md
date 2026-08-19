# ADR-0002: Content Lifecycle State Machine

**Status:** Accepted (2026-08-19) — implemented (2026-08-19, Gate 2). See "Implementation note" at the end for what was built as specified vs. adapted, and the one item deliberately deferred.
**Related:** `App\Services\Content\CalendarApprovalService`; `App\Services\Social\SocialPublisher`; `App\Services\ComplianceFilterService`; `App\Models\ContentComplianceAssessment`; readiness register G2-1..G2-7

## Context

`ContentCalendar.status` and `.moderation_status` are two separate columns whose combination determines what a row means (draft, awaiting review, approved-and-schedulable, published, simulated, failed). Before 2026-08-19, at least seven different code paths wrote to these columns directly and inconsistently — some set only `moderation_status`, leaving `status` never transitioning; some set both but with different rules for when auto-approval should also make an entry schedulable. The result was the platform's core defect: an owner could approve a draft in Telegram and it would never publish, because "approved" and "schedulable" were tracked as two independently-mutable fields with no single piece of code guaranteeing they moved together.

The 2026-08-19 fix introduced `CalendarApprovalService::approve()/reject()` as a single choke point for the *approve/reject* transition specifically, and fixed the *auto-approval* paths (`EnrichCalendarEntryJob`, `apiAcceptCampaign`) to perform the same status transition when policy resolves to `approved`/`auto_approved`. This closed the actual bug. It did not, however, build a real state machine: there is no versioning/compare-and-swap on transitions, no invalidation of a stale approval after a content edit, no formal `publishing` intermediate state, and generic CRUD (`apiUpdateCalendarEntry`) can still mass-assign `status`/`moderation_status` directly.

## Decision

1. `ContentCalendar`'s lifecycle is modeled explicitly as a state machine:

   ```
   draft → pending_review → approved → scheduled → publishing → published | simulated
                           ↘ rejected                          ↘ failed
   ```

   (`pending_review` and `pending_approval` are unified — the latter is a currently-dead enum value with no writer; this ADR retires it in favor of one name.)

2. Generic CRUD endpoints (`apiUpdateCalendarEntry` and equivalent) can no longer set `status` or `moderation_status` directly — those fields are excluded from mass assignment on general update, full stop. Approval, rejection, scheduling, and publishing are separate, named commands (`CalendarApprovalService::approve/reject`, a new `schedule()`, `SocialPublisher::publishEntry()`), each responsible for its own transition and its own validation of the *current* state before transitioning.
3. Every transition is guarded by optimistic versioning (a `version`/`lock_version` column checked-and-incremented) or an equivalent compare-and-swap, so two concurrent transition attempts on the same row can't silently clobber each other — the same class of race Gate 3 fixes for workflow tasks, applied here.
4. `requires_approval` (from `AutonomyPolicy`) blocks the `scheduled`/`publishing` transition until a valid, *current* approval record exists — not merely a `moderation_status` value that happened to be set at some point in the past.
5. Editing a draft's content after approval invalidates that approval and any stored compliance result — the row drops back to `pending_review`. Approving text and then silently swapping the text before it ships is treated as a policy violation, not a convenience.
6. Compliance results are stored with their own evidence trail: content hash, rule-pack version, assessment timestamp, result, and the specific flagged spans — not just a severity string in `metadata`. A regulated-domain compliance check that fails to complete (LLM layer errors, times out) resolves to **indeterminate**, which blocks publication the same as a hard fail — it never silently degrades to "pass."
7. `SocialPublisher` remains the sole route to external providers (already true as of the 2026-08-19 fix) — this ADR does not change that, it formalizes it as part of the state machine's `publishing → published|simulated|failed` transition specifically.
8. Manual publish (the dashboard "Publish now" button) remains available when the platform-wide `SOCIAL_AUTO_POST_ENABLED` flag is off — that flag controls the *scheduler's* autonomous behavior, not whether an operator can manually advance a fully-approved item through the state machine.

## Consequences

- This is a real migration of behavior, not just a refactor: any code that currently writes `ContentCalendar.status`/`.moderation_status` directly must move to the new commands. The 2026-08-19 fix already consolidated most of these into `CalendarApprovalService`; the remaining direct-write sites (`apiUpdateCalendarEntry`, `EnrichCalendarEntryJob`, `apiAcceptCampaign`, `CreativeSupplyChain::createVariant`) need to call the formal state machine's transition methods instead of setting columns inline.
- Optimistic versioning requires a schema change (`version` column) and touches every read-modify-write call site — sequenced carefully to avoid a flag day.
- The compliance evidence trail requires new columns/a related table, not just a `metadata` blob — worth deciding now whether that's a `content_compliance_assessments` table (audit-friendly, queryable) versus a richer `metadata.compliance` shape (cheaper, less queryable). Recommendation: a real table, since the compliance history is exactly the kind of thing an operator or a regulator might need to query later.
- Acceptance is behavioral, per the gate plan: publishing a draft/pending/rejected entry, a stale approval after an edit, duplicate approve/reject callbacks, `requires_approval` enforcement, a compliance-service outage, a high-severity explicit override, manual publish while auto-post is disabled, and duplicate publish requests — all as explicit tests, not just "the happy path works."

## Implementation note (2026-08-19)

Built via `CalendarApprovalService` as the single command surface (`approve()`, `reject()`, `applyInitialModeration()`, `invalidateApproval()`), matching decisions 1-6 and 8. Two deliberate adaptations from the literal spec, both noted at the point in the code where they're made:

- **CAS via conditional UPDATE on `moderation_status`, not a `lock_version` column.** Decision 3 names a version column "or an equivalent compare-and-swap" — a conditional `UPDATE ... WHERE moderation_status IN (...)` checked for affected-row-count gives the identical guarantee (a stale writer's update silently affects zero rows and the caller gets a clear `\DomainException`) without a schema migration or requiring every read call site to thread a version number through. This matches the pattern already used for `WorkflowTaskRunner`'s task-claim race (Gate 1 era) — one CAS idiom across the codebase rather than two.
- **`pending_review`/`approved` as separate named `status` values were not introduced.** The state diagram's `pending_review`/`approved` map onto the existing `(status, moderation_status)` *pair* — `(draft, pending)` and `(scheduled, approved)` respectively — rather than becoming new `status` enum values, since the two-column model was already load-bearing everywhere (`scopeScheduledNow()`, the dashboard UI, every dispatcher) and collapsing it into one column would have been a much larger, riskier migration than the actual bug (inconsistent *writes* to the pair) required. `publishing` **was** added as a real new `status` value, since it's a genuinely new transient state nothing previously represented.

**A gap found beyond the ADR's own checklist while implementing this**: `SocialPublisher::publishEntry()` had *no* check anywhere that `moderation_status` was actually `approved`/`auto_approved` before publishing — it relied entirely on upstream callers (the scheduler's query, the dashboard's UI) never sending it an unapproved entry, which is a convention, not enforcement. Fixed with an explicit guard (`OUTCOME_NOT_APPROVED`) as the first check in `publishEntry()`, ahead of the auto-post-enabled/policy checks — the most direct realization of decision 4.

**Deferred, not built**: RAGFlow-adjacent or cross-request idempotency for *duplicate publish requests* specifically (two independent `POST .../publish` calls arriving close together) relies entirely on `ExecutionReceipt`'s existing claim mechanism, which was already correct before this ADR — no new work was needed there, and it's covered by `PublishIdempotencyTest.php`, not `ContentLifecycleTest.php`.
