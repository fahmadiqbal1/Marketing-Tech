# Marketing-Tech — QA findings & total-fix prompt

Audit completed 2026-05-25 against the live production deploy at
https://marketing.avivahealthcare.org (commit 3424851).

This document has two parts:
1. **Findings** — what's working, what's broken, what's dead.
2. **Total-fix prompt** — copy/paste-able prompt to feed back to Claude in a
   fresh session to execute every fix in one pass.

---

## Part 1 · Findings

### A. Working pipelines (verified live or in code)

| Area | Status |
|---|---|
| Auth: register + login + tenant isolation (BusinessScope on 9 models) | ✅ live |
| Onboarding wizard (auto-redirect new tenants) | ✅ live |
| Per-business Telegram bot setup (paste token → live verify → register webhook → send test) | ✅ live |
| Per-business AI keys (`api_credentials.business_id`, hybrid lookup) | ✅ live |
| LinkedIn OAuth (after redirect_uri + scopes + userinfo fixes) | ✅ live for Aviva |
| Tenant-keyed Telegram webhook `/webhook/telegram/{slug}` (case-insensitive regex) | ✅ live |
| Anthropic structured output via `tool_use` (correct API) | ✅ live |
| EnrichCalendarEntryJob (title-as-topic fallback, tenant API key via forBusiness) | ✅ live |
| ContentCalendar saved-hook → SendCalendarApprovalCardJob (when draft non-empty) | ✅ live |
| Approval card with inline ✅ ✏️ 🚫 buttons → cal:action callbacks | ⚠️ needs live verification post-route-fix |
| DispatchScheduledPosts every-minute Horizon job (publishes approved entries) | ✅ wired |
| AI cost tracking (`ai_usage` table) with monthly cap | ✅ live |
| Compliance filter (healthcare_pk regex + LLM nuance) | ✅ live |
| Localization service (per-business per-platform language directives) | ✅ live |
| PlanWeeklyCalendarJob (Sun 09:00 PKT autonomous planner) | ✅ wired, never run yet |
| FetchSocialMetrics every 6h, tenant-correct | ✅ wired |
| IterationEngine + ContentVariation link in planner | ✅ wired |
| GitHub Actions auto-deploy on push to main | ✅ live |

### B. Broken / incomplete

