# CLAUDE.md — Marketing-Tech Platform

Read at every session start. Domain-specific rules live in subdirectory files (see Self-Correction Protocol).
For new ticket work, the orchestrator selects the procedure in [docs/DEVELOPMENT_PLAYBOOK.md](docs/DEVELOPMENT_PLAYBOOK.md). Continue existing verification and hooks; do not start a swarm for routine work.

---

## Project Overview

Laravel 11 AI marketing platform:
- **Agents**: `BaseAgent` → specialised agents (Content, Marketing, Media, Hiring, Growth, Knowledge) via Horizon queues. Tool dispatch: `getAllToolDefinitions()` (agent tools + universal `mcp_tool`) → `dispatchTool()` → `executeToolWithReliability()` (circuit breaker + schema validation). History compressed every 8 steps. Session learnings auto-persisted to `knowledge_base`.
- **Workflow engine — ONE lifecycle (rewritten 2026-08-03, see operators_tour.md)**: there is no longer a "fast DAG" competing with the state machine. `AgentOrchestrator::dispatchWorkflow()` only builds the `Workflow` + `WorkflowTask` rows (the DAG is a *plan*) and dispatches `ProcessWorkflowJob`; `WorkflowStateMachine` owns scheduling, review, execution, observation, learning and completion for every path. `handleTaskExecution()` dispatches ALL unblocked tasks in one pass (concurrency preserved), then returns. **Nothing polls**: `WorkflowTaskRunner::execute()` returns `false` for `agent_run` (deferred) and `RunAgentJob` calls `recordAsyncCompletion()` / `recordAsyncFailure()`, which re-queue `ProcessWorkflowJob`. The old runner `sleep(3)`-looped up to `timeout_seconds`, pinning a Horizon worker per in-flight workflow. Task timeouts are reaped in `handleTaskExecution()`; dead dependencies are skipped; an unschedulable remainder fails as a deadlock. API: `POST /agent/workflows`, `GET /agent/workflows/{id}`.
- **Plan dependencies (2026-12-17)**: `App\Workflows\PlanGraph` resolves what a plan DECLARES to what the scheduler can honour, or refuses the plan. The planner's `depends_on` is a task NAME (or 0-based position) resolved against the plan itself in a second pass after the rows exist; it used to be copied verbatim into `depends_on_task_id` (varchar 36), so an LLM-written name matched nothing, the task was `skipped`, and the workflow still reported success (an over-long name even failed the insert). An unresolvable/cyclic/duplicate-named plan is rejected whole → logged `state.plan_rejected` and replaced by the single-task fallback, never run in part. `dispatchWorkflow()` validates `depends_on_step` BEFORE creating anything (an out-of-range step used to be ignored, so it ran ahead of its dependency); `POST /agent/workflows` answers 422. `handleReview()` now fails the workflow if ANY task is not `completed` (it only counted `failed`).
- **Execution envelope (tenant spine)**: `App\Workflows\ExecutionEnvelope` — immutable `business_id` / user / chat / campaign / workflow / task / goal / trace identity + deterministic `idempotencyKey()`. `workflows`, `workflow_tasks` and `artifacts` now carry `business_id` (they had none — workflow-driven work silently lost its client), `Workflow` has `BusinessScope`, and every dispatch path stamps it. `requireTenant()` throws rather than acting for "no client". **`user_id`/`chat_id` are BIGINT Telegram ids — the authenticated app user (uuid) goes in `actor_user_id`.**
- **Execution receipts (no completion without proof)**: `execution_receipts` + `ExecutionReceipt` (unique `idempotency_key`, `claim()` before acting / `succeed|simulate|skip|fail` after; the insert is savepointed so a duplicate claim can't abort a caller's transaction). `WorkflowExecutorRegistry` always resolves an executor — an unmapped type gets `NoExternalActionExecutor`, which records an explicit receipt. `handleExecution()` **refuses to advance without a settled receipt** (`resolveExecutor()` used to return null for every type, so "execution" did nothing yet still reported success).
- **Publishing safety**: `SocialPublisher` is the only path from calendar entry to live post. It resolves the account **strictly within `$entry->business_id`** — the old `SocialAccount::connected()->forPlatform($p)->first()` was unscoped in queue workers (BusinessScope no-ops without auth), so one client's post could publish to another client's account. Every attempt claims a receipt first, so a retry cannot double-post; an ambiguous attempt is HELD (never blind-retried) and settled by `ReconcileSocialPublishes` (every 5 min) against `getRecentPosts()` platform truth. Use `SystemEvent::emit()`, never `SystemEvent::create(['level' => ...])` — there is no `level` column, so those calls silently wrote `severity=info` and the supervisor's error sweep never alerted on failed posts.
- **Decision journal (2026-08-04, audit P3.6)**: `decision_journal` + `DecisionRecord` + `App\Governance\DecisionJournal` — goal, evidence, options, decision, who decided, the governing `PolicyDecision`, the approval, and later the result + lesson. Wired into content approve/reject (dashboard + bulk), and autonomy changes by both operator and `DriftDetector`. `SettleDecisionOutcomes` (daily 05:00) closes the loop after 7 days and is honest about gaps: a published post with no metrics is "cannot be judged", not a failure. **Journal writes never throw** — they degrade to a logged warning so bookkeeping can't break the thing it records.
- **Earned autonomy (audit P3.5)**: `App\Governance\AutonomyPromoter` — 21-day window, ≥15 reviewed items, ≤10% rejection, ≤5% agent failure, no unverified publishes, and no automatic downgrade in the window (time alone must not undo a drift demotion). **Recommends, never applies**: `POST /admin/tenants/{business}/autonomy/promote` requires an operator. The asymmetry with `DriftDetector` is deliberate — lowering autonomy is safe to automate, raising it means publishing unattended. Zero agent runs is neutral, not disqualifying (volume is gated by the reviewed-work check).
- **Incrementality guard (audit P3.4)**: `App\Outcomes\IncrementalityAssessor` — built primarily as a **refusal**. Below 100 clicks/arm or 10 conversions total it returns `insufficient_evidence` and says what's missing rather than dressing a correlation as causation. Where data permits: two-proportion z-test at 95%, reporting lift, z and both arms. `beforeAfter()` always carries its seasonality caveat even when significant; `holdout()` (via `metadata.arm`) does not. Surfaced in the weekly review.
- **Expected-value attention ranking (audit P3.1)**: `App\Outcomes\ExpectedValueRanker` upgrades the portfolio cockpit's attention inbox from severity-only to value-aware. **A dollar figure appears only when that client's own ledger supports it** (≥3 conversions and real revenue in 90 days); otherwise `basis: severity` and no number — an invented figure would silently reorder the operator's day. Risk still outranks value: a broken integration is already costing something, an opportunity is not.
- **Creative supply chain (audit P3.3)**: `App\Services\Creative\CreativeSupplyChain::fanOut()` + `POST /dashboard/api/content-calendar/{id}/fan-out` — one approved idea → platform-native variants. **Each variant is a fresh policy decision, never an inherited approval** (approving for Instagram is not approval to publish to LinkedIn). Lineage on both the calendar entry (`metadata.lineage_id` / `derived_from`) and a parented `Artifact`. Component tags (`hook_type`/`format`/`length`) are what `PatternDistiller` groups by, so learning attaches to reusable pieces. Platform-native rewriting is **deliberately not done here** — variants are flagged `pending_enrichment` so `EnrichCalendarEntryJob` does it through the existing brand-voice/compliance/self-critique pipeline.
- **Outcome ledger (2026-08-03, audit P2.1)**: `outcome_events` + `App\Outcomes\{OutcomeLedger,OutcomeStage,AttributionModel}` — the normalized chain campaign → content → post → click → lead → conversion → revenue, replacing "best-performing post" with "campaign that advanced the objective". **Two invariants**: (1) ingestion is idempotent (`dedupe_key` unique, claim-then-insert), so the daily overlapping 7-day window can never double-count; (2) attribution is honest — an event with `AttributionModel::None` has its `campaign_id` forcibly nulled in `record()`, so unattributed outcomes count toward business totals but can never leak into a campaign's ROAS. `rollup()` returns metrics **plus** `attribution.coverage` and explicit `caveats[]` (no outcomes / low coverage / no spend / simulated data) — a rollup that cannot support a claim declines to make it. Real ingestion sources: `content_performance` (activity), `patient_enquiries` (leads — status maps to lead/qualified/conversion), `ai_usage` (spend). Manual entry via `POST /dashboard/api/outcomes` for what no API can report (bookings, sale value, offline spend) — without it ROAS is uncomputable. Jobs: `IngestOutcomes` daily 05:30. UI `/dashboard/outcomes` shows business outcome **above** activity, deliberately. `byCampaign()` ranks on conversions/leads, never clicks.
- **Run manifest (audit P2.4)**: `agent_jobs.run_manifest` + `App\Agents\RunManifest` — every run records its model, system-prompt SHA-256 (hash not text: detects change without duplicating tenant context), order-independent tool-set hash, max steps, and the campaign-brief/policy/artifact schema versions. Captured in `BaseAgent::run()` at status→running. `fingerprint()` feeds drift detection so a quality change can be attributed to *what moved*.
- **Drift detection + autonomy downgrade (audit P2.5)**: `App\Governance\DriftDetector` + `DetectQualityDrift` (daily 06:15, **only clients on Guarded Auto** — anyone on Approval Required already has a human in the loop). Signals: operator rejection rate vs the prior week (≥25 points worse), agent failure rate (≥40%), and a run-manifest change which is **reported but never counts as drift** (a new model is a change, not a fault). Requires ≥5 samples or it is noise. On drift: autonomy drops one level, **never below Approval Required**, with a critical SystemEvent. Deliberately one-way — restoring autonomy is an operator decision.
- **Evidence-linked learned patterns (audit P2.7)**: `learned_patterns` + `App\Services\Intelligence\PatternDistiller` + `DistilLearnedPatterns` (daily 04:45). Replaces timeless prompt text with claims carrying sample size, effect vs the tenant's own baseline, confidence and an `expires_at` that must be re-earned. **Fixes a cross-tenant leak**: the old `IterationEngineService::getPromptContext()` derived patterns by `agent_type` with no tenant filter, so one client's winning hooks were injected into another client's prompts. `activeFor()` is now scoped to `forTenant()` (own + platform-wide) and is what `BaseAgent::buildInitialMessages()` calls. Real metrics only (`source='real'`); ≥5 samples and ≥15% uplift required, confidence capped at 0.9.
- **Canonical campaign brief (2026-08-03, audit P1.3)**: `App\Briefs\CampaignBrief` — one typed strategic contract (identity, objective + measurable target, audience + insight, offer/promise/proof/constraints, channel plan + funnel stage, deliverables + creative hypothesis, commercials incl. stop conditions, measurement plan) consumed by campaign, calendar, policy and reporting. **Column roles on `campaigns`: `brief` = the operator's free-form ask; `brief_data` = the canonical typed contract (source of truth); `concept` = a DERIVED projection (`toConcept()`) kept only so the legacy UI/accept path works — never author `concept` directly or the two will drift.** `GenerateCampaignConceptJob` now requests `CampaignBrief::jsonSchema()`. `CampaignBrief::fromCampaign()` adapts a pre-brief concept-only campaign and marks it `schema_version = 'legacy-concept'`; the adapter never invents the sections the old concept lacked, and `gaps()`/`isComplete()` report what is missing. `publishableDeliverables()` enforces the `content_calendar.platform` DB enum; `policyContext()` feeds risk (budget → high, promise → new_offer). `apiAcceptCampaign` reads the brief and stamps a per-item `PolicyDecision` on each draft. **Accepting is NOT gated as outbound** — it only creates pending drafts; `SocialPublisher` owns the publish gate.
- **Artifact protocol (audit P1.3 / "artifact contract")**: `App\Artifacts\ArtifactKind` (brief|draft|asset|verification|approval|receipt|observation|lesson|conclusion), each declaring `requiredKeys()`; `ArtifactWriter::write()` validates the payload and stamps tenant identity from the `ExecutionEnvelope`, throwing `DomainException` on a contract violation. New `artifacts` columns: `kind` (governed), `payload`, `schema_version`, `agent_job_id` (`type` is the legacy free-text column, kept in sync). **`BaseAgent` now records every completed run's final answer via `recordAgentConclusion()`** — this closes the audit's "weakest wire", where marketing/growth/knowledge/hiring conclusions ended as job-result strings queryable by nothing. It never throws: bookkeeping must not fail a run that already succeeded. Agents override `artifactKind()` to declare something more specific than `conclusion`.
- **Governance: autonomy + policy engine (2026-08-03, audit P1)**: `App\Governance` — `AutonomyLevel` (`draft_only|approval_required|guarded_auto|suspended`, on `businesses.autonomy_level`, default `approval_required`), `RiskLevel` (low/medium/high/critical), `PolicyDecision` (`allow|requires_approval|deny` + reason + `POLICY_VERSION`), `AutonomyPolicy`, `ClientReadinessService`. **Effective autonomy = min(configured, readiness ceiling)** and the cap is re-applied on every decision, so an operator may select a level the client is not ready for and policy still holds the line. `ClientReadinessService` runs 9 real existence checks, each declaring the level it is *required for*; a failing check caps the client one level below. Risk escalates on real signals (spend, `item_count > 10`, new offer/audience, regulated-claim language, irreversible/destructive); unknown actions default to **Medium, never Low**. Wired into `SocialPublisher::publishEntry()` (a suspended/draft-only client never publishes even with an approved entry) and `EnrichCalendarEntryJob` (moderation status is now a policy decision stamped into `metadata.policy`, not the hard-coded `'pending'` it used to be while other paths defaulted to `auto_approved`). Denials emit a `policy.denied` SystemEvent.
- **Calendar moderation (2026-12-17)**: `App\Services\Content\CalendarModerationService` is the ONLY place a calendar entry is approved/rejected (Telegram card button, dashboard endpoints, bulk approve all call it). It re-reads the row under `lockForUpdate`, merges `metadata` into the current value (a stale copy used to overwrite a concurrent policy stamp), only acts on `draft|pending_approval|scheduled` (a stale card can no longer pull a `published`/`failed` entry back into the queue — the dashboard used to set `scheduled` unconditionally), refuses empty drafts, and approval sets `status=scheduled` (the Telegram button used to set only `moderation_status`, so approved drafts never matched `scheduledNow()` while the card promised publication). It also journals the decision. Publishers (`SocialPublisher::publishEntry`, dashboard `apiPublishCalendarEntry`) hold `CalendarModerationService::publishLock($id)` for the whole send and re-read the entry under it (an entry rejected after the scheduler selected it is `not_publishable`, not sent); approve/reject refuse while that lock is held, so a rejection can no longer succeed on a post that is already on its way out. Don't write `moderation_status`/`status` for approve/reject anywhere else.
- **Approval centre**: `/dashboard/approvals` (`ApprovalController`) — one queue for pending content **and** campaign concepts, sorted highest-risk-then-oldest, each item showing risk badge, client, policy reason and age. Bulk approve is limited to **low/medium-risk, non-expired CONTENT** (refusals reported, never silently dropped); 72h expiry marks items and "dismiss expired" returns them to **draft**, not approved.
- **Portfolio cockpit**: `/admin/portfolio` (`PortfolioController`, superadmin only — it reads across tenants). Ranked "needs a decision from you" inbox + per-client autonomy/readiness/waiting/next-24h/published-7d/spend/health. Flags the silent-failure case per-metric views miss: a live client that published nothing and has nothing queued.
- **Weekly operating review**: `operating_reviews` (unique on `business_id + period_start`; `business_id` NULL = portfolio roll-up) + `OperatingReviewService` + `GenerateWeeklyReviews` (Mondays 07:00, queue `low`) + `/dashboard/reviews`. Every figure is a real query; the headline and recommendations are derived **deterministically** from those figures — a report whose prose can drift from its own numbers is worse than no report. Regeneration updates a week in place and **never overwrites a review the operator signed off** (`status = final`). Clients never see the roll-up; only superadmins can sign off.
- **Operator exception queue**: `/dashboard/operations` (`OperationsController`) — open circuit breakers, unverified publishes, stuck tasks, failed workflows, agent dead letters and failed queue jobs on one screen, with Reset breaker / Release claim / Reconcile now / Retry actions (all audited, all tenant-scoped; a tenant cannot reset another tenant's or a platform-wide breaker).
- **`bootstrap/providers.php` is the COMPLETE provider list.** Laravel 11 does NOT additionally auto-load `AppServiceProvider`, and it was missing — so every binding in `register()` was ignored and nothing in `boot()` ran, including the `Queue::failing` → critical `SystemEvent` hook. Failed queue jobs were dying silently. Do not remove it from that list.
- **RAGFlow**: Semantic RAG via `RAGFlowService` (port 9380). `VectorStoreService::search()` tries RAGFlow first, falls back to PageIndex → ILIKE. Dual-write on `store()`. Run `docker compose --profile ragflow up -d` to start. Migrate existing KB: `php artisan knowledge:migrate-to-ragflow`.
- **IterationEngineService**: feedback loop — patterns, winner selection, tool reliability, circuit breaker
- **MCP Tool Execution**: `mcp_servers` DB table → `McpServer` model → `McpToolService` → universal `mcp_tool` in every agent. Supports stdio (JSON-RPC subprocess) and HTTP/SSE transports.
- **Prompt Templates**: `PromptTemplateService::render()` replaces `{date}`, `{business_name}`, `{agent_type}` in all system prompts at job start. Add vars in `BaseAgent::run()`.
- **JSON Mode**: `OpenAIService::chat($jsonMode=true)` adds `response_format: json_object`. `AnthropicService::chat($jsonSchema=[...])` adds structured output. `AIRouter::chat()` proxies both. Used in `classifyInstruction()` and swarm synthesis.
- **Rate Limit Handling**: `RateLimitException` thrown from AI services (not `sleep()`). Caught in `RunAgentJob` → `$this->release($retryAfter)`. Workers never block.
- **pgvector**: PostgreSQL vector extension. NOW used in the agent hot path via `memory_embeddings` + `ContextAssembler` (see below). RAGFlow still available for doc-level semantic search.
- **Alpine.js + Tailwind CSS**: dark slate-950 palette frontend
- **Chart.js 4.4.8** (CDN): pinned — 4.4.0 had a `fullSize` crash
- **Laravel Horizon**: SPA at `resources/views/vendor/horizon/layout.blade.php` with dark-theme override
- **Social Layer (Phase 9F+)**: `SocialPlatformService` (factory) → 6 real platform services, no stubs. Instagram (Graph API v19), Twitter (API v2 + PKCE), LinkedIn (ugcPosts v2), Facebook (Graph API v19 Page token, multi-page), TikTok (Content Posting API v2 + PKCE, async `PollTikTokPublishStatus`), YouTube (Data API v3 resumable upload with session recovery). Models: `ContentCalendar`, `HashtagSet`, `SocialAccount` (tokens encrypted at rest, + `connection_healthy` + `last_tested_at`). Jobs on `social`/`low` queues — use `$this->onQueue()` in constructor (NOT `$queue` property — conflicts with `Queueable` trait). Feature flags: `SOCIAL_AUTO_POST_ENABLED=false`, `SOCIAL_DRY_RUN=false`. CSRF state validated for all 6 OAuth flows. Moderation gate: `scheduledNow()` requires `moderation_status IN (approved, auto_approved)` (indexed). `ensurePublicUrl()` converts local paths → S3 temporaryUrl. **Credential bridge**: `SocialCredentialServiceProvider::boot()` overwrites `config('services.*')` from `ApiCredentialService` DB values — registered in `bootstrap/providers.php`. App credentials verified live (OAuth client_credentials grant) on save via `apiVerifySocialCredentials()`. Account health checked hourly via `CheckAllSocialAccountHealth` → `TestSocialConnectionJob` (staggered 3s each). Rate-limit dispatcher: daily Redis quota keys `social:quota:{platform}:{date}`, Retry-After Redis key `social:retry_after:{platform}`, priority sort (overdue>30min=0, <5min=1, normal=2).
- **Campaigns**: `POST /api/campaigns` → `apiCreateCampaign()` (name, type, audience, subject, schedule_at). Pause/Resume endpoints exist. Detail chart uses live `apiCampaignDetail` data (agent runs + outputs per day), not random data.
- **Campaign generate→review→act loop (2026-07-06)**: "New Campaign" modal gains an optional `brief` + `generate=true` → `apiCreateCampaign` sets status `generating` and dispatches `GenerateCampaignConceptJob` (queue `marketing`). Job grounds a Sonnet creative-tier call in `BusinessProfileService::contextFor()` (brand voice + business-context, same source `EnrichCalendarEntryJob` uses) + the campaign-planning/copywriting-framework/banned-clichés text from `AgentSkillsSeeder`'s marketing manifest, and writes `Campaign.concept` (objective/KPI/audience/channels/key_messages/3 sample_posts/schedule_suggestion/rationale) via `jsonSchema`; on success status → `review`, on final failure (`failed()` hook) status reverts to `draft` + a `SystemEvent`. `Campaign.brief` (text) + `Campaign.concept` (jsonb, cast `array`) added by migration `2026_07_06_100000_add_brief_and_concept_to_campaigns` — `campaigns.status` is a plain `string(50)` column with no DB enum/check constraint, so the new values (`generating`, `review`, `archived`) needed no schema change. Review actions (`/dashboard/api/campaigns/{id}/{accept,improve,deny}`, all require `status==='review'` or 422): **accept** creates one pending-moderation `ContentCalendar` draft per sample post (same pattern as `HiringController::apiPromoteJob`) filtered to the platforms `content_calendar.platform`'s DB enum actually supports (`tiktok,instagram,facebook,twitter,linkedin` — no `youtube`) and sets status `active`; **improve** appends `{comments, at, concept_snapshot}` to `concept.revisions` and re-dispatches the same job, which reads the latest revision itself (no separate payload); **deny** stores `concept.denied` and sets status `archived`. UI: `campaigns.blade.php` card names link through to the full `campaign-detail.blade.php` page, which now renders the whole concept + a collapsible revision history + the Accept/Improve/Deny action bar and self-polls every 5s while `generating`.
- **Telegram Bot**: `POST /api/webhook/telegram/{businessSlug}` (per-business secret header, `WebhookAuthService`) → `TelegramController` → `TelegramBotService` → `CommandHandler` → `AgentOrchestrator::dispatch()`. Full round-trip: start ACK → agent runs → result/failure notification via `BaseAgent::notifyUser()`. **Reliability:** `sendMessage`/`editMessage` send `parse_mode=Markdown` then RETRY ONCE as plain text on a parse-entities 400 (`isParseEntitiesError`) — LLM output routinely contains `**bold**`/unbalanced tokens Telegram's legacy Markdown rejects, which silently dropped replies (the "abrupt bot" bug). Never remove this fallback. **Authorisation fails closed (2026-12-17)**: `TelegramBotService::isAuthorised()` admits nobody when the allowlist (`businesses.settings.telegram_allowed_chat_ids`, compared to the sender's user id) is empty — it used to admit everyone, so a bot saved with no ids obeyed whoever found its username. The webhook dedupes redeliveries (Telegram resends when the synchronous handler is slow) with a `:done` marker (24h → 200) plus an owner-checked `Cache::lock` lease of 15 min (> worst-case voice handling): a duplicate arriving while the first attempt is in flight gets a **503, not a 200**, so a worker that dies mid-handling still has the update redelivered; the key includes a bot-token fingerprint because update_ids are per bot. `resolveBusinessForChat()` prefers the business the bot is bound to; the all-business scan is only the unbound fallback (one operator id listed under several clients would otherwise resolve to the first). **Known gap:** `CommandHandler::bot()` replies through the global env-token bot, not the tenant's.
- **Horizon**: `supervisor-social` (3 processes) required for `DispatchScheduledPosts` (every-minute job). **Tick discipline (2026-12-17)**: the job carries `WithoutOverlapping('dispatch-scheduled-posts')->dontRelease()->expireAfter(timeout+60)` — an overlapping tick is dropped, not queued (it would re-select the same entries and collide on the per-entry publish lock). A `rate_limited` outcome is a pre-call refusal (nothing attempted), so it is **deferred** via `metadata.publish_not_before` and does NOT consume a retry — it used to `increment('retry_count')` with the delay unused, so three limited minutes pushed the entry past `scheduledNow()`'s `retry_count < 3` and it stayed `scheduled` forever with no failure or alert. A rate limit also holds back the rest of THAT CLIENT's entries on that platform for the tick (limits are per connected account; a daily quota stays platform-wide), and an unreadable `publish_not_before` is treated as not deferred rather than aborting the tick. All supervisors: default, marketing, media, hiring, content, growth, knowledge, agents, low, social.
- **ETCSLV Agent Harness**: `BaseAgent` uses `HookableTrait` (4 hooks: `before_run`, `after_run`, `before_tool`, `after_tool`) + `ValidatesOutput` trait. Register hooks via `$agent->on('before_tool', fn($name, $args) => ...)`. `AgentOutputContract` interface for final answer schema validation — implement and pass to `$agent->withOutputContract(...)`. Dead-letter on `maxSteps` exhaustion: written to `agent_dead_letters` table, job fails visibly in Horizon.
- **Prompt caching (token saver)**: `AnthropicService::chat()` marks `cache_control: ephemeral` on the system block + the last tool. In the agent loop the system+tools prefix is identical every step → cached at ~10%. Below ~1024 tokens Anthropic no-ops it (safe). Cache hits logged as `[AnthropicService] prompt cache`. **NEVER strip these markers.** `BaseAgent::buildInitialMessages()` folds all RAG/pattern/campaign/failure context into the (cached) system prompt — no more user+assistant "I have reviewed…" ACK pairs.
- **Unified semantic memory (pgvector)**: `memory_embeddings` table (`vector(1536)`, `text-embedding-3-small`, HNSW cosine). `MemoryEmbeddingService` (embed/remember/search — graceful no-op when pgvector/key absent). `ContextAssembler::retrieve()` is the SINGLE retrieval entry for agent context: vector-first (cheap ANN), falls back to `VectorStoreService` (PageIndex→ILIKE) only when <3 hits — replaces the per-run PageIndex LLM call once warm. Wired into `BaseAgent::buildInitialMessages()`. Tenant isolation: `business_id = tenant OR NULL` (own data + shared skills). Kept warm by `php artisan memory:backfill-embeddings` (scheduled every 6h, idempotent). `OpenAIService::embed($input, $model, $dimensions)` pins 3-small@1536 for memory.
- **Conversational tool-use**: `TelegramBotService::handleConversational()` runs a bounded (≤3) tool loop so the chat path can ACT — `continue_onboarding`, `draft_post`, `approve_draft`, `show_pending`, `show_status`. `AiTierService::chat()` accepts OpenAI-format `$tools` (converts for Anthropic via `AIRouter::convertToolsForAnthropic`). `normalizeTurns()` collapses consecutive same-role turns (Anthropic rejects them). `ConversationalRouter` gets last 6 turns to resolve references ("yes", "the second one"); low-confidence (<0.55) action intents route to clarify instead of firing.
- **Content quality gate**: `EnrichCalendarEntryJob` runs a conservative self-critique (standard tier — revises only on genuine issues, re-runs compliance) + injects recently-rejected drafts as a "do not repeat" block before producing the approval card.
- **Media resilience**: `MediaGenerationService` caches generated images by `md5(model|size|prompt)` (7d, verifies the file still exists). `disk()` resolves MinIO→default once; `TelegramBotService::downloadTelegramMedia()` uses the same cached resolver. Images are OpenAI DALL-E only (Replicate's Flux path was removed).
- **Local media services (2026-07-06)**: ElevenLabs + Replicate removed — replaced with self-hosted OmniVoice-Studio (TTS) and OpenMontage (video). `config/media.php` (`OMNIVOICE_BASE_URL` default `http://127.0.0.1:3900`, `OMNIVOICE_TOKEN`, `OMNIVOICE_ENABLED`, `OMNIVOICE_VOICE`; `OPENMONTAGE_PATH` default `/opt/openmontage`, `VIDEO_GEN_ENABLED`, `OPENMONTAGE_TIMEOUT`). `App\Services\Media\OmniVoiceService::speak()` calls OmniVoice's OpenAI-compatible `POST /v1/audio/speech` (no auth by default); returns `null` (never throws) on failure + logs a `SystemEvent` — `MediaGenerationService::generateVoiceover()` translates that into the standard failure shape. `App\Services\Media\OpenMontageService::renderShortClip()` — **OpenMontage ships NO non-interactive full-pipeline CLI** (its own AGENT_GUIDE.md "Rule Zero" requires an AI coding assistant to drive `pipeline_defs/*.yaml` stage-by-stage); this service writes a production brief into `{OPENMONTAGE_PATH}/projects/marketing-tech/{run_id}/brief.json`, runs the one real non-interactive command that exists (`make preflight`) to confirm readiness, and returns a graceful brief-only result — an operator/agent session must finish the render (see docs/media-services.md). Bounded to one run at a time via `Cache::lock`. `docker-compose.omnivoice.yml` (tracked like the postgres one, 127.0.0.1:3900, CPU mode, image default TTS engine — not the ~9-16GB heavyweight opt-ins, given the 2 vCPU/7.5GB VPS budget) + `deploy/install-media-services.sh` (idempotent VPS installer) + `php artisan media:register-mcp` (registers OmniVoice's MCP stdio shim via `docker exec` into the running container — OpenMontage has no MCP server). Settings page: "Local media services" card (Base URL / optional remote-backend token / video-gen enabled toggle), saved via the same System Settings flow as APP_URL etc.
- **SaaS commercial layer (2026-06-30)**: native Stripe billing (no SDK, raw HTTP). `plans` (catalogue from `config/billing.php`, seeded by `PlanSeeder`) + `subscriptions` tables; `businesses.stripe_customer_id` + `trial_ends_at`. `StripeService` (checkout sessions, billing portal, webhook signature verify — degrades gracefully when keys absent), `SubscriptionService` (reconciles local rows from webhook events), `BillingController` (`/billing` pricing, `/billing/checkout/{plan:slug}`, `/billing/portal`, `/dashboard/billing`, `POST /api/webhook/stripe`). **Plan gating**: `PlanGate` (feature flags, numeric limits, usage counters, `snapshot()`); `AiCostTrackerService::monthlyCap()` defers to the plan's `max_ai_usd_per_month` when enforcing; `feature:` route-middleware (`RequiresFeature`). Enforcement is gated by `BILLING_ENABLED` + `BILLING_ENFORCE_LIMITS` (default OFF → grandfathers existing tenants; everyone always gets ≥ free plan via `Business::currentPlan()` fallback). `Business` helpers: `isEntitled/currentPlan/planSlug/planLimit/onTrial/hasValidSubscription`.
- **Operator console (superadmin / agency)**: `/admin/*` behind `IsSuperAdmin` (404 for non-admins). `AdminController`: **create client businesses** (`createTenant` — business + optional owner login + plan/trial; the agency onboarding flow), tenant directory + detail, agency overview (clients/active/suspended/subscribed + month-to-date AI-spend rollup), suspend/restore (`EnsureActiveBusiness` logs out suspended tenants), grant complimentary non-Stripe plan, extend trial, **set per-client brand voice** (`setBrandVoice` → `BusinessProfile.brand_voice.operator_guidance`, injected into every content prompt via `BusinessProfileService::contextFor()`), impersonate/stop-impersonate — all audited via `SystemEvent::emit`. Bootstrap first operator: `php artisan user:make-admin {email}`.
- **Tenant privilege boundary (2026-12-17)**: (1) **stdio MCP servers are operator-provisioned only** — `apiMcpServerCreate` accepts only `sse|http` + `url`. stdio runs a shell command on our hosts; letting a tenant choose it was remote code execution via the agent `mcp_tool`. NOTE: `McpToolService` is not tenant-aware here, so there is no run-time per-tenant guard — the endpoint restriction is the control (see (4) for ownership of the rows themselves). Migration `2026_12_17_100000_deactivate_non_operator_stdio_mcp_servers` deactivates (never deletes) every stdio row that isn't exactly the one `media:register-mcp` writes (`RegisterMediaMcpCommand::shimCommand()`); if the OmniVoice port changes, re-run `php artisan media:register-mcp`. Its `down()` is intentionally a no-op. (2) **`tenant-admin` middleware (`IsTenantAdmin`)** gates everything that holds a client's keys or widens agent reach: settings/integrations/platform keys, test-connection, agent prompts, Telegram bot writes + pairing, custom AI platforms, MCP servers, social accounts/credentials/manual connects, social OAuth redirect+callback (they store tokens), GitHub import. Role `admin`/`superadmin` pass; role `user` (staff added via `AdminController::addUser`) gets 403 but keeps day-to-day work. New routes that store credentials or register tools belong in that group in `routes/web.php`. (3) **Platform-wide writes are operator-only (`IsSuperAdmin`)**: `/integrations` (SMTP/Stripe — a client owner could redirect every client's password-reset mail), and the custom-AI-platform registry. `/settings` stays owner-accessible for their own API keys, but `SettingsController::DEPLOYMENT_FIELDS` (APP_URL/DEBUG/ENV, queue/cache, media URL → shared env file) are honoured only for a superadmin and silently ignored otherwise. Tests: `TenantPrivilegeBoundaryTest`. (4) **Scope guards (2026-12-17)**: `apiKnowledgeDelete` pins a tenant to its own `business_id` rows (the model's `TenantOrSharedScope` also exposes shared rows, so only a superadmin may delete those); MCP servers are now stamped with the creating tenant's `business_id`, listed as own + platform-wide (NULL) and deletable only by their owner (operator: any) — **but `McpToolService::resolveServer()` is still not tenant-aware on this branch**, so any tenant's agents can still call any tenant's server by name; the readiness branch has that plumbing. `/dashboard/intelligence` + `/api/intelligence/stats` are operator-only (the strategic-layer tables have no tenant column; nav link hidden for clients). **Still open and deliberately left for the readiness branch:** `ApiCredentialService::retrieveAnyStored()` is a cross-tenant last-resort key lookup used by `OpenAIService`/`AnthropicService`/`AIRouter`/`OpenMontageService`/`ProviderDoctorService`/`testConnection`; removing it needs the per-job business override (`forBusiness()`) and a key re-scope there, or queue workers lose their key. Tests: `TenantScopeGuardsTest`.
- **Agency mode (2026-07-04, see MASTER_PLAN.md)**: NOT self-serve SaaS. `BILLING_ENABLED` defaults **false** (Billing nav hidden); `platform.self_serve_signup` (`config/platform.php`, `SELF_SERVE_SIGNUP`, default false) 404-gates `/register` + hides the login-page link (phpunit.xml sets it true so signup tests still run). Operator adds staff logins per tenant: `POST /admin/tenants/{business}/users` → `AdminController::addUser` (role `member`, pre-verified). Tenant detail shows a **live onboarding checklist** (brand voice, social connected, Telegram token `ApiCredentialService::source(...)==='business'`, login exists, first campaign). Legacy `/dashboard/social/auth/*` OAuth routes DELETED — `/oauth/{platform}/redirect|callback` is the only set (callback base `config('app.url').'/oauth'`). Sidebar: Marketing / Hiring / Advanced (collapsible); Catchment only when the tenant has `PatientEnquiry` rows (cache 300s); Settings pinned bottom.
- **Agency v2 (2026-07-04, see UPGRADE_PLAN_V2.md)**: (1) **Custom careers domains** — `businesses.careers_domain` + `ResolveCareersDomain` global middleware (host → internal `/_careers-domain` rewrite, 300s cache, self-healing); client CNAMEs their domain → platform serves their careers page; runbook `docs/careers-domains.md`. (2) **Promote job** `POST /dashboard/api/job-postings/{id}/promote` → pending-moderation calendar drafts (LinkedIn/Facebook) through the normal approval pipeline. (3) **Top-5 candidate digest** — `SendCandidateDigest` daily 17:00, score-ranked top 5 per active job → Telegram + owner email; `candidates.digested_at`; portal always shows ALL. (4) **Onboarding interview** on create-client (website/social/careers-domain/intake-email) → `UnderstandBusinessJob` scrapes site → standard-tier structured understanding → BusinessProfile + business-scoped `business-context` knowledge → chains `AssessBusinessProfileJob`; re-run via `admin.understand`. (5) **Empty-drafts bug fixed**: `ProcessTrends` was creating business-less empty calendar rows every 4h — now business-scoped agent jobs only; `ContentCalendar::creating` guard throws on null business_id or empty draft without `metadata.pending_enrichment`. (6) **Tenant purge**: `TenantPurgeService` + `tenant:purge {slug|id} --force` + /admin danger zone (typed confirmation); superadmins never deleted. (7) **Skills v3**: `AgentSkillsSeeder` manifests (procedures/rubrics/frameworks) + Skill Protocol blocks in marketing/content/hiring/growth prompts (config/agents.php); seeder hash normalises BEFORE truncating (idempotency). users.role check constraint allows ONLY superadmin|admin|user.
- **AI models (latest)**: tier defaults in `config/ai_tiers.php` — cheap=`claude-haiku-4-5`, standard=`claude-sonnet-4-6`, creative+vision=`claude-opus-4-8` (latest, $5/$25 per MTok). `AnthropicService` auto-omits `temperature`/`top_p` for `opus-4-[789]`/`fable`/`mythos` (they 400 on sampling params). Cost trackers price opus-4-8/4-7/4-6 at $5/$25. Override any tier via `AI_TIER_*` env. Per CLAUDE global rule, default new AI work to the latest Claude models.
- **Auth hardening**: login brute-force lockout (`RateLimiter`, email+IP, 5/60s) + route throttles; password reset (`Auth\PasswordResetController` + views); email verification (`User implements MustVerifyEmail`, `email_verified_at`, `Auth\EmailVerificationController`) enforced only when `AUTH_REQUIRE_EMAIL_VERIFICATION=true` via `EnsureEmailVerified`. Mailer required for reset/verify (`MAIL_*`).
- **Security headers**: `SecurityHeaders` middleware (global, `config/security.php`) sets CSP/HSTS(on HTTPS)/X-Frame-Options/X-Content-Type/Referrer/Permissions/COOP. CSP allows the CDN assets (Tailwind/Alpine/Chart.js/GSAP/Google Fonts) + Alpine's `unsafe-eval`; locks down object-src/base-uri/frame-ancestors/form-action. `SECURITY_CSP_REPORT_ONLY=true` for safe rollout.
- **Account lifecycle (GDPR)**: `AccountController` — `/account/export` (JSON, secrets excluded, audited) and password-confirmed `/account/delete` (transactional purge of every `business_id`-keyed row via `information_schema` + the business row). `/privacy` + `/terms` legal pages exist.
- **CI gate + pull-based deploy (2026-07-04)**: `.github/workflows/test.yml` (reusable) runs PHPUnit on `pgvector/pgvector:pg16` + redis services. `deploy.yml`: tests → `promote` job force-pushes the tested SHA to the **`release` branch** → the VPS `marketing-autodeploy.timer` (2-min poll of `origin/release`, scripts mirrored in `deploy/`) runs `deploy.sh` → CI `verify` job polls `https://…/version.txt` until it equals the promoted SHA. CI does NOT ssh into the VPS anymore (GitHub runner ranges are intermittently dropped by the provider on :22). Server repo needs refspec `+refs/heads/release:refs/remotes/origin/release`. Test runner is `vendor/bin/phpunit` (committed vendor). Observability: `Queue::failing` → critical `SystemEvent`.
- **Config-cache safety**: NEVER read app config via `env()` outside `config/`. Custom-AI-platform keys resolve through `CustomAiPlatform::resolveApiKey()` (DB-first via `ApiCredentialService`, env last) so they survive `php artisan config:cache`.

