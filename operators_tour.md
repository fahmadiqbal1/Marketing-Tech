# Operator's Tour: Running a Multi-Client AI Marketing Agency

> Updated: 2026-08-21
>
> Perspective: a senior head of marketing operating several client businesses with minimal staff
>
> Purpose: explain the current operator journey, how the modules connect, and what still needs production evidence

The original 2026-08-03 audit scored the platform at 6.1/10 and drove the Gate 0-7 remediation
programme. That assessment is now historical. This tour describes the current implementation.
The itemized audit trail and acceptance evidence remain in
[`docs/readiness-register.md`](docs/readiness-register.md).

## Executive verdict

Marketing Tech now behaves as a tenant-aware agency operating system rather than a collection of
loosely connected agent features. An operator can onboard clients, set readiness and autonomy,
run campaigns and workflows, approve risky work, publish through governed social flows, inspect
exceptions, record business outcomes, and generate client and portfolio reviews.

```text
operator request or portfolio signal
    -> tenant identity + readiness + plan gate
    -> policy and autonomy decision
    -> context retrieval and workflow plan
    -> asynchronous specialist tasks
    -> typed artifacts and verification
    -> approval where required
    -> idempotent execution and durable receipt
    -> reconciliation and outcome ledger
    -> operating review, lesson, and next action
```

The controls are launch-candidate quality. That does **not** make unattended operation proven.
The lower evidence-readiness score governs release decisions: unattended publishing remains
operator-gated until production SLO history, real multi-process race tests, representative
agent-quality evaluations, and the remaining static-analysis work exist.

## The operator's week

### Monday: open the portfolio cockpit

The operator starts with the admin and portfolio views, not unrelated client logins. Every client
is a `Business` tenant. The portfolio surface rolls up approvals, unhealthy integrations, failed
work, client readiness, effective autonomy, AI spend, outcomes, and recommended next actions.

The admin console remains the place to create or suspend a client, attach users and plans, seed
the business profile, configure credentials, and impersonate the client when detailed work is
needed. Cross-tenant admin queries are explicit; ordinary dashboard queries stay tenant-scoped.

### Onboard a client and establish its autonomy ceiling

Onboarding creates an operational contract: business facts, brand voice, website knowledge,
objectives, social connections, credentials, approval expectations, and budget constraints.

`ClientReadinessService` exposes a checklist, score, and autonomy ceiling in the admin UI. The
configured level may be higher than the effective level, but policy caps behavior until readiness
permits it:

1. **Draft Only** — agents may prepare work but cannot execute it.
2. **Approval Required** — material actions wait for an operator decision.
3. **Guarded Auto** — eligible low-risk actions can proceed inside policy.
4. **Suspended** — autonomous activity is stopped.

Autonomy changes and promotions are written to the decision journal with actor, rationale,
evidence, and the readiness ceiling. Promotions depend on observed reliability rather than a
one-time checkbox.

Telegram onboarding also fails closed. A client bot must be configured and paired with an
expiring, single-use code, or an explicitly entered chat ID. Disconnecting a bot clears its old
chat authorization so a replacement token cannot inherit an earlier trust relationship.

### Turn a request into governed work

Requests can enter through the dashboard, Telegram, schedules, or portfolio actions. Tenant
identity is resolved at the boundary and required through dispatch, jobs, workflows, tools,
retrieval, artifacts, costs, and notifications.

Direct specialist jobs handle focused work. Larger work uses one lifecycle:

```text
intake -> context -> planning -> task execution -> review
       -> owner approval (when policy requires it)
       -> execution -> observation -> learning -> complete
```

The state machine owns lifecycle and completion. Agent work is asynchronous and its completion
resumes the workflow; queue workers no longer poll child jobs. Workflow executors return durable
receipts, and post-execution approval is available when a final effect needs confirmation.

Workflow processing uses optimistic versioning, leases, processing tokens, and attempt fencing.
Stale or duplicate workers cannot advance an abandoned attempt after a retry. Separate-process
barrier and crash-injection tests are still required production evidence.

### Specialists operate as one department

| Capability | Department role | Durable result |
|---|---|---|
| Marketing agent | campaign lead and strategist | campaign/strategy artifact |
| Content agent | copy and content studio | drafts, variations, calendar items |
| Media agent | creative production | media assets and processing receipts |
| Growth agent | performance analyst | diagnoses, experiments, reports |
| Knowledge agent | research librarian | tenant/shared knowledge with provenance |
| Hiring agent | recruitment department | job and candidate workflow artifacts |
| Skills manifests | versioned operating procedures | validated guidance selected into context |
| MCP/native tools | external capability layer | traced result or side-effect receipt |

