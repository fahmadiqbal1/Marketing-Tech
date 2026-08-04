<?php

/*
|--------------------------------------------------------------------------
| Page Setup Guides
|--------------------------------------------------------------------------
|
| Keyed by URL path prefix (NO leading slash — matches request()->path()).
| The page-guide partial resolves the current page by LONGEST-PREFIX match,
| so 'dashboard/social' wins over 'dashboard' for /dashboard/social.
|
| Each entry:
|   'title' => short page name (shown as "<title> — Guide")
|   'intro' => 1-2 sentence plain-language purpose of the page
|   'steps' => ordered how-to strings (may contain <strong>/<em>/<a> HTML)
|   'tips'  => optional array of gotchas / pro tips
|
| Content is authored (trusted) HTML — rendered with {!! !!} in the partial.
|
*/

return [

    // ── Overview ──────────────────────────────────────────────────────────
    'dashboard' => [
        'title' => 'Overview',
        'intro' => 'Your daily home base: a live snapshot of what the autonomous marketing department did while you were away, and anything waiting on you.',
        'steps' => [
            'Read the stat cards first — <strong>Workflow Status</strong>, <strong>AI Cost History</strong>, <strong>Cost by Model</strong> and <strong>Jobs by Agent</strong> tell you how much work ran and what it cost.',
            'Watch the <strong>bell icon</strong> in the top-right. A number badge means items are waiting for your approval — click it to jump straight to <a href="/dashboard/workflows?status=owner_approval" class="text-violet-400 hover:underline">what needs approving</a>.',
            'Scan <strong>Recent Workflows</strong> and <strong>System Events</strong> for anything red. Emerald/green is healthy; red or "failed" needs a look.',
            '<strong>Content Velocity</strong> and <strong>Social Intelligence</strong> show how much content is flowing and what the agents are learning about your audience.',
        ],
        'tips' => [
            'Suggested 5-minute daily routine: (1) clear the approval bell, (2) glance at AI cost vs. yesterday, (3) skim System Events for red. If nothing is red and the bell is empty, you are done.',
            'Most hands-on work actually happens in Telegram — this page is the read-only scoreboard.',
        ],
    ],

    // ── Campaigns ─────────────────────────────────────────────────────────
    'dashboard/campaigns' => [
        'title' => 'Campaigns',
        'intro' => 'Email and outreach campaigns — their health, send activity, and revenue attribution.',
        'steps' => [
            'Click <strong>+ New Campaign</strong> and fill in the name, type, audience, subject and a schedule time, then save.',
            'Creating a campaign queues the marketing agent to build it and — at the scheduled time — send it. Agent runs then appear against the campaign.',
            'Open any campaign to see its live detail chart (agent runs and outputs per day). This is real data, not a placeholder.',
            'Use <strong>Pause</strong> / <strong>Resume</strong> on a running campaign to stop or restart its sends.',
        ],
        'tips' => [
            'A campaign showing zero sends usually means no audience matched or the schedule is still in the future — check the schedule time first.',
        ],
    ],

    // ── Content ───────────────────────────────────────────────────────────
    'dashboard/content' => [
        'title' => 'Content',
        'intro' => 'Every piece of content the agents have drafted, scheduled, or published — the flat library behind your social calendar.',
        'steps' => [
            'Use the status filter to switch between <strong>drafts</strong>, <strong>scheduled</strong>, and <strong>published</strong> items.',
            'Click <strong>Add to Content Calendar</strong> to hand the agent a topic. With AI-enrich on it writes the full caption, generates hashtags, and runs a compliance check.',
            'Approvals for scheduled posts happen on the <a href="/dashboard/social" class="text-violet-400 hover:underline">Social</a> page (Calendar tab) or via the Telegram approval card — nothing publishes until it is approved.',
        ],
        'tips' => [
            'This page is the flat list; the weekly board view lives under Social → Calendar.',
        ],
    ],

    // ── Social ────────────────────────────────────────────────────────────
    'dashboard/social' => [
        'title' => 'Social Media',
        'intro' => 'Connect your social accounts and run the whole content calendar. Five tabs across the top: Calendar, Connect, Hashtags, Trends, and Credentials.',
        'steps' => [
            '<strong>Start on the Credentials tab.</strong> For each platform click <strong>Setup guide</strong> (per-platform, step-by-step), copy the <strong>Callback URL</strong> shown into your developer app, then enter the Client ID / Secret and click <strong>Save &amp; Verify</strong>. Wait for the badge to read <em>Credentials OK</em>.',
            'Move to the <strong>Connect</strong> tab and click <strong>Connect via OAuth</strong> (Instagram connects via Facebook). This logs into the real platform and links the account — the status dot turns green / <em>Healthy</em>.',
            'On the <strong>Calendar</strong> tab click <strong>+ New Entry</strong> (or "+ add" on a day) to schedule a post. Leave "Let the AI agent refine this" ticked for platform-tuned copy and hashtags.',
            'Approve drafts in the amber <strong>Inbox</strong> at the top of Calendar (or from the Telegram card). A post only goes out once its moderation status is <em>approved</em> — this is the safety gate.',
            'Auto-posting stays off until the <code>SOCIAL_AUTO_POST_ENABLED</code> flag is enabled; until then approved posts wait for a manual publish.',
        ],
        'tips' => [
            'Credentials failing to verify is almost always a Callback URL that does not exactly match the one on this page — copy it with the Copy button, never re-type it.',
            'The Hashtags tab stores reusable tag sets per platform; the Trends tab shows insights derived from your knowledge base (no live API calls).',
        ],
    ],

    // ── Knowledge ─────────────────────────────────────────────────────────
    'dashboard/knowledge' => [
        'title' => 'Knowledge Base',
        'intro' => 'The RAG vector store the agents read from. Everything here shapes what they write and decide — feed it your brand, services, tone, and past wins.',
        'steps' => [
            'Click <strong>Add to Knowledge Base</strong> and paste text: brand guidelines, service lists, FAQs, past high-performing posts. Long content is auto-chunked and embedded.',
            'Use <strong>GitHub Import</strong> to pull an entire public or private repo (Repository URL is required; add a token for private repos). Files queue for background processing.',
            'Search the store at any time to confirm the agents can find a fact. The <strong>Agent Capabilities</strong> panel shows what they can act on.',
        ],
        'tips' => [
            'Garbage in, garbage out: the single biggest lever on content quality is what you put here. Add real service details and tone examples early.',
            'Imports run in the background — the progress bar shows ingested / total; large repos take a few minutes.',
        ],
    ],

    // ── Hiring ────────────────────────────────────────────────────────────
    'dashboard/hiring' => [
        'title' => 'Hiring',
        'intro' => 'Post roles, share your careers page, and let the AI screen applicants. The pipeline fills itself and digests the best candidates to you.',
        'steps' => [
            'In <strong>Post a job</strong> fill in the title and description (required) plus department, location, type and level, then click <strong>Post job</strong>.',
            'Share <strong>Your public careers page</strong> link (Copy button) on LinkedIn etc., or point a custom careers domain at it — applicants apply there and flow straight into your pipeline.',
            'Optionally expand <strong>Receive resumes by email</strong> and wire a provider inbound route at the webhook URL shown, so emailed résumés auto-appear, AI-screened.',
            'Use <strong>Promote</strong> on an open role to create draft LinkedIn / Facebook recruitment posts — they land in your content calendar for approval like any other post.',
            'Every day the top 5 candidates per active role are digested to you (Telegram + email). Click <strong>Open full board →</strong> for the complete <a href="/dashboard/candidates" class="text-violet-400 hover:underline">candidate board</a>.',
        ],
        'tips' => [
            'Plain mail forwarding will NOT reach the webhook — you need a provider inbound-email service (Mailgun Routes, Postmark inbound, or SendGrid Inbound Parse).',
            'The daily digest only surfaces the top 5 per role; the full board always shows everyone.',
        ],
    ],

    // ── Candidates ────────────────────────────────────────────────────────
    'dashboard/candidates' => [
        'title' => 'Candidates',
        'intro' => 'The full applicant board across every role — where you move people through the hiring stages.',
        'steps' => [
            'Each applicant sits in a stage: <strong>applied → screening → interview → offer → hired</strong> (or rejected). AI screening scores them on entry.',
            'Use the filters to narrow by role, stage or score; <strong>Clear all filters</strong> resets the view.',
            'Open a candidate to read their AI screening summary, then move them to the next stage.',
        ],
        'tips' => [
            'The daily digest only surfaces the top 5 per role — this board always shows everyone, so check here before rejecting anyone in bulk.',
        ],
    ],

    // ── Agent Pipeline ────────────────────────────────────────────────────
    'dashboard/pipeline' => [
        'title' => 'Agent Pipeline',
        'intro' => 'Live visibility into every agent, its capabilities, and what it is executing right now.',
        'steps' => [
            'Each card is an agent (Content, Marketing, Media, Hiring, Growth, Knowledge) with the tools it can call.',
            'Watch the <strong>Live Execution Feed</strong> to see steps stream as the agents work.',
            'This is a monitoring view — you rarely act here; it is for understanding what the system is doing.',
        ],
        'tips' => [
            'If an agent looks stuck, check Agent Jobs for queue pressure and System Events for errors.',
        ],
    ],

    // ── Workflows ─────────────────────────────────────────────────────────
    'dashboard/workflows' => [
        'title' => 'Workflows',
        'intro' => 'Every multi-step workflow run, its status and logs — plus the queue where runs wait for your sign-off.',
        'steps' => [
            'Filter by status. <strong>owner_approval</strong> means the workflow paused and needs you to approve before it continues — this is exactly what the top-bar bell links to.',
            'Open a run to read its step-by-step log, then <strong>Approve</strong> to let it proceed or <strong>Cancel</strong> to stop it.',
            'Use <strong>Retry</strong> on a failed run to re-dispatch it after you have addressed the underlying cause.',
        ],
        'tips' => [
            'owner_approval is a deliberate hand-off: the agent did the work and is asking permission for the consequential step (e.g. sending or publishing).',
        ],
    ],

    // ── Agent Jobs ────────────────────────────────────────────────────────
    'dashboard/jobs' => [
        'title' => 'Agent Jobs',
        'intro' => 'The raw execution records for every agent job, plus live queue pressure across the Horizon workers.',
        'steps' => [
            'The <strong>Queue Depth</strong> panel shows how many jobs are waiting per queue. A steadily rising number means the workers are falling behind.',
            'Filter jobs by status (pending, running, completed, failed) and agent type to find a specific run.',
            'Open a failed job to read its error — the most common failure reason is also surfaced on the Overview page.',
        ],
        'tips' => [
            'Occasional failures are normal (rate limits auto-retry). Worry when the failed count climbs continuously, or when a queue depth never drains.',
        ],
    ],

    // ── System Events ─────────────────────────────────────────────────────
    'dashboard/system' => [
        'title' => 'System Events',
        'intro' => 'A running log of platform events, warnings, and errors — the audit trail for what happened and when.',
        'steps' => [
            'Filter by <strong>Info</strong>, <strong>Warning</strong>, or <strong>Error</strong> to focus the list.',
            'Red error events are worth reading in full; they often explain a failed job or a degraded integration.',
        ],
        'tips' => [
            'Critical failures (like a queue worker crash) are emitted here automatically — a sudden burst of errors is your earliest warning sign.',
        ],
    ],

    'dashboard/approvals' => [
        'title' => 'Approvals',
        'intro' => 'Everything waiting on a decision from you, across every client, sorted by risk before age. This is where your attention should go first each morning.',
        'steps' => [
            'The <strong>risk badge</strong> tells you why an item is here. Low and medium are routine content; high means money, a regulated claim, or a bulk action.',
            'Tick the checkboxes and use <strong>Approve selected</strong> for routine content. High-risk items and campaign concepts cannot be bulk-approved — open them individually.',
            'Every item shows the <strong>policy reason</strong> it needs you: usually the client\'s autonomy level, or a risk escalation the content triggered.',
            'Items older than 72 hours are marked <strong>expired</strong>. Use "Return expired to draft" — publishing a three-day-old "today only" post is worse than not publishing it.',
        ],
        'tips' => [
            'If a client\'s routine content keeps landing here, raise its autonomy level on the client detail page (Operator → the client → Autonomy). That is the lever that shrinks this queue.',
        ],
    ],

    'dashboard/outcomes' => [
        'title' => 'Outcomes',
        'intro' => 'What the marketing actually produced. Business outcome is shown first and activity second, on purpose — impressions and clicks are signal, but leads, conversions and revenue are what the client is paying for.',
        'steps' => [
            'Platform activity (impressions, clicks) and enquiries are pulled in automatically each morning. Every write is idempotent, so nothing is ever double-counted.',
            '<strong>Record an outcome</strong> for anything the platform cannot see — a booking, a sale, its value, offline spend. Without revenue entered, ROAS simply cannot be calculated.',
            'Attach a <strong>campaign</strong> when you record something and it becomes a declared attribution. Leave it blank and it still counts toward totals but is never credited to a campaign.',
            '<strong>By campaign</strong> is ranked on conversions and leads, not clicks — so "winner" means the campaign that moved the business, not the one that got the most attention.',
        ],
        'tips' => [
            'Read the amber caveats box before quoting any number. It says plainly what the data cannot support — how much of the outcome was attributable, whether spend is missing, and whether any of it came from simulated metrics.',
        ],
    ],

    'dashboard/reviews' => [
        'title' => 'Weekly review',
        'intro' => 'The Monday deliverable: what shipped last week, what failed, what it cost, and what to do next. Generated automatically at 07:00 each Monday for the week just ended.',
        'steps' => [
            'Read the <strong>headline</strong> and the four numbers first — published (with the change on the previous week), failures, AI cost and what is waiting on you.',
            '<strong>Recommended next actions</strong> are derived from the actual figures, each with the reason attached. They are not generic advice; if the list is empty, nothing in the data warranted an action.',
            'Add <strong>your notes</strong> — the strategic judgment the numbers cannot supply — then <strong>Sign off</strong>.',
            'A signed-off review is never overwritten by regeneration, so it is safe to treat as the record of that week.',
        ],
        'tips' => [
            'Operators also get a portfolio roll-up (purple border) built from the per-client reviews, so its totals always agree with them. It highlights clients that shipped nothing — the failure mode a per-client view misses.',
        ],
    ],

    'admin/portfolio' => [
        'title' => 'Portfolio',
        'intro' => 'Every client on one screen. Built to answer the five questions that open the working day without entering each client workspace.',
        'steps' => [
            '<strong>Needs a decision from you</strong> is the ranked inbox — red first, then amber. Each line says which client and why.',
            'The <strong>client table</strong> shows autonomy, readiness, what is waiting, what ships in the next 24 hours, spend and health.',
            'A <strong>capped</strong> badge means you configured more autonomy than the client is set up for — open the client to see which readiness checks are blocking.',
            'A client with 0 published in 7 days and nothing queued is flagged even when every other metric looks fine. That silent-failure case is the one worth catching early.',
        ],
        'tips' => [
            'Health is red when something may already be wrong for the client (unverified publish, unhealthy account) and amber when work failed but was contained.',
        ],
    ],

    'dashboard/operations' => [
        'title' => 'Exceptions',
        'intro' => 'The one screen for work that did not finish cleanly: blocked tools, publishes we could not confirm, stuck tasks, failed workflows and dead-lettered agents. If this page is empty, nothing needs you.',
        'steps' => [
            '<strong>Circuit breakers</strong> — a tool is refusing calls after repeated failures. It retries itself with one probe after the cooldown; only press <strong>Reset</strong> if you know the underlying problem is fixed.',
            '<strong>Unverified publishes</strong> — we could not confirm whether the post reached the platform, so it is held rather than retried. Reconciliation checks the platform every 5 minutes and clears these on its own.',
            '<strong>Stuck tasks</strong> and <strong>failed workflows</strong> — the workflow engine reaps and retries these; use <strong>Retry</strong> for one that has exhausted its attempts.',
            '<strong>Dead letters</strong> — an agent used its whole step budget without reaching an answer. Usually means the instruction was too broad; re-issue it in smaller pieces.',
        ],
        'tips' => [
            'Only release a publish claim after you have checked the platform yourself and confirmed the post is NOT live. Releasing a claim for a post that did go out will publish it a second time.',
            'A breaker that has opened several times in a row (see the ×N count) is telling you the integration is genuinely broken, not flaky — check credentials before resetting it again.',
        ],
    ],

    // ── Agent OS ──────────────────────────────────────────────────────────
    'dashboard/agent-os' => [
        'title' => 'Agent OS',
        'intro' => 'A deep diagnostic console for the agent kernel — scheduler, memory, storage, tools, prompt cache, and policy. Advanced; safe to ignore day-to-day.',
        'steps' => [
            'The panels mirror an operating system: <strong>Scheduler</strong>, <strong>Memory</strong>, <strong>Storage</strong>, <strong>Tools (24h)</strong>, <strong>Context · Prompt Cache</strong>, and <strong>Policy</strong>.',
            '<strong>Capability Sheets</strong> and <strong>Boot Sequence · Business Profile</strong> show what the agents know about your business.',
            'Use this only when debugging behaviour with support — normal operation never requires it.',
        ],
        'tips' => [
            'Nothing here needs your action for the platform to run. It is a window, not a control panel.',
        ],
    ],

    // ── Intelligence ──────────────────────────────────────────────────────
    'dashboard/intelligence' => [
        'title' => 'Intelligence Dashboard',
        'intro' => 'Strategic decisions, model performance, and outcome learning — how the system is optimising itself over the last 30 days.',
        'steps' => [
            'Review <strong>Decision Actions</strong>, <strong>Domain Performance</strong>, and <strong>Model Performance (UCB1)</strong> to see which models and strategies are winning.',
            '<strong>Budget Allocation</strong> and <strong>Active Strategic Insights</strong> show where spend is going and what the system recommends next.',
            'Hit <strong>Refresh</strong> to pull the latest numbers.',
        ],
        'tips' => [
            'Some panels stay dormant until enough outcome data accumulates — empty charts on a young account are expected, not broken.',
        ],
    ],

    // ── Catchment (healthcare only) ───────────────────────────────────────
    'dashboard/catchment' => [
        'title' => 'Patient Catchment',
        'intro' => 'A healthcare-only view of where your enquiries come from — log them, geocode them, and see demand by neighbourhood on a map.',
        'steps' => [
            'Use <strong>+ Log an enquiry</strong> to record where a patient came from and via which source.',
            'Toggle <strong>Clusters</strong> / <strong>Heatmap</strong> to visualise concentration on the map.',
            'Read <strong>Top neighbourhoods</strong>, <strong>By source</strong>, and the <strong>Funnel</strong> to see which areas and channels convert best.',
        ],
        'tips' => [
            'This tab only appears once you have logged at least one patient enquiry — it is meant for clinics.',
        ],
    ],

    // ── Settings ──────────────────────────────────────────────────────────
    'dashboard/settings' => [
        'title' => 'Settings',
        'intro' => 'Where you plug in the keys and integrations the platform runs on — AI providers, your Telegram bot, email, and app preferences.',
        'steps' => [
            'Under <strong>AI Platforms</strong> paste your OpenAI / Anthropic / etc. keys and click <strong>Test connection</strong> — a green tick means the key works.',
            '<strong>Agent Model Assignments</strong> lets you choose which model each agent uses; the defaults are fine to start.',
            '<strong>Telegram Bot</strong>: message <a href="https://t.me/BotFather" target="_blank" rel="noopener" class="text-violet-400 hover:underline">@BotFather</a> to create a bot, paste its <strong>Bot Token</strong>, click <strong>Save &amp; verify</strong>, then <strong>Register webhook</strong>, then <strong>Send test message</strong> to confirm the round-trip.',
            'Add your allowed chat ID(s) so the bot only talks to you, and configure <strong>Email (SMTP)</strong> if you want password-reset and digest emails.',
            '<strong>Custom AI Platforms</strong> and <strong>MCP Servers</strong> are advanced extension points — skip them unless you know you need them.',
        ],
        'tips' => [
            'The Telegram bot is how you operate the department hands-free — get Save &amp; verify → Register webhook → Send test all green before relying on it.',
            'Keys are stored in the database (not just env) so they survive config caching. Always set them here, never over SSH.',
        ],
    ],

    // ── Billing (only present when billing is enabled) ────────────────────
    'dashboard/billing' => [
        'title' => 'Billing & Plan',
        'intro' => 'Your current plan, usage against its limits, and the link to manage payment.',
        'steps' => [
            'Review your plan and the usage counters against each limit.',
            'Use the checkout / billing-portal buttons to upgrade or update payment details.',
        ],
        'tips' => [
            'Limits only bite when enforcement is switched on; existing accounts are grandfathered to at least the free plan.',
        ],
    ],

    // ── Operator console (admin + admin/tenants/{id} share this prefix) ───
    'admin' => [
        'title' => 'Operator Console',
        'intro' => 'The agency control room: create and manage every client business, from onboarding interview through brand voice to (careful) deletion.',
        'steps' => [
            'In <strong>Add a client business</strong> enter the business name, an optional owner login, and a starting plan. Fill the interview fields — <strong>Website URL</strong>, social pages, <strong>Careers domain</strong>, <strong>Resume intake email</strong> — so the system can scrape the site and auto-build a profile. Click <strong>Create client</strong>.',
            'Open a client to see its <strong>Onboarding checklist</strong> (brand voice, social connected, Telegram token, a login exists, first campaign) — work down the red items.',
            'Set <strong>Brand voice</strong> to shape every piece of AI content for that client, and a <strong>Careers domain</strong> if they want a branded careers page (they CNAME it to us; click <strong>Save domain</strong>).',
            'Use <strong>Add team member</strong> to give the client\'s staff or owner web logins (role member, pre-verified).',
            '<strong>Impersonate</strong> to see exactly what the client sees; <strong>Re-scan website</strong> refreshes their profile. The <strong>Danger zone</strong> permanently deletes a client and all its data — typed confirmation required.',
        ],
        'tips' => [
            'This is an agency tool, not self-serve SaaS: clients do not sign themselves up — you create them here and add their logins.',
            'Filling the interview fields on create triggers a website scrape and an auto-built business profile, so always add the real Website URL.',
        ],
    ],

    // ── Onboarding ────────────────────────────────────────────────────────
    'onboarding' => [
        'title' => 'Welcome',
        'intro' => 'A short first-run setup so the agents have what they need before you start: your business details, a Telegram bot, AI keys, and one social connection.',
        'steps' => [
            'Confirm <strong>Your business</strong> details.',
            '<strong>Connect your Telegram bot</strong> — this is how you will run everything hands-free (create one with @BotFather and paste the token).',
            'Add your <strong>AI keys</strong> so the agents can think.',
            '<strong>Connect a social platform</strong> to prove the posting path works end-to-end.',
        ],
        'tips' => [
            'You can finish these later in Settings, but the platform stays mostly idle until at least the AI keys and Telegram bot are in place.',
        ],
    ],

    // ── Account & Data ────────────────────────────────────────────────────
    'account' => [
        'title' => 'Account & Data',
        'intro' => 'Manage your own login and data: export everything you have, or close the account.',
        'steps' => [
            '<strong>Export your data</strong> downloads a JSON of your records (secrets excluded).',
            '<strong>Delete my account…</strong> starts a password-confirmed, irreversible purge of the business and all of its data.',
        ],
        'tips' => [
            'Deletion is permanent and transactional — there is no undo. Export first if you might ever want the data back.',
        ],
    ],

];