---

## Mandatory Feedback Loop

```
1. PLAN    — TodoWrite before touching any file
2. READ    — read relevant files before editing (never edit blind)
3. EXECUTE — one todo at a time, mark in_progress before starting
4. VERIFY  — re-read edited section to confirm correctness
5. COMMIT  — commit when a logical unit is done (do not batch across features)
6. PUSH    — push immediately; if proxy 403, fall back to token on FIRST retry
7. CLEAN   — mark todo completed; git status must be clean before declaring done
```

If any step fails: stop, diagnose, adjust — do NOT brute-force retry.

---

## Self-Correction Protocol

**Before every task:**
1. Check `MEMORY.md` — scan Active Lessons for scope overlap with current task
2. Read the relevant subdirectory `CLAUDE.md` for domain-specific rules:
   - Database / pgvector / migrations → `@database/CLAUDE.md`
   - Blade templates / Alpine.js / UI → `@resources/views/CLAUDE.md`
   - Controllers / API endpoints → `@app/Http/Controllers/CLAUDE.md`
   - Agent tools / IterationEngine → `@app/Agents/CLAUDE.md`
3. If task touches multiple domains, read ALL relevant subdirectory files

**After every task:**
1. Reflect: what was missed, what broke, what took longer than expected?
2. Update `MEMORY.md` Active Lessons with any new learning
3. Move permanently-fixed lessons to Resolved/Archived in `MEMORY.md`
4. Add a 1-line entry to `MEMORY.md` Session Log
5. Update this file if architectural patterns changed

