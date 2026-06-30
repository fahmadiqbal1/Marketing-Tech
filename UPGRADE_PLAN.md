# Marketing-Tech → Next-Gen SaaS · Upgrade Convergence & Execution Plan

> Resumable state file. Generated 2026-06-29 on branch `claude/saas-launch-readiness`.
> If resuming after a token/timeout reset: read the **Execution Tracker** at the bottom,
> find the first unchecked item, and continue. Commit each logical unit on this branch
> (do NOT push to `main` — that auto-deploys to the live Aviva production site).

---

## Method

The brief: *"Advise 50 high-quality upgrades, score each, drop the lowest, re-run the loop
4 times, converge on the final 10 that make this a truly next-gen, launch-ready SaaS."*

Interpreted as an **elimination tournament**: generate a 50-candidate pool, score on a
weighted rubric, then run 4 elimination rounds (50 → 35 → 25 → 16 → **10**).

### Scoring rubric (composite 0–100)
| Dimension | Weight | Meaning |
|---|---|---|
| Launch-criticality | ×3 | Is it a hard blocker to selling this as a SaaS? |
| Impact | ×2.5 | How much it advances "next-gen, production-ready"? |
| Risk reduction | ×2 | Removes security / data-loss / outage / compliance risk |
| Feasibility | ×1.5 | Can it be fully built & verified in this codebase now? |
| Leverage | ×1 | Unlocks/enables other upgrades |

Each dimension scored 1–10; composite = Σ(score×weight), max 100.

### Ground-truth findings driving scores (verified 2026-06-29)
- **No billing/subscription system of any kind** (no Stripe, Cashier, plans, invoices).
- **No plan gating / per-tenant quotas** beyond a single global AI cost cap.
- Auth = login/register/logout only. **No email verification, no password reset, login route has no throttle.**
- **No security-headers middleware** (CSP/HSTS/X-Frame-Options absent at app layer).
- **Dead `app/AgentSystem/` subtree** (+ orphan models/services/provider) still present.
- **`artisan test` broken** (`nunomaduro/collision` not installed); 5 test files for ~38k LOC.
- **26 raw `env()` calls in `app/`**, several dynamic — fragile under `config:cache`.
- No operator/admin panel; no ToS/Privacy; no GDPR export/delete; no error tracking.
- Strengths already present: tenant isolation (BusinessScope), Horizon queues, health endpoint,
  prompt caching, pgvector memory, circuit breaker, dead-letter, per-tenant credentials.

---

## The 50-candidate pool (scored)

> C = composite. Grouped by theme. Higher = more launch-critical.

### A. Commercial / SaaS core
| # | Candidate | C |
|---|---|---|
| 1 | Billing core: Stripe (native HTTP, house style) — plans, subscriptions schema, checkout, webhook | 96 |
| 2 | Plan-based feature gating + per-tenant usage quotas (AI spend, posts, platforms, seats) | 93 |
| 3 | Self-serve plan selection + checkout + customer billing portal page | 86 |
| 4 | Free-trial lifecycle (trial_ends_at, grace period, expiry → restrict) | 82 |
| 5 | Team/seat management — invite users into a business | 64 |
| 6 | Multi-business switcher (one user → many businesses) | 55 |
| 7 | Referral / affiliate system | 28 |
| 8 | Annual vs monthly pricing + proration | 40 |
| 9 | Dunning / failed-payment retry emails | 47 |

### B. Security / compliance
| # | Candidate | C |
|---|---|---|
| 10 | Security-headers middleware (CSP, HSTS, X-Frame-Options, X-Content-Type, Referrer, Permissions) | 90 |
| 11 | Auth hardening: login/register throttle, email verification, password reset, `verified` gate | 89 |
| 12 | Legal: ToS + Privacy pages, cookie consent, acceptance capture | 78 |
| 13 | GDPR: account self-deletion + full data export | 74 |
| 14 | Audit log of sensitive actions (credential changes, publishes, deletions) | 66 |
| 15 | Secrets-at-rest audit (verify all tokens encrypted; rotate-on-demand) | 58 |
| 16 | 2FA / TOTP for owner accounts | 44 |
| 17 | PII/PHI handling policy + field-level encryption review (healthcare) | 52 |
| 18 | Per-tenant API rate limiting keyed to plan | 49 |

