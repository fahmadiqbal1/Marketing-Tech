# Phase 2 — Agency platform + smarter AI · Feature convergence

> Resumable. Branch `claude/saas-launch-readiness`. Goal: operator runs MANY client
> businesses' social marketing from one console and bills them monthly; make the AI
> genuinely smarter; fix the abrupt Telegram bot; verify every function.

## Method

Per functional area: brainstorm 10 features → score (Impact×3 + AgencyFit×2 + Feasibility×2 +
Smartness×1, each 1–5) → 3 elimination cycles → **top 3**. Then implement the cross-area shortlist.

Already shipped this phase (audit findings):

* ✅ **Telegram abrupt-behavior fix** — `sendMessage`/`editMessage` retry as plain text on a
  Markdown parse 400 (replies were being silently dropped). Root cause + fix committed.
* ✅ **AI upgraded to Claude Opus 4.8** — creative/vision tiers, temperature-guard for 4.7/4.8,
  correct cheaper $5/$25 pricing, stale opus-4-5 defaults fixed.

***

## Function A — Agency / multi-business management  *(core of the new goal)*

Top 3 (of 10): **A1** operator-created client businesses (don't rely on self-serve signup);
**A2** agency overview (all clients' plan/usage/health/revenue at a glance); A3 quick "manage
this client" entry (impersonate — already exists, link prominently).
Cut: white-label per client, sub-accounts, client-facing report PDFs, CSV export, per-client
theming, bulk actions, client tags, SLA timers (deferred).

## Function B — Telegram / conversational

Top 3: **B1** plain-text fallback (DONE); **B2** operator business-switch in chat ("manage
Aviva" / "switch to <client>") so one bot can run many clients; B3 richer error surfacing.
Cut: voice notes, inline search, multi-step wizards, scheduled digests, typing indicators,
quick-reply keyboards, message pinning (deferred).

## Function C — AI brain / content

Top 3: **C1** Opus 4.8 (DONE); **C2** per-business brand-voice block injected into every content
prompt (tone, audience, do/don't, banned words) — makes output on-brand per client; C3 model
tier override per business (premium clients → creative tier).
Cut: A/B headline gen, multi-variant, auto-translate, sentiment tuning, persona library,
fine-tune, RAG-per-client, image-style presets (deferred — some already exist).

## Function D — Social / campaigns / analytics

Top 3: **D1** agency-wide performance rollup; D2 per-client connected-platform health on the
admin tenant view (reuse SocialAccount.connection\_healthy); D3 scheduled-post overview.
Cut: competitor tracking, best-time-to-post ML, hashtag research, UTM builder, link-in-bio,
content recycling, approval SLAs (deferred).

***

## Implementation shortlist (this phase, highest impact first)

1. **A1 — Operator creates client businesses** from `/admin` (business + optional owner user,
   optional starting plan/trial). The literal "add multiple businesses" ask.
2. **C2 — Per-business brand voice** in `BusinessProfileService`/content prompts so every client's
   AI content is on-brand. Broad capability lift across content + telegram + planner.
3. **A2/D1 — Agency overview** numbers on the admin tenants page (clients, active subs, trials,
   monthly AI spend rollup, connected-account count).
4. **B2 — Telegram operator business-switch** (if budget allows; impersonation already covers the
   dashboard path).

Each: implement → lint/boot verify → commit.

***

## Status — ✅ shortlist delivered

* ✅ **B1** Telegram plain-text fallback (abrupt-bot fix).
* ✅ **C1** Claude Opus 4.8 across creative/vision tiers + correct pricing + temp-guard.
* ✅ **A1** Operator creates client businesses from /admin (business + owner + plan/trial).
* ✅ **A2/D1** Agency overview: month-to-date AI spend rollup + client stat cards.
* ✅ **C2** Operator-set per-client brand voice → injected into every content prompt.
* ⏭️ **B2** Telegram in-chat business-switch — DEFERRED: bots are per-tenant (own token);
  the operator manages any client via /admin impersonation, so an in-chat switch doesn't fit
  the architecture. Revisit only if a single shared operator bot is introduced.

Verification: `php artisan optimize` builds clean; 231 routes; ALL app PHP lints clean;
0 pending migrations; all Blade views compile. Tree clean, committed on branch.