---

## Git Rules

**Branch:** always `claude/master-agent-system-vjyTs`

**Push:**
```bash
# Primary
git push -u origin claude/master-agent-system-vjyTs
# If 403 on first attempt — switch to token IMMEDIATELY (do not retry proxy)
git remote set-url origin https://<GITHUB_TOKEN>@github.com/fahmadiqbal1/Marketing-Tech.git
git push -u origin claude/master-agent-system-vjyTs
```

**Before every commit:**
```bash
git status       # nothing untracked that belongs in repo
git diff --cached  # no debug code, no .env, no vendor changes
```

**Never commit:** `.env`, `.env.*`, `vendor/`, `bootstrap/cache/*.php` (unless explicitly regenerated)

---

## Agency Agents (Installed 2026-04-27)

20 specialist Claude Code agents installed to `~/.claude/agents/`. Invoke via `/agent` in any Claude Code session.

| Division | Agents |
|---|---|
| Design | `design-brand-guardian`, `design-ui-designer`, `design-ux-architect`, `design-image-prompt-engineer` |
| Marketing | `marketing-content-creator`, `marketing-social-media-strategist`, `marketing-growth-hacker`, `marketing-seo-specialist`, `marketing-agentic-search-optimizer`, `marketing-instagram-curator`, `marketing-linkedin-content-creator`, `marketing-tiktok-strategist` |
| Paid Media | `paid-media-auditor`, `paid-media-creative-strategist`, `paid-media-paid-social-strategist`, `paid-media-ppc-strategist`, `paid-media-programmatic-buyer`, `paid-media-search-query-analyst`, `paid-media-tracking-specialist` |
| Strategy | `strategy-nexus` |