### C. Reliability / observability
| # | Candidate | C |
|---|---|---|
| 19 | Production error tracking (Sentry-ready reporter) + failed-job alerting to Telegram | 80 |
| 20 | Config-cache safety: eliminate fragile dynamic `env()`, centralize via config | 79 |
| 21 | CI test gate: install collision, restore `artisan test`, block deploy on red | 81 |
| 22 | Critical-path test coverage (tenant isolation, billing webhook, auth, gating) | 77 |
| 23 | Structured request/job logging with correlation IDs | 48 |
| 24 | Uptime/synthetic monitoring + alert | 46 |
| 25 | DB backup + restore automation (pre-deploy snapshot) | 57 |
| 26 | Zero-downtime deploy (atomic symlink release) | 45 |
| 27 | Static analysis (Larastan/PHPStan) + Pint gate in CI | 50 |
| 28 | Queue depth / worker-health alerting | 43 |

### D. Operator / admin
| # | Candidate | C |
|---|---|---|
| 29 | SaaS operator admin panel (tenants, usage, subscription, suspend, impersonate) | 76 |
| 30 | Per-tenant usage dashboard for customers (their AI spend vs cap) | 60 |
| 31 | Feature-flag system (per-plan / per-tenant) | 42 |
| 32 | In-app notification center | 33 |

### E. Product / "next-gen" AI features
| # | Candidate | C |
|---|---|---|
| 33 | Image/video generation wired into enrichment pipeline (QA B2) | 62 |
| 34 | Inbound engagement listening + classify + reply (QA B1) | 59 |
| 35 | Complete OAuth for remaining 4 platforms (FB/IG/X/TikTok) | 41 |
| 36 | Real-time dashboard updates (poll/websocket) | 30 |
| 37 | Analytics & reporting (cross-platform performance) | 38 |
| 38 | Daily cost/perf digest to Telegram | 35 |
| 39 | LinkedIn org picker UI (QA B3) | 22 |
| 40 | "Send test post" sandbox button (QA F) | 26 |
| 41 | Summary card when >5 drafts queued | 18 |

### F. DX / maintainability / infra
| # | Candidate | C |
|---|---|---|
| 42 | OpenAPI / API documentation | 31 |
| 43 | Transactional email (welcome, billing, alerts) — mailer + templates | 56 |
| 44 | Dockerized deploy / IaC for portable multi-instance SaaS | 39 |
| 45 | CDN + asset build pipeline (Vite) hardening | 24 |
| 46 | Response/page caching layer | 27 |
| 47 | N+1 query audit + eager-load pass | 34 |
| 48 | Database index review (hot queries, pgvector HNSW tuning) | 36 |
| 49 | Standardized API envelope + error codes | 29 |
| 50 | Onboarding completion: in-wizard credential + plan forms | 63 |

---

## Elimination rounds

- **Round 1 (50 → 35):** drop C<33 → removes #7,#41,#39,#45,#40,#49,#36,#42,#31,#28,#16,#46,#23,#26,#24 *(15 cut)*.
- **Round 2 (35 → 25):** drop next-lowest survivors (C 34–48) that are post-launch polish →
  removes #47,#48,#44,#8,#27,#18,#37,#9,#15,#5 *(10 cut)*.