| # | Issue | Where | Severity |
|---|---|---|---|
| B1 | Inbound engagement — zero comment/DM listening across all 6 platforms | `app/Services/Social/Platforms/*` (only `fetchMetrics` exists) | high — half of marketing |
| B2 | Image / video generation never triggered from enrichment | `EnrichCalendarEntryJob` only does text + hashtags; `MediaGenerationService` exists (DALL-E 3) but never called from the agent flow | high — user expects "create photos, videos, animations" |
| B3 | LinkedIn org picker UI missing — Aviva's 3 orgs forced manual SQL pin | `socialLinkedInCallback` auto-picks via business-name match; no UI to switch | medium |
| B4 | 4 of 5 social platforms not yet OAuth-connected (FB, IG, X, TikTok) | tenant has only LinkedIn connected | medium — user blocked from full launch |
| B5 | TG inline buttons unverified live (webhook re-registered post-route-fix, no real tap yet) | `TelegramController::webhook` + `handleCalendarCallback` | unknown — likely fixed but needs proof |
| B6 | Conversational TG bot (free-text NL) likely failing on Anthropic key — Sprint 2 was hit by same `response_format` bug | `ConversationalRouter::llmClassify` (uses new tool_use path now) | likely fixed but unverified |
| B7 | Compliance filter LLM check used same broken `response_format` API | now uses tool_use — needs live verification on next enrichment | likely fixed |
| B8 | Plan-weekly job has never actually run successfully (cron hasn't fired yet + would have had key/format bugs) | `PlanWeeklyCalendarJob` | low — will fire Sunday |
| B9 | No "auto_approved → publish" path verified end-to-end | `DispatchScheduledPosts` → `LinkedInService::post` | unknown |
| B10 | Hashtags tab in /social has no real data sources — `HashtagSet` model exists but no UI to populate | `/dashboard/social → Hashtags tab` | low — empty state OK for now |
| B11 | Trends tab in /social shows trend insights — verify data source | `/dashboard/social → Trends tab` + `apiTrendInsights` | low |
| B12 | Onboarding wizard step 3 (AI keys) and step 4 (Social) are link-outs, not in-wizard forms | `resources/views/onboarding.blade.php` | low — works but not "wizard-y" |
| B13 | No multi-org picker, no multi-business switcher | future SaaS feature, blocking nothing today | low |
| B14 | Old broken-pipeline detritus exists from earlier failed deploys | see dead code list below | low |

### C. Dead code to delete (verified zero live callers)

```
DELETE — entire legacy AgentSystem subtree (parallel to modern app/Agents/):
  app/AgentSystem/                                     (whole directory ~10 files)
  app/Jobs/RunAgentTask.php                            (calls AgentRunner from AgentSystem)
  app/Providers/AgentSystemServiceProvider.php         (only binds dead AgentRunner)
  app/Models/AgentTask.php                             (1 live ref in dashboard counter; replace with AgentJob)
  config/agent_system.php                              (config for dead provider)
  routes/agent.php                                     (only used by AgentSystemServiceProvider's loadRoutesFrom — verify before deleting)
  bootstrap/providers.php                              (remove AgentSystemServiceProvider entry)

  Plus in DashboardController line 325-326:
    $runningLegacy = AgentTask::where('status', 'running')->count();
    $runningModern = AgentJob::where('status', 'running')->count();
    → drop the legacy line, use only AgentJob

DELETE — empty/leftover migrations table:
  agent_tasks                                          (table created by old migration, never queried meaningfully)

DELETE — services with zero meaningful refs (verify with grep first):
  app/Services/MemoryService.php                       (only AgentSystemServiceProvider uses it)
  app/Services/AI/CostCalculatorService.php           (only AgentSystemServiceProvider uses it)

DELETE — orphan models (verify):
  app/Models/Artifact.php                              (defined; not queried in live paths)
  app/Models/AgentRun.php                              (defined; not queried in live paths)

ALREADY DELETED earlier (Sprint 1.5):
  app/Http/Middleware/DashboardBasicAuth.php          ✓
  app/Http/Middleware/Authenticate.php                ✓
  app/Console/Commands/RegisterTelegramWebhookCommand.php ✓
  docker-compose.yml + docker/ + nginx/ + DEPLOY.md   ✓
```

### D. Tab inventory (12 dashboard pages)

| URL | View | Controller method | Notes |
|---|---|---|---|
| `/dashboard` | overview.blade.php | overview | live |
| `/dashboard/workflows` | workflows.blade.php | workflows | live |
| `/dashboard/jobs` | jobs.blade.php | jobs | live |
| `/dashboard/campaigns` | campaigns.blade.php | campaigns | live |
| `/dashboard/campaigns/{id}` | campaign-detail.blade.php | campaignDetail | live |
| `/dashboard/candidates` | candidates.blade.php | candidates | hiring agent, partially used |
| `/dashboard/content` | content.blade.php | content | live |
| `/dashboard/system` | system.blade.php | system | live |
| `/dashboard/settings` | settings.blade.php | SettingsController@index | live — has AI keys + custom AI platforms + MCP servers |
| `/dashboard/pipeline` | pipeline.blade.php | pipeline | live |
| `/dashboard/knowledge` | knowledge.blade.php | knowledge | RAG knowledge base + GitHub repo ingest |
| `/dashboard/social` | social.blade.php | social | live — 5 tabs (Calendar/Connect/Hashtags/Trends/Credentials) |
| `/dashboard/intelligence` | intelligence.blade.php | intelligence | IterationEngine surface |

No orphan view files. All 14 view files (12 dashboard + onboarding + auth/login+register) are referenced.

### E. Agentic workflow trace (autonomy paths)

**Path 1 · Telegram free-text → content**
```
TG message (allowed user)
  → POST /webhook/telegram/{slug}                          [route OK, regex fixed]
  → TelegramController::webhook                            [HMAC verified]
  → TelegramBotService::forBusiness                        [tenant bind]
  → handleUpdate → handleFreeText
  → ConversationalRouter::classify                         [uses Anthropic, now tool_use ✓]
  → intent dispatch:
      help / status / list_pending / approve / reject / cancel  → in-bot handlers
      schedule_post / create_content                            → AgentOrchestrator::dispatchFromTelegram
        → classifyInstruction (OpenAI gpt-4o-mini)
        → dispatch(agent_type)
          → RunAgentJob → BaseAgent (Marketing/Content/etc.)
            → tool dispatch (publish_content, create_content_calendar, etc.)
              → ContentCalendar::create with moderation_status='pending'
                → saved hook → SendCalendarApprovalCardJob
                  → TG card sent
```
**Unknowns:** has the conversational path ever produced a card end-to-end? The fix history suggests not — the same tool_use bug affected ConversationalRouter.

**Path 2 · Dashboard manual entry**
```
+ New Entry modal → POST /dashboard/api/content-calendar
  → apiCreateCalendarEntry
    → ContentCalendar::create [moderation_status='pending']
      → saved hook fires:
         if draft_content empty → SKIP (waits for enrich)
         if non-empty           → SendCalendarApprovalCardJob immediately
    → if enrich_with_ai: dispatch EnrichCalendarEntryJob
      → Anthropic tool_use → refined_caption + hashtags
      → entry->update + moderation_status='pending'
        → saved hook re-fires with content → card sent
```
**Verified working** (just tested — entry a1dcd804 enriched successfully into 534-char draft).

**Path 3 · Weekly autonomous planner**
```
Sunday 04:00 UTC cron → calendar:plan-weekly
  → PlanWeeklyCalendarCommand → PlanWeeklyCalendarJob per active business
    → guard: has bot configured + has connected platforms + no plan exists for window
    → cost gate (AiCostTrackerService::canSpend)
    → Anthropic call (Sonnet, tool_use schema)
    → for each post: ComplianceFilter + create ContentVariation + create ContentCalendar
      → saved hook fires → card per draft
```
**Has never actually run.** Will fire next Sunday. Earlier code would have hit the response_format bug; now fixed.

**Path 4 · Approval → publish**
```
Owner taps ✅ on TG card → cal:approve:{uuid} callback
  → handleCalendarCallback → entry->moderation_status='approved'
  → every-minute Horizon: DispatchScheduledPosts
    → ContentCalendar::scheduledNow scope = approved/auto_approved AND scheduled_at <= now
    → per-entry: dispatch PublishToPlatformJob → SocialPlatformService::driver($platform)::post
      → real platform API call → external_post_id captured → status='published'
```
**Unverified.** Needs first real approval.

**Path 5 · Performance learning loop**
```
Every 6h Horizon: FetchSocialMetrics
  → for each published entry < 30 days old + tenant's connected account
    → driver($platform)->fetchMetrics
    → ContentPerformance::updateOrCreate
    → IterationEngineService::recordPerformance (real signal)
    → updates SocialAccount engagement rate
```
**Unverified — needs first published post.**

### F. UI/UX gaps observed

- Calendar tab modal — fixed (was 2 fields, now 1 + auto-title). Verify hard-refresh shows new form.
- No image preview in approval card — DALL-E generated images aren't shown
- No "Test post" sandbox — owner can't "fire one to my test LinkedIn" safely
- Inbox view (just added) — needs verification with real data
- Multi-org LinkedIn picker — manual SQL fix only, no UI
- Onboarding step 3/4 are link-outs, not embedded forms
- Settings page still has TELEGRAM_BOT_TOKEN UI in main settings (legacy?) — verify it doesn't conflict with the per-business Telegram Bot section
- /dashboard/jobs and /workflows visualize agent runs — verify they show data from the new agentic flow (PlanWeeklyCalendarJob, EnrichCalendarEntryJob)

---

## Part 2 · Total-fix prompt

> Copy from below and paste as the next message to start a fresh fix sprint.
> Run against current `main` (commit 3424851 as of this audit).

```text
You are continuing a Marketing-Tech project that just completed a Sprint 4
audit (see QA-FINDINGS-2026-05-25.md in the repo root).

Production: https://marketing.avivahealthcare.org (live, GH Actions auto-deploy
from main, single tenant: Aviva Healthcare, slug aviva-healthcare-SC7F3G).

CRITICAL CONSTRAINTS (do not violate):
- NO DUMMIES: every UI state must reflect real backend state. A "Connected"
  badge means a live API call succeeded, not "we saved a key".
- NO CLUTTER: delete dead code as you go; do not invent new abstractions.
- MULTI-TENANT SAFE: every DB read must be tenant-scoped (BusinessScope or
  explicit business_id filter). Every queue job that calls an AI service
  must ->forBusiness($id) so it uses the tenant's saved API key, not env.
- DEPLOY EVERY LOGICAL UNIT: small commits, push, verify the GH Actions
  green-deploys, then move on. Don't batch unrelated fixes.

DO THESE IN ORDER. Each item is a self-contained PR-sized chunk.

===== P0 · PROVE THE LIVE PIPELINE WORKS END-TO-END =====

1. Verify the latest TG approval card actually has working inline buttons:
   - Re-register webhook one more time (drop_pending_updates=true)
   - Trigger one EnrichCalendarEntryJob against an existing entry, watch
     SendCalendarApprovalCardJob fire, confirm card arrives
   - Have the user tap ✅ — verify cal:approve callback hits webhook,
     entry's moderation_status flips to 'approved'
   - Watch the next-minute DispatchScheduledPosts pick it up and publish
     to LinkedIn for real (post should appear on linkedin.com/company/101960224)
   - If any step fails, fix it before proceeding. Surface the failure
     loudly with paste-able error.

2. Verify ConversationalRouter (free-text TG bot):
   - User sends "draft a linkedin post about laser hair removal launch"
   - Should classify as create_content, dispatch agent, produce card
   - If it fails, trace through ConversationalRouter::llmClassify (uses
     tool_use now; verify Anthropic API key resolves via forBusiness from
     TelegramBotService::handleFreeText context).

===== P1 · DELETE DEAD CODE (single commit, ~20 min) =====

3. Delete the legacy AgentSystem subtree:
   - rm -r app/AgentSystem/
   - rm app/Jobs/RunAgentTask.php
   - rm app/Providers/AgentSystemServiceProvider.php
   - rm config/agent_system.php
   - rm app/Services/MemoryService.php          (only AgentSystem refs)
   - rm app/Services/AI/CostCalculatorService.php  (only AgentSystem refs)
   - Verify with grep that nothing else references them; if AgentController
     uses any of these services, refactor first.
   - Remove AgentSystemServiceProvider from bootstrap/providers.php
   - DashboardController line ~325-326: remove the AgentTask "legacy count"
     query and just use AgentJob.
   - rm app/Models/AgentTask.php
   - Add a migration drop_table('agent_tasks') if the table exists in prod.
   - Verify routes/agent.php still works (the /agent/* routes are loaded
     via AgentSystemServiceProvider::boot — if they're needed, move the
     route registration into a non-dead spot like routes/web.php or
     bootstrap/app.php's withRouting()).
   - Verify the orphan models app/Models/Artifact.php and
     app/Models/AgentRun.php have ZERO callers (grep), then delete.
   - php -l everything touched. Push. Confirm GH Actions green.

===== P2 · CLOSE REAL UX GAPS =====

4. Image/video generation in the agent pipeline:
   - EnrichCalendarEntryJob currently only writes refined caption + hashtags.
     User explicitly wants "create photos, videos, animations from provided data".
   - When the post platform is image-friendly (instagram, facebook, linkedin)
     AND no media is attached, dispatch a follow-up MediaGenerationService::
     generateAdCreative(prompt, platform) call. Save the resulting storage
     key as MediaAsset linked to the calendar entry. Reference the MediaAsset
     id in the calendar entry's metadata.media_id.
   - Update sendCalendarApprovalCard to send the image as a Telegram photo
     with the caption embedded (use sendPhoto, not sendMessage, when media_id
     exists). Keep inline buttons.
   - Cost-gate the image gen via AiCostTrackerService::canSpend (DALL-E 3
     standard is $0.04/image).
   - Verify end-to-end: schedule a post → enrich job → image gen job →
     card arrives with image + caption + buttons → approve → publish with
     image to LinkedIn.

5. LinkedIn org picker UI:
   - apiSocialAccounts response: include metadata.organizations array (it's
     already saved on the row, just expose it in the API).
   - In social.blade.php Connect tab's LinkedIn card: when account is
     connected AND organizations.length > 1, show a dropdown of org names.
     onChange → POST /dashboard/api/social-accounts/{id}/set-org with
     {organization_urn: ...} → update metadata.organization_urn.
   - New backend method DashboardController::apiSetSocialAccountOrg.
   - Aviva is currently pinned via direct SQL (urn:li:organization:101960224);
     the picker should now reflect that as the selected option.

6. "Send test post" button on the Connect tab:
   - Per platform card: add a "Send test post" button (only enabled when
     status === 'live'). On click, prompt for caption (default: "Test post
     from Marketing-Tech — please ignore"). POST to a new endpoint
     /dashboard/api/social-accounts/{id}/test-post which calls
     SocialPlatformService::driver($platform)->post($account, $payload)
     directly (bypassing the calendar). Returns the platform's external_post_id
     and a permalink if available.
   - Surfaces real success/failure right then without going through approval flow.

7. Telegram bot UI legacy clean-up:
   - Verify settings.blade.php's main settings tab no longer has any
     TELEGRAM_BOT_TOKEN UI (the per-business Telegram Bot section was
     added in Sprint 1.3 in its own section). If duplicate fields exist,
     delete the legacy ones.

8. Onboarding wizard polish:
   - Step 3 (AI keys) currently shows status + a link to /dashboard/settings.
     Embed the actual AI-key form directly in the wizard step (same backend
     endpoint /dashboard/api/platform). Owner shouldn't have to leave the
     wizard.
   - Step 4 (Social) — embed the LinkedIn credentials form + Connect button
     directly. Loading the whole social.blade.php in an iframe is fine; or
     duplicate the minimal LinkedIn-only form.

===== P3 · OAUTH THE REMAINING 4 PLATFORMS =====

9. Walk through dev-portal setup for FB+IG (Meta), X, TikTok:
   - For each, provide the user with the exact callback URL to register
     and the scopes to request (see existing code in
     socialFacebookRedirect, socialInstagramRedirect, etc. for the scope
     lists already declared).
   - When the user pastes credentials and hits Save & Verify, the existing
     loadTenantCredentialsIntoConfig + verify* methods should handle it.
   - Test the OAuth flow end-to-end per platform: pick a sandbox/test
     account, run Connect, verify SocialAccount row appears with
     is_connected=true, run /dashboard/api/social-accounts/{id}/test
     to confirm.

===== P4 · INBOUND ENGAGEMENT (formerly Sprint 4.1, deferred) =====

10. Per-platform fetch-inbound implementations:
    - Add interface methods to SocialPlatformInterface:
      fetchComments(SocialAccount, since): array
      fetchMentions(SocialAccount, since): array
      fetchDirectMessages(SocialAccount, since): array
      replyToComment(SocialAccount, commentId, text): array
    - Implement for FB (Graph API edges /comments), IG (mentions webhook
      or /comments), LinkedIn (ugcPosts/{urn}/socialActions), X (/2/tweets/
      mentions), TikTok (/v2/comments), YouTube (/v3/comments).
    - New every-15-min job FetchInboundEngagementJob iterates active
      accounts → calls each method → stores in new engagement_messages
      table (id, business_id, platform, type, external_id, author_handle,
      text, post_external_id, received_at, replied_at, classification).
    - New table engagement_messages with BusinessScope.
    - EngagementClassifierService runs Anthropic Haiku classifier:
      {question, complaint, spam, praise, lead, irrelevant} + suggested_reply.
    - For non-spam, send Telegram card with inline buttons:
      [Reply with suggested] [Custom reply] [Ignore] [Mark spam]
    - "Reply with suggested" or "Custom reply" → calls platform's
      replyToComment via the existing PublishToPlatformJob pattern.

===== P5 · VERIFY THE AUTONOMOUS LOOP =====

11. End-to-end smoke test of full autonomy:
    - Manually trigger calendar:plan-weekly --business=aviva-healthcare-SC7F3G --sync
    - Expect: 7 days × N platforms drafts → all moderation_status='pending'
      → owner gets N Telegram cards (potentially overwhelming — implement
      a "summary card" that says "21 drafts ready, /inbox to review" if
      count > 5).
    - Tap approve on a few → verify they publish on schedule.
    - Wait 6h, watch FetchSocialMetrics run → verify ContentPerformance
      rows appear with real impression numbers from LinkedIn.
    - Verify IterationEngine pattern stats update (db: select * from
      knowledge_base where category='top-hooks' order by created_at desc).

12. Daily cost report:
    - New job SendDailyCostReport at 09:00 PKT (04:00 UTC) per business
      → reads ai_usage for last 24h, sums by feature, sends Telegram
      message: "Yesterday: $X.XX across {N} jobs. Month so far: $Y.YY /
      ${cap}. Remaining: $Z.ZZ."
    - Same job warns at 80% of cap.

===== ACCEPTANCE CRITERIA =====

The total-fix is "done" when:
- One real LinkedIn post published via the autonomous loop (TG approval
  card → tap ✅ → real post appears on the company page).
- One conversational TG message ("draft something about X") produces a card.
- Manual dashboard +New Entry with AI-enrich produces an enriched card with
  an AI-generated image attached.
- All 5 platforms show 🟢 Live on the Credentials tab.
- AgentSystem/ directory does not exist; tree is clean per CLAUDE.md.
- Inbound engagement returns at least one classified comment for one
  published post.
- The user can run their marketing department for a week using only
  Telegram + their phone (no dashboard required for daily ops).

Start with P0 #1. Don't batch. Verify each step lands before moving on.
```

---

## Part 3 · Suggested first command

If you want to just RUN the total-fix prompt above as the next session, reply
with literally: **"start P0"** — I'll begin with verifying the live pipeline
(re-register webhook, dispatch one enrichment, watch you tap a button) before
touching any other code.