**When to use:** invoke the matching specialist agent when planning content, auditing campaigns, designing UI, running paid media analysis, or coordinating multi-agent workflows via `strategy-nexus`.

---

## Lessons (Cross-Cutting)

### Git: Staging incomplete — stop hook will fail
Always run `git status` after the last edit. The stop hook blocks on untracked/unstaged files.
`bootstrap/cache/services.php` has triggered this twice.

### Git: Local proxy 403 — fall back to token on first retry
After ONE failed push, set remote URL to GitHub HTTPS token URL. Do not retry the broken proxy.

### Cross-cutting: CLAUDE.md must be updated proactively
After any significant feature, bug fix, or audit — update this file AND relevant subdirectory CLAUDE.md.
Do NOT wait to be asked.

### Cross-cutting: GitHub import URL normalization
Normalize in BOTH PHP and JS before computing md5 cache key:
```php
$url = strtolower(trim($url));
$url = preg_replace('#\.git$#', '', $url);
return rtrim($url, '/');
```
```js
const repoUrl = raw.trim().toLowerCase().replace(/\.git$/, '').replace(/\/$/, '');
```
Cache TTL: `now()->addHours(6)` (not 3600).

### Cross-cutting: GitHub import progress tracking
Cache key: `'github-import:' . md5($repoUrl)` — TTL 6hr.
Payload: `{status: running|completed|failed, ingested: N, total: N}`.
Stop polling when status is `completed` or `failed`.