`BaseAgent` supplies tenant context, prompt/model routing, bounded steps, pause/cancel checks, tool
dispatch, retries, scoped circuit breakers, output validation, artifact recording, learning,
usage accounting, and notification.

Skill manifests now require `ROLE`, `TOOLS`, `INPUTS`, `OUTPUTS`, `CONSTRAINTS`, priority
knowledge, evaluation criteria, and `VERSION`, and are validated before seeding. The retired
executable `skill_exec` path remains hard-disabled; skills are declarative, versioned guidance
rather than an ungoverned second execution system.

### Review and approve exceptions

Policy evaluates action risk and returns allow, require approval, or deny. Approval behavior is
shared across workflow, campaign, content-calendar, and Telegram flows, and material decisions
are auditable.

- Low-risk, pre-authorized work may proceed under Guarded Auto.
- New creative, offers, audiences, or uncertain claims require review.
- Paid-budget, credential, permission, bulk, and irreversible actions require explicit control.
- Prohibited or critical actions remain blocked regardless of agent confidence.

Content moderation has one authoritative lifecycle. Generic CRUD endpoints cannot silently set a
draft to approved or published, and compare-and-set transitions prevent concurrent approvals from
winning twice. Simulated publication is labeled as simulated in state, events, and messages.

### Publish through the governed content supply chain

```text
campaign idea -> calendar draft -> enrichment and compliance checks
    -> platform variants -> policy/approval -> scheduled dispatcher
    -> platform adapter -> publish receipt -> reconciliation -> metrics
```

Each publish attempt carries idempotency and tenant/account context. Receipts normalize the
provider result, external ID, URL, timestamps, status, and retry information. Partial or uncertain
outcomes remain visible in operations instead of becoming false successes.

Circuit breakers are scoped by tenant and relevant provider/account/tool dimensions, expose
closed/open/half-open behavior, and are visible to the supervisor and operator. Reconciliation
compares local state with provider truth before another irreversible attempt is allowed.

Scheduled unattended publication remains disabled by default. Provider sandbox retry and
reconciliation soaks, plus real SLO history, are still release evidence requirements.

### Measure business outcomes, not only activity

Social metrics feed creative learning, but the loop no longer stops at engagement.
`OutcomeLedger` connects activity with leads, bookings, sales, revenue, spend, CAC, and ROAS while
retaining source, attribution method, and confidence.

AI usage is consolidated in the canonical `ai_requests` ledger. Provider calls carry tenant,
workflow, run, model, token, and cost attribution. Model selection can use reliability, cost, and
reward history, but shadow traffic and statistically useful rewards are still needed before
adaptive routing is considered proven.

### Friday: generate the operating review

`OperatingReviewService` produces client reviews from shipped work, outcomes, spend, failures,
risks, and recommendations. Portfolio roll-ups help decide where to spend attention and budget
next. Reviews are durable and annotatable, so operator judgment becomes part of the decision
history rather than disappearing into chat.

## Current system layout

```text
Operator / staff / client
    +-- Admin ---------- tenants, plans, readiness, autonomy, credentials
    +-- Portfolio ------ cross-client priorities, health, spend, outcomes
    +-- Dashboard ------ campaigns, content, workflows, approvals, reviews
    +-- Operations ----- breakers, receipts, reconciliation, dead letters
    +-- Telegram ------- paired commands, approvals, alerts, delivery outbox
                           |
                           v
Identity, policy, and orchestration
    tenant boundary -> plan/readiness gate -> policy decision
    WorkflowDispatcher -> WorkflowStateMachine -> asynchronous task runner
                           |
                           v
Agent execution
    BaseAgent -> AIRouter -> model/provider and canonical AI cost ledger
       +-- native tools / declarative skills / tenant-scoped MCP
                           |
                           v
Artifacts and effects
    campaigns -> variations/assets -> calendar -> approval
              -> publisher -> receipt -> reconciliation -> performance
                           |
                           v
Learning and operations
    outcome ledger -> experiments/lessons -> operating review
    supervisor -> SLO signals, recovery, durable Telegram notification
```

## Reliability and isolation controls

### Tenant boundary

`Business` is the ownership root. Queue-worker code passes tenant identity explicitly because
request-time global scopes are insufficient outside authenticated HTTP requests. Knowledge,
vector/context retrieval, credentials, MCP servers, campaigns, workflows, jobs, AI spend, events,
and operational actions are explicitly scoped.

Shared knowledge and platform credentials are deliberate fallbacks, not accidental null
ownership. Credential resolution uses exact tenant precedence and cannot fall through to another
tenant's secret.

### Telegram delivery

