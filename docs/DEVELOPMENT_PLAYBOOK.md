# Development playbook

This file governs engineering work only. Product-side marketing and recruitment task playbooks are catalogued in the [Operator’s Tour](../operators_tour.md); they route through the existing product orchestrator and state machine.

One orchestrator reads the existing Linear issue, verifies its dependencies, and chooses the smallest playbook below. The engineer (human or AI) executes that playbook and returns evidence, not claims. No default swarm, plugin chain, duplicate agents or separate tracking system. Product-side marketing agents, jobs, workflows and queues are unrelated and remain unchanged.

## Routing

| Ticket outcome | Playbook | Required evidence |
|---|---|---|
| New behavior or feature | Implementation | Acceptance test, small diff, existing behavior preserved |
| Wrong or broken behavior | Bug fix | Reproduction/red test, root cause, green regression |
| Missing proof or edge case | Testing | Real entry-point result, synthetic fixture, failure coverage |
| Ready pull request | Review | Diff-to-ticket trace, risk/security review, exact SHA and CI |
| Approved release candidate | Release | Exact staged revision, restore/recovery proof, explicit activation approval |

If several apply, pick the primary outcome, run needed checks from the others, and do not open parallel duplicate tickets. A blocker returns to the same issue with concrete evidence. High-stakes boundaries (tenant isolation, auth, billing, data migrations, external publishing) require an independent review before approval.

## 1. Implementation

Read issue acceptance and current source, confirm branch/dependencies, then check GitNexus impact as required by `AGENTS.md`. Add a focused acceptance test, implement the smallest behavior slice, and run relevant regression tests in a synthetic isolated environment. Review the diff for unnecessary files, scope creep, data exposure and cost. Stage only the intended files, run GitNexus change detection and applicable review hooks, and open a draft PR with exact test results. Do not weaken a constraint to pass tests.

## 2. Bug fix

Reproduce at the entry point the user actually uses (HTTP/browser/worker). Use synthetic accounts, queues, databases and credentials; never diagnose by altering production or reading unrelated customer records. Record the failing assertion, inspect the responsible path and prove the root cause. Apply a focused fix; prove the original assertion passes and repeat affected workflows, including denied/error cases. Follow implementation review and PR steps.

## 3. Testing

Use `composer install` from the lock file on a clean checkout; run existing PHPUnit tests with PostgreSQL + pgvector and isolated Redis where required. Blank real provider secrets; fake outbound requests, publishing and billing. Test both tenants, actor/permission matrix and failures if ownership changes. Keep tests honest: no disabled assertions, skipped suites, fabricated receipts or unreviewed test-only behavior changes. If the test cannot run, record the blocker rather than presenting historical green results as current.

## 4. Review

Compare exact PR base/head and issue scope. Check GitNexus and existing code-review-graph checks, normal lint/test/security gates and hosted CI. Review correctness, tenant authorization, secrets, performance, failure paths and maintainability. Test the actual interface with synthetic data and compare acceptance evidence. Return concrete findings and fixes; resolve them in the same PR or document verified out-of-scope dependencies. No merge simply because a test badge is green.

## 5. Release

Use the existing Linear first-release, staging acceptance and controlled-release gates (FAH-104/105/106). Freeze exact revision; verify staging workflows, required CI, failure/rollback, backups/restore, queue/scheduler health and approval controls. Main pushes automatically promote to release and deploy; only explicit owner activation approval permits merge for this project. Never dispatch production workflows from an unaccepted candidate. Record live revision/health and provider receipt after approved activation only.

## Finish and tooling hygiene

One issue and one focused PR carry the current scope. Record completed checks, decisions and exact SHA in Linear; do not mark Done until acceptance is verified. Keep the existing graph, test, review and deployment safeguards. This change retires only old versioned daemon, metrics, task and agent snapshots; Git history preserves them if needed. Claude Flow MCP/package, templates and current hooks are retained until a separate review proves the playbook replaces their actual active use without losing a gate. Revisit retirement after a real ticket successfully follows this route.
