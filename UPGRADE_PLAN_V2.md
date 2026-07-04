# UPGRADE PLAN V2 — Careers Domains, HR Email Intake, Skill Leveling, Fresh Start

> Goal: per-client careers presence + email resume intake with AI top-5 filtering; leveled-up
> Marketing/Hiring agent skills; interview-style onboarding with website understanding; full
> pre-post review; fresh tenant slate. Scalable, token-efficient, no malfunctions.

## Expert opinions (recommended approaches, taken)

**One bot vs bot-per-business → BOT-PER-BUSINESS (keep current BYO model).**
Telegram rate-limits per bot (~30 msg/s); one shared bot becomes a single point of failure and
a single client-facing identity for every client. The platform already routes
`/webhook/telegram/{businessSlug}` per tenant with per-business tokens — this is the scalable
shape (each client can have "their" bot; you simply join each bot's chat). At >20 clients an
operator-level bot with in-chat business switching (deferred B2) becomes worth building.

**Custom careers domains → CNAME onto the platform + Host-header routing.**
`careers.calengsol.com` → CNAME → `marketing.avivahealthcare.org`; the app resolves the Host
header to a business (`business_profiles.careers_domain`) and serves their careers page at `/`.
SSL: issue via CyberPanel/Let's Encrypt per domain (5-min runbook, documented) — or client can
front with Cloudflare. No per-client vhost code needed.

**LinkedIn/Facebook job posting → post the job AS CONTENT through the existing social layer.**
LinkedIn's Jobs API requires partner status (months of approval). The honest, working path:
"Promote this job" creates a ContentCalendar entry (job title + hook + careers link) targeted
at LinkedIn/Facebook, flows through the SAME approval + auto-post pipeline as all content.
Recruitment posts get brand voice, moderation, scheduling for free.

**Resume email intake → forwarding + inbound webhook + AI screen + top-5 digest.**
Client keeps their address (careers@calengsol.com) and sets a forwarding rule to the
per-business intake address (`{slug}@in.<mail domain>` or the provider inbound address).
The existing `/api/webhook/inbound-email/{slug}` parses Mailgun/Postmark/SendGrid payloads →
Candidate + `ScreenCandidateJob` AI fit-score. NEW: a daily **Top-5 digest** per active job
(score-ranked) to the operator via Telegram + email; ALL candidates remain browsable in the
portal (nothing hidden, only prioritized).

**Empty draft tasks — BUG, root-caused.** `ProcessTrends` (every 4h) created
`ContentCalendar` rows with `draft_content = null` AND no `business_id` from a naive
word-frequency "trend" detector — 363 junk rows, plus untargeted ContentAgent runs (token
waste). Fix: per-business scoping, no empty rows (insights only + one scoped agent job max),
plus a model-level guard so nothing can create an empty draft again.

**Hooks recommended (and implemented):**
1. `ContentCalendar::creating` guard — reject empty `draft_content`/missing `business_id`
   (schema-level defense; would have prevented the 363-row bug).
2. `before_tool` hook on publish-capable tools re-asserting the moderation gate.
3. DB constraint after cleanup: `content_calendar.business_id` NOT NULL.
4. (Ops, already live) pull-based deploy timer + CI verify — keep.

## Skill leveling strategy (token-efficient)

The uploaded repo **arnabbagxd/brand-building-skills WAS ingested correctly** (verified in
prod `knowledge_base`, category `agent-skills`: google-ads, brand-strategy, email-marketing,
influencer, d2c, b2b, aso, naming, packaging, measurement, architecture, partnerships…).
Retrieval path: `BaseAgent::getRagCategories()` includes `agent-skills` → `ContextAssembler`
vector search injects only the semantically relevant chunks per task (cheap ANN, cached system
prompt) — so MORE skills ≠ more tokens; only the right slice is pulled.

Leveling = three layers:
1. **Skill manifests** (`AgentSkillsSeeder`): rewrite Marketing + Hiring skill packs as dense,
   checklist-style operating procedures (hook→value→proof→CTA frameworks, platform norms,
   screening rubrics) — high signal per token.
2. **Agent system prompts** (Marketing/Content/Hiring): add a compact "skill protocol" — always
   retrieve → apply framework → self-check against rubric before final answer.
3. **Embeddings warm**: `memory:backfill-embeddings` (already scheduled 6-hourly) covers new
   seeds; run once post-deploy.

## Execution waves

- **A — Fix + fresh start**: ProcessTrends rewrite (business-scoped, no empty rows),
  ContentCalendar creating-guard, `tenant:purge` artisan command + /admin "Delete client"
  (typed-confirmation), prod: backup → delete 363 junk rows → purge 3 old businesses.
- **B — Careers + HR intake**: `careers_domain` + Host routing; "Promote job" → social
  calendar entry; Top-5 candidate digest (Telegram+email, daily per active job); intake
  forwarding runbook page in Hiring UI.
- **C — Onboarding interview**: admin create-client + onboarding ask: website URL, social
  URLs, careers domain, intake email → `UnderstandBusinessJob` scrapes site (server-side,
  bounded), summarizes with standard tier → BusinessProfile + business-scoped knowledge.
- **D — Skill leveling**: seeder rewrite + agent prompt upgrades (as above).
- **E — Review flow**: portal calendar card shows FULL draft + media before approve (no
  truncation), Telegram approval card parity. Verify end-to-end.
- **F — Deploy**: suite green → release pipeline → live verify → backfill embeddings → seed
  skills on prod.