---

## Project Stack Versions

| Component | Version | Notes |
|-----------|---------|-------|
| PHP | 8.2+ | |
| Laravel | 11.x | |
| Chart.js | **4.4.8** | Pinned — 4.4.0 fullSize crash |
| Alpine.js | 3.x | CDN |
| Tailwind CSS | 3.x | |
| PostgreSQL | 15+ | pgvector required |
| Redis | 7.x | Cache + Horizon queues |

---

## Settings & Hooks

Stop hook (`~/.claude/stop-hook-git-check.sh`): fires after every response — blocks on uncommitted
changes or unpushed commits. Resolve immediately; do not continue with a dirty tree.

---

## Pre-Task Checklist

- [ ] Read `MEMORY.md` — any active lesson relevant to this task?
- [ ] Read relevant subdirectory `CLAUDE.md` (database / views / controllers / agents)?
- [ ] `git status` — is the tree clean?
- [ ] TodoWrite list created for multi-step work?
- [ ] Any DB constraints or model traits that differ from migration schema?
- [ ] Raw SQL / pgvector queries involved — injection risk checked?
- [ ] Blade template changes — will need browser verification after edits?
- [ ] Feature flags needed (e.g., `SOCIAL_AUTO_POST_ENABLED`) for safe rollout?

---