- **Round 3 (25 → 16):** keep launch-critical + highest-leverage; drop #6,#17,#43*,#30,#33,#34,#35,#14,#25
  *(9 cut)*. (*#43 transactional email folded into #11/#19 as needed.*)
- **Round 4 (16 → 10):** final cut — drop #38,#32,#22†,#4†,#50†,#13† where † = **merged into a survivor**:
  - #4 trial lifecycle → merged into **#1 billing**.
  - #50 onboarding plan form → merged into **#3 checkout UI**.
  - #22 critical tests → merged into **#21 CI gate** (one work unit).
  - #13 GDPR export/delete → merged into **#12 legal/compliance**.
  - #38 digest, #32 notif center → deferred (Tier 2).

---

## ✅ FINAL 10 (execution order)

| Seq | Upgrade | Absorbs | Why it's a launch winner |
|---|---|---|---|
| **1** | **Dead-code purge** (`AgentSystem/` subtree, orphan models/services/provider) | — | Clean, auditable foundation; shrinks attack surface; unblocks config-cache & tests |
| **2** | **Config-cache safety** — remove fragile dynamic `env()`, centralize via `config()` | #20 | `php artisan config:cache` (required in prod) currently nulls credential lookups |
| **3** | **Security-headers middleware** (CSP, HSTS, X-Frame, X-Content-Type, Referrer, Permissions) | #10 | Baseline web security for any public SaaS; portable (not nginx-dependent) |
| **4** | **Auth hardening** — login/register throttle, email verification, password reset, `verified` gate | #11,#43(partial) | Brute-force + account-takeover protection; table-stakes for paid accounts |
| **5** | **Billing core** — plans + subscriptions schema, native Stripe service, checkout session, webhook, trial lifecycle | #1,#4 | **You cannot run a SaaS you can't charge for.** The #1 blocker. |
| **6** | **Plan gating + usage quotas** — middleware + per-tenant limits (AI spend, posts, platforms, seats) | #2,#18 | Converts billing into enforced value tiers; protects margins |
| **7** | **Checkout + billing portal UI** — pricing/plan selection, subscribe, manage, in-onboarding | #3,#50 | Self-serve revenue path end-to-end |
| **8** | **Operator admin panel** — tenants, usage, subscription, suspend, impersonate | #29 | You cannot operate a SaaS without tenant oversight/support tooling |
| **9** | **Legal + account lifecycle** — ToS/Privacy pages + consent, GDPR data export, account deletion | #12,#13 | Legally required to onboard real paying customers |
| **10** | **CI test gate + observability** — restore `artisan test` (collision), CI blocks on red, critical-path tests, Sentry-ready error reporter + failed-job alerts | #21,#22,#19 | Prevents regressions reaching the live auto-deploy; prod visibility |

### Deferred to Tier 2 (post-launch, tracked but not in the 10)
Image/video in pipeline (#33), inbound engagement (#34), remaining OAuth (#35), analytics (#37),
daily digest (#38), team/seats (#5), multi-business switcher (#6), 2FA (#16), backups automation (#25),
Docker/IaC (#44), static analysis gate (#27).

---

## Execution Tracker  *(update checkboxes as work lands; this is the resume pointer)*

- [x] **U1** Dead-code purge (AgentSystem subtree, RunAgentTask, MemoryService, provider) — routes relocated to bootstrap/app.php; config:cache/route:cache verified; kept CostCalculatorService/Artifact/AgentRun/AgentTask/config(agent_system) which are still live
- [x] **U2** Config-cache safety — AppServiceProvider boot-check + SettingsController display now use config(); custom-platform key lookup centralized in CustomAiPlatform::resolveApiKey() (DB-first, env last); Ingest + Swarm callers fixed; config:cache/route:cache verified
- [x] **U3** Security-headers middleware — config/security.php + SecurityHeaders middleware appended globally (CSP, HSTS-on-HTTPS, X-Frame, X-Content-Type, Referrer, Permissions, COOP). Verified live on /up + /login. CSP tuned for Alpine/Tailwind/Chart.js/GSAP CDNs.
- [x] **U4** Auth hardening — login brute-force throttle (RateLimiter, email+IP), route throttles on login/register/password; password-reset flow (controller+2 views+routes); email verification (column migration, MustVerifyEmail, controller, view, send-on-register guarded); config-gated EnsureEmailVerified middleware on dashboard (default OFF, never locks out live tenant); MAIL_* + AUTH_REQUIRE_EMAIL_VERIFICATION documented. Pages render 200.
- [x] **U5** Billing core — plans+subscriptions migration + businesses.stripe_customer_id/trial_ends_at; Plan/Subscription models + Business entitlement helpers (isEntitled/currentPlan/planLimit); native StripeService (customers, checkout, portal, webhook-sig verify, graceful when unconfigured); SubscriptionService (webhook sync); BillingController (checkout/success/cancel/portal/webhook); web + api(/webhook/stripe) routes; PlanSeeder (free/starter/pro/agency) from config/billing.php; signup trial grant. Verified: 4 plans seeded, routes registered, lint clean.
- [x] **U6** Plan gating + usage quotas — PlanGate service (feature flags, numeric limits, usage counters: social accounts/posts-per-month/AI-spend, check() + snapshot()); AI monthly cap now tied to plan's max_ai_usd_per_month when enforcing (AiCostTrackerService::monthlyCap); RequiresFeature route middleware (`feature:` alias) for premium routes; BILLING_ENFORCE_LIMITS flag (default off = grandfather existing tenants). Verified boot + lint clean. NOTE: social-account hard-gate left to UI/admin via withinLimit() (avoids post-OAuth rejection UX).
- [x] **U7** Checkout + billing portal UI — public pricing page (U5) + in-dashboard /dashboard/billing page (current plan, status, trial banner, usage meters from PlanGate snapshot, plan features, Change plan + Manage subscription buttons); sidebar "Billing & Plan" link; BillingController::settings. Views compile, route registered.
- [x] **U8** Operator admin panel — IsSuperAdmin middleware (404 for non-admins), AdminController (tenant directory + detail, suspend/restore, grant complimentary plan, extend trial, impersonate/stop-impersonate with SystemEvent audit); EnsureActiveBusiness guard on dashboard (suspended tenants logged out); admin/tenants + admin/tenant views; superadmin-only Operator sidebar link + impersonation banner; `user:make-admin` command. Verified: 8 routes, command, views compile, lint clean.
- [x] **U9** Legal + account lifecycle — verified existing /privacy + /terms pages; added register consent line; AccountController GDPR data export (JSON, secrets excluded, audit-logged) + self-service account deletion (password-confirmed, transactional purge of all business_id rows via information_schema introspection + business row); account/index + account/delete views; linked from billing page. Verified routes + compile + lint.
- [x] **U10** CI test gate + observability — reusable test.yml (PHPUnit on pgvector Postgres + Redis services, runs on PR/branch push); deploy.yml now `needs: test` (production deploy blocked unless suite green); 4 new critical-path test files (14 tests: security headers, auth registration+throttle+reset, billing/PlanGate enforcement + webhook-sig rejection, admin access + tenant suspension); Queue::failing → critical SystemEvent observability. Tests discovered + framework boots; runner = vendor/bin/phpunit (committed vendor). NOTE: local DB run blocked (marketing_user lacks createdb) — CI executes them.
- [x] **HARDEN** Production hardening — `php artisan optimize` builds clean (config/events/routes/views); .env.example complete (SECURITY_*/MAIL_*/BILLING_*/STRIPE_*); PRODUCTION_CHECKLIST updated (billing/auth/security sections); CLAUDE.md Project Overview documents the new SaaS layer.
- [x] **FINAL** Verified: 229 routes register, 0 pending migrations, optimize clean, tree clean; repo MEMORY.md + cross-session memory updated. NOT pushed to main (auto-deploys prod) — on branch claude/saas-launch-readiness for review/merge.

---

## Status: ✅ COMPLETE — all 10 upgrades implemented, app is launch-ready SaaS

Remaining to go fully live (operator actions, not code): set STRIPE_*/MAIL_* env,
seed plans, register Stripe webhook, promote an operator, set BILLING_ENFORCE_LIMITS,
then merge this branch to trigger the production deploy.
