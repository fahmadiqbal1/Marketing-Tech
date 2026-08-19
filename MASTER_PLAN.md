# MASTER PLAN — One-Person Agency & Recruitment Platform

> Goal: this platform IS the marketing agency and the HR/recruitment department.
> One operator (you) runs many client businesses with minimal input — from Telegram on the go,
> or by hiring staff who use the web dashboard on a computer. Not a SaaS: clients don't sign
> themselves up; the operator onboards them.

---

## 1. Operating model

```
                        ┌─────────────────────────────┐
   You (operator) ────► │  Telegram bot (per client)  │──┐
                        └─────────────────────────────┘  │
                        ┌─────────────────────────────┐  ├──► Agents (Content, Marketing,
   Staff (hired) ─────► │  Web dashboard (per client) │──┘     Media, Hiring, Growth,
                        └─────────────────────────────┘        Knowledge) → Horizon queues
                        ┌─────────────────────────────┐
   You only ──────────► │  /admin operator console    │────► onboard clients, brand voice,
                        └─────────────────────────────┘      impersonate, suspend, AI spend
```

- **Multi-business**: every client = one `Business` (tenant). Created from `/admin` in one form
  (business + owner login + optional trial). Self-serve signup is OFF (agency mode).
- **Telegram**: each client can have their own bot (BYO token, saved in Settings). You approve
  drafts, ask for content, check status — everything conversational, with a bounded tool loop.
- **Web**: staff log in as normal users scoped to one business. Same approvals, calendar,
  hiring board — no Telegram required.

## 2. The optimized daily task sequence (how work should flow)

| When | Who | What | Where |
|---|---|---|---|
| Continuous | Agents | Draft content per calendar, enrich + self-critique, compliance-check | Horizon queues |
| Morning (5 min) | You or staff | Approve/reject pending drafts (approval bell / Telegram card) | Overview → approvals, or Telegram |
| Continuous | Scheduler | `DispatchScheduledPosts` publishes approved posts, rate-limit aware | `social` queue |
| Hourly | System | Social connection health checks; failures surface on Social page | `CheckAllSocialAccountHealth` |
| As applications arrive | System | Careers page + inbound email → candidate records → AI screening | Hiring pipeline |
| Weekly (15 min) | You | Review agency overview (all clients: activity, AI spend, health) | `/admin` |
| Per new client (10 min) | You | Onboard: create tenant → connect socials → brand voice → Telegram bot | `/admin` + impersonate |

The platform's intelligence stack already backing this: pgvector semantic memory
(`ContextAssembler`), iteration engine (winner selection, tool reliability, circuit breaker),
prompt caching, per-client brand voice injected into every content prompt, content quality gate
(self-critique + rejected-drafts "do not repeat" block), dead-letter visibility.

## 3. Duplication / overlap audit (2026-07-04)

| Finding | Verdict | Action |
|---|---|---|
| Two full OAuth route sets: `/oauth/{platform}/*` and `/dashboard/social/auth/{platform}/*` (28 routes, same controller methods) | Real duplication. Callback base is `/oauth` (`DashboardController:1898`); only the UI button uses the legacy dashboard set | **Delete** `/dashboard/social/auth/*` block; point the Social page button at `/oauth/{platform}/redirect` |
| `hiring.blade.php` vs `candidates.blade.php` | Not duplication: Hiring = hub (post jobs, careers link, stage counts), Candidates = full board, linked from hub | Keep both; only Hiring in nav (already) |
| 15 flat sidebar links (Overview, Campaigns, Content, Social, Catchment, Knowledge, Hiring, Pipeline, Workflows, Jobs, System, Agent-OS, Intelligence, Settings, Billing) | Overwhelming for a one-person operation; 5 of them are engineering/ops surfaces | **Group nav**: Marketing / Hiring / Advanced (collapsed) / Settings. Gate Catchment + Billing (below) |
| Catchment (patient catchment map) shown to every business | Aviva-specific healthcare feature leaking into all tenants | Show only when the business actually has catchment data |
| Billing & Plan page + pricing/checkout in a non-SaaS operation | SaaS artifact | `BILLING_ENABLED` default **false**; hide Billing nav + routes' UX when disabled. Code stays dormant (re-enable by env if ever needed) |
| Public `/register` self-serve signup | SaaS artifact; agency model onboards via `/admin` | Gate behind `SELF_SERVE_SIGNUP` (default false) → 404/redirect; operator console is the only intake |
| `DashboardController` (2,438 lines, ~70 endpoints) | God controller; works, but a refactor is high-risk/low-user-value right now | Defer extraction (documented; do opportunistically) |

