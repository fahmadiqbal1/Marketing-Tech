# FINAL PLAN — Corrections + Output Elevation (2026-07-06)

> One plan covering: the Groq form bug, ElevenLabs→OmniVoice-Studio, Replicate→OpenMontage,
> AI job descriptions, the campaign review loop, content viewability, API-key verification,
> Sonnet-only content generation, and platform-wide output-quality elevation.
> Execution: Sonnet agents. Constraint: VPS is 2 vCPU / 7.5 GB (≈1.7 GB free) — local AI
> services run in LIGHT mode, queued, feature-flagged, with graceful fallback. Never block posts.

## A — Corrections (bugs found in investigation)

1. **Custom platform form (the Groq failure)**: the field demands an ENV VAR NAME
   (`^[A-Z0-9_]+$`) while the UI invites pasting the key. Fix: the form asks for the
   **actual API key**; backend derives the internal env-key (`CUSTOM_GROQ_API_KEY` from the
   name), stores the key **encrypted via ApiCredentialService** (DB source of truth, per
   owner rule), keeps `api_key_env` as the internal pointer. Owner note: the key pasted in
   chat should be rotated at groq.com, then entered in the fixed form.
2. **Credential scoping integrity**: ANTHROPIC/OPENAI/GEMINI keys in `api_credentials` are
   scoped to a PURGED business id (saved by the superadmin whose `business_id` dangles after
   the fresh start) — everything currently works only via .env fallback. Fix: one-time
   re-scope of orphan credential rows to platform level (business_id NULL); superadmin
   `business_id` → NULL; `TenantPurgeService` now also nulls dangling superadmin business_id
   and re-scopes platform-critical credentials instead of leaving orphans.
3. **AI tiers — Sonnet only** (owner: "sonnet is fine for content creations, don't use opus
   or fable"): creative + vision defaults → `claude-sonnet-4-6`. No Opus/Fable anywhere.

## B — Media stack replacement

4. **ElevenLabs OUT → OmniVoice-Studio** (7.9k★, open-source ElevenLabs alternative; local
   REST API, OpenAI-compatible; Docker `palashdeb/omnivoice-studio`; MCP server; remote-backend
   mode with bearer auth for future scale-out):
   - `docker-compose.omnivoice.yml` (tracked in repo like postgres one), CPU mode, light
     engine (Piper-class) given RAM budget; bound to 127.0.0.1.
   - `MediaGenerationService`: ElevenLabs driver → `OmniVoice` driver (`OMNIVOICE_BASE_URL`,
     optional bearer). Down service → SystemEvent + skip audio gracefully.
   - Remove every ElevenLabs surface: settings fields, SettingsController env list, docs.
5. **Replicate OUT → OpenMontage** (34k★, agentic video production; pipelines driven by
   agents; ffmpeg + Remotion + cloud providers via OPENAI key):
   - Install under `/opt/openmontage` (venv + npm for remotion-composer) on the VPS;
     `GenerateVideoJob` (queue `low`, bounded timeout, `VIDEO_GEN_ENABLED` flag) invokes a
     headless pipeline for short-form marketing clips (images via gpt-image-1 + TTS + music +
     word-level subtitles); output lands in media storage like Replicate output did.
   - Register OmniVoice's MCP server (and OpenMontage tooling where exposed) in `mcp_servers`
     so agents can drive audio/video agentically via the universal `mcp_tool`.
   - Remove every Replicate surface (settings, service methods, EnrichCalendarEntryJob hook,
     REPLICATE_API_TOKEN row cleanup note in runbook).
   - Image generation stays OpenAI — upgraded `dall-e-3` → `gpt-image-1` (no Gemini images;
     none were wired anyway — the "dumb photos" were DALL-E-3 with thin prompts, fixed in D).

## C — Product features

6. **Hiring — AI job descriptions**: "Generate with AI" beside the job-title input →
   `POST /dashboard/api/job-postings/generate-description` (title + optional dept/location)
   → standard tier + the JD-writing skill (impact-led, must/nice-have split, inclusive
   language, salary-transparency guidance) → fills the description textarea for edit-then-post.
7. **Campaign review loop** (refined idea): "New Campaign" modal gains a **brief** field —
   "describe what you want" → creates Campaign (status `generating`) → `GenerateCampaignConceptJob`
   (Sonnet creative tier + campaign-planning skill + brand voice + business context) writes a
   full concept into the campaign: objective/KPI, audience, channel plan, key messages,
   3 sample posts, suggested schedule. Campaign card shows **Awaiting review**; detail page
   renders the whole concept with three actions:
   - **Accept** → sample posts become pending-moderation calendar drafts (normal approval
     pipeline), campaign → `active`.
   - **Improve** → comment box; feedback is appended to the brief and the concept regenerates
     (revision history kept in metadata).
   - **Deny** → `archived`, with reason logged for the learning loop.
   Every campaign (any status) opens for full view — concept, revisions, linked content.
8. **Content viewability**: content page gets a full-detail modal (complete body via the
   existing `apiContentDetail`); calendar drafts already open fully from the approval inbox.

## D — Output-quality elevation (beyond the asks)

9. **Images**: `gpt-image-1` default + prompt scaffold built from the visual-brief skill
   (single subject, setting, style/mood/palette, composition with text-negative-space,
   explicit no-text/no-collage rules) + brand palette when set. No more thin one-line prompts.
10. **Copy**: creative=Sonnet everywhere; enrichment prompt injects brand voice, the
    banned-cliché list, and platform norms; final self-check rubric already enforced.
11. **Keywords/hashtags**: generated against the platform-playbook tiering rules (niche/medium
    /broad mix, per-platform counts) instead of free-form.
12. **Audio/video**: OmniVoice voice presets per business (brand voice → voice choice);
    OpenMontage briefs enforce hook-in-3s, captions-on, 9:16 for Reels/TikTok.
13. **`php artisan keys:doctor`**: live-verifies every configured provider (Anthropic, OpenAI,
    Gemini, custom platforms incl. Groq, social app credentials presence, OmniVoice health,
    OpenMontage readiness, Telegram bot) with minimal/free calls; prints a table; runs
    post-deploy; surfaced on the System page. "Nothing non-functional" becomes checkable.

## E — Delivery

14. Full suite green → release pipeline → VPS service install (OmniVoice container,
    OpenMontage venv) → `keys:doctor` on prod → live verification → docs/memory update.
    Everything feature-flagged so the platform stays functional even if a local AI service
    is stopped.