Inbound updates are deduplicated per tenant and update ID in durable storage. Claims record state,
attempt count, timestamps, and errors, making replay safe and observable. Outbound messages use an
outbox with atomic claim tokens; recovery does not depend on an in-memory send.

Webhook replay/load soak and accepted-then-crash chaos testing remain required evidence.

### Workflow delivery semantics

State changes are versioned and lease-protected. Tasks belong to a workflow attempt, so late
completions from an abandoned attempt cannot mutate the current one. Retries and supervisor
recovery preserve tenant and trace identity.

### Context, tools, and compliance

Retrieved context retains scope and source information. Tenant knowledge wins over shared content
where appropriate, and vector/text fallbacks apply the same tenant boundary.

Tool calls record arguments, results, success/failure, latency, token use, and retrieved knowledge
metadata. Compliance checks run deterministically around generated content and policy decisions;
versioned domain-policy eval datasets are still needed for representative regulated scenarios.

### Observability and SLOs

The supervisor exposes health and evaluates configurable targets for agent success, workflow
success, Telegram delivery and latency, and publication success. Defaults in `config/slo.php`
should be tuned from observed behavior, not treated as validated promises.

The missing proof is time: 14-30 days of representative SLO/error-budget history, plus outage,
retry, restore, and provider-degradation drills.

## Current assurance scorecard

“Control” describes implemented safeguards; “evidence” describes demonstrated runtime behavior.

| Area | Control | Evidence | Important remaining proof |
|---|---:|---:|---|
| Core agent happy path | 9.1 | 8.5 | staging journey and eval corpus |
| Tenant isolation/security | 9.2 | 8.7 | adversarial worker and penetration run |
| Telegram routing/interaction | 9.1 | 8.6 | webhook replay/load soak |
| Orchestrator/determinism | 9.0 | 8.2 | process-level races and crash injection |
| Publishing/recovery | 9.1 | 8.5 | provider retry/reconciliation soak |
| Compliance/governance | 9.0 | 8.4 | versioned domain-policy eval corpus |
| Skills harnessing | 9.0 | 8.2 | representative per-skill quality evals |
| Model routing | 9.0 | 8.0 | shadow traffic and useful rewards |
| Token/cost efficiency | 9.1 | 8.5 | provider-invoice reconciliation |
| Notifications/recovery | 9.0 | 8.4 | accepted-then-crash chaos test |
| Operator UX/onboarding | 9.0 | 8.4 | fresh-operator usability run |
| Observability/SLOs | 9.0 | 7.8 | 14-30 days of production evidence |
| Test/release/supply chain | 8.8 | 8.6 | static analysis and concurrency gate |
| Maintainability/tooling | 8.3 | 8.0 | split hotspots; enrich/clean graph |

## Remaining launch work

1. Run a complete staging journey for at least two adversarial tenants, including queue workers,
   Telegram, publishing, reconciliation, outcomes, and reviews.
2. Add multi-process barriers and crash injection around workflow leases, task attempts, Telegram
   claims, outbox claims, and publish idempotency.
3. Build representative eval datasets for agent outputs, skills, compliance, and model routing.
4. Run provider sandbox and webhook replay/load soaks, including ambiguous timeouts and partial
   multi-platform success.
5. Reconcile canonical AI usage with provider invoices.
6. Collect 14-30 days of SLO/error-budget history before raising autonomy.
7. Add PHPStan/Larastan to the release gate and split the largest controllers/services in a
   dedicated, regression-tested refactor.
8. Complete backup/restore, credential-expiry, outage, rollback, and operator runbook drills.

## Definition of unattended-production ready

Do not enable unattended publication merely because the controls exist. Enable it only when:

- two-tenant adversarial tests show no cross-client data, credential, tool, cost, or action leak;
- process-level concurrency and crash tests prove fencing, deduplication, and idempotency;
- every claimed provider passes sandbox publish, retry, and reconciliation scenarios;
- representative quality and compliance evals pass agreed thresholds;
- canonical costs reconcile with provider invoices;
- SLOs and error budgets have enough real history to be meaningful;
- restore, replay, outage, token-expiry, and rollback drills pass;
- an operator can complete onboarding, approvals, exception recovery, and weekly review without
  engineering intervention.

## Final assessment

The platform's central strength is now a governed closed loop: tenant intent becomes planned work,
specialists create traceable artifacts, policy controls external effects, receipts and outcomes
measure reality, and reviews feed the next decision. The earlier architectural blockers have been
addressed in code.

The remaining risk is mistaking implemented controls for proven operations. Keep autonomy
conservative, gather adversarial and production evidence, and use evidence readiness—not feature
count—as the release signal.