## Performance Management

- Use `/compact` when conversation exceeds ~80 messages
- Use `/clear` between unrelated tasks to keep context fresh
- Subdirectory CLAUDE.md files reduce per-session token load significantly
- MEMORY.md is intentionally compact — table format, no prose

<!-- gitnexus:start -->
# GitNexus — Code Intelligence

This project is indexed by GitNexus as **Marketing-Tech** (4171 symbols, 11544 relationships, 300 execution flows). Use the GitNexus MCP tools to understand code, assess impact, and navigate safely.

> If any GitNexus tool warns the index is stale, run `npx gitnexus analyze` in terminal first.

## Always Do

- **MUST run impact analysis before editing any symbol.** Before modifying a function, class, or method, run `gitnexus_impact({target: "symbolName", direction: "upstream"})` and report the blast radius (direct callers, affected processes, risk level) to the user.
- **MUST run `gitnexus_detect_changes()` before committing** to verify your changes only affect expected symbols and execution flows.
- **MUST warn the user** if impact analysis returns HIGH or CRITICAL risk before proceeding with edits.
- When exploring unfamiliar code, use `gitnexus_query({query: "concept"})` to find execution flows instead of grepping. It returns process-grouped results ranked by relevance.
- When you need full context on a specific symbol — callers, callees, which execution flows it participates in — use `gitnexus_context({name: "symbolName"})`.