## 4. Execution phases

### Phase 1 — Cut duplication & declutter (NOW)
1. Delete the 14 legacy `/dashboard/social/auth/*` routes; update `social.blade.php` OAuth button
   to `/oauth/{platform}/redirect`.
2. Sidebar rework in `layouts/app.blade.php`:
   - **Marketing**: Overview, Campaigns, Content, Social, Knowledge
   - **Hiring**: Hiring (hub → full board inside)
   - **Advanced** (collapsed by default, Alpine toggle): Pipeline, Workflows, Agent Jobs,
     System, Agent-OS, Intelligence
   - **Catchment**: only if the business has catchment locations
   - **Billing**: only if `config('billing.enabled')`
   - Settings pinned at the bottom (already)

### Phase 2 — Agency mode: onboarding + staff (NOW)
3. `BILLING_ENABLED` default → `false` in `config/billing.php` (grandfathering logic already
   guarantees every business gets ≥ free plan; enforcement was already default-off).
4. `SELF_SERVE_SIGNUP` (config `app.self_serve_signup`, default false): `/register` GET+POST
   guarded server-side; login page hides the "create account" link when off.
5. **Staff accounts**: on `/admin` tenant detail — "Add team member" (name/email/password →
   user with `business_id`, role `member`). This is the "hire staff to use it on a computer" path.
6. **Onboarding checklist** on `/admin` tenant detail: live checks — socials connected?
   Telegram bot configured? brand voice set? business profile complete? first campaign created?
   Each unchecked item links to the fix (impersonate → page).

### Phase 3 — Verify & deploy (NOW)
7. `php -l` on all touched files, `php artisan route:list` boot check, full PHPUnit suite.
8. Commit → push → auto-deploy (marketing.avivahealthcare.org pipeline). CI gate blocks deploy
   unless the suite is green.

### Deferred (roadmap, in priority order)
- **Approvals-first web queue**: a dedicated `/dashboard/approvals` page (today: overview bell +
  Social calendar + Telegram cards cover it).
- **DashboardController extraction** into SocialController / ContentCalendarController /
  KnowledgeController (mechanical; see readiness register G7-5 — sequenced after Gates 1-3 of
  the 2026-08-19 gate plan, once tenant isolation and orchestration correctness are locked in).
- **Telegram in-chat business switch** (B2 from PHASE2): bots are per-tenant by design; an
  operator-level bot would need a chat→business map. Revisit if one-bot-for-all is wanted.
- **Client-facing weekly report** (PDF/link) per business — agency deliverable.
- **Role permissions** beyond member/superadmin (approver vs viewer) when staff count grows.

## 5. Non-negotiables (malfunction guards already in place — do not regress)
- Telegram plain-text retry fallback on Markdown parse 400 (the "abrupt bot" fix).
- Moderation gate: nothing publishes unless `approved`/`auto_approved`.
- `SOCIAL_AUTO_POST_ENABLED=false` + `SOCIAL_DRY_RUN` flags for safe rollout.
- Rate-limit release (never `sleep()` in workers), circuit breaker, dead-letter table.
- Prompt-cache markers in `AnthropicService` (never strip).
- CI: deploy blocked unless PHPUnit green on pg16+redis services.