## Never Do

- NEVER edit a function, class, or method without first running `gitnexus_impact` on it.
- NEVER ignore HIGH or CRITICAL risk warnings from impact analysis.
- NEVER rename symbols with find-and-replace — use `gitnexus_rename` which understands the call graph.
- NEVER commit changes without running `gitnexus_detect_changes()` to check affected scope.

## Resources

| Resource | Use for |
|----------|---------|
| `gitnexus://repo/Marketing-Tech/context` | Codebase overview, check index freshness |
| `gitnexus://repo/Marketing-Tech/clusters` | All functional areas |
| `gitnexus://repo/Marketing-Tech/processes` | All execution flows |
| `gitnexus://repo/Marketing-Tech/process/{name}` | Step-by-step execution trace |

## CLI

| Task | Read this skill file |
|------|---------------------|
| Understand architecture / "How does X work?" | `.claude/skills/gitnexus/gitnexus-exploring/SKILL.md` |
| Blast radius / "What breaks if I change X?" | `.claude/skills/gitnexus/gitnexus-impact-analysis/SKILL.md` |
| Trace bugs / "Why is X failing?" | `.claude/skills/gitnexus/gitnexus-debugging/SKILL.md` |
| Rename / extract / split / refactor | `.claude/skills/gitnexus/gitnexus-refactoring/SKILL.md` |
| Tools, resources, schema reference | `.claude/skills/gitnexus/gitnexus-guide/SKILL.md` |
| Index, status, clean, wiki CLI commands | `.claude/skills/gitnexus/gitnexus-cli/SKILL.md` |

<!-- gitnexus:end -->
