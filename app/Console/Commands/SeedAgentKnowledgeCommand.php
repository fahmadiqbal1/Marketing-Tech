<?php

namespace App\Console\Commands;

use App\Models\KnowledgeBase;
use App\Services\Memory\MemoryEmbeddingService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Seed a high-quality, role-specific knowledge base for every agent so the
 * pipeline cards stop showing "no knowledge" and agents retrieve genuinely
 * useful, compliance-aware reference material at run time.
 *
 *   php artisan knowledge:seed-agent-kb {business_id}
 *
 * Entries are scoped to the given business_id (so they show on that tenant's
 * pipeline cards under BusinessScope) and embedded into memory_embeddings so
 * ContextAssembler can retrieve them immediately. Idempotent: re-running skips
 * anything already present (dedup by content_hash).
 *
 * Categories map 1:1 to agent types (marketing/content/media/hiring/growth/
 * knowledge) plus shared 'brand' and 'general' that every agent also pulls in
 * via getRagCategories().
 */
class SeedAgentKnowledgeCommand extends Command
{
    protected $signature   = 'knowledge:seed-agent-kb {business_id : Tenant to scope the knowledge to}';
    protected $description = 'Seed high-quality, role-specific knowledge for every agent (idempotent).';

    /** Titles that stay tenant-scoped — everything else seeds as SHARED so future
     *  tenants automatically inherit the platform's brain. Must stay in sync with
     *  ReclassifySharedKnowledgeCommand::TENANT_TITLES. */
    private const TENANT_TITLES = [
        'Aviva Healthcare — Brand Profile & Facts',
        'Aviva Brand Voice & Tone',
        'Aviva Visual Identity & Brand System',
        'Service-Specific Content Angles for Aviva',
        'Aviva AEO Doctrine: YouTube Wins AI Overviews — Top-Priority Discoverability Channel',
    ];

    public function handle(MemoryEmbeddingService $memory, \App\Services\LessonService $lessons): int
    {
        $businessId = (string) $this->argument('business_id');

        $createdTenant = 0; $createdShared = 0; $skipped = 0; $embedded = 0; $doctrines = 0;

        foreach ($this->entries() as $category => $items) {
            foreach ($items as $tuple) {
                $title      = $tuple[0];
                $content    = trim($tuple[1]);
                $importance = (float) ($tuple[2] ?? 0.6);
                $isDoctrine = (bool)  ($tuple[3] ?? false);

                // Decide scope: tenant-titled entries stay scoped, everything else
                // is universal → business_id = NULL so every tenant inherits it.
                $isTenant      = in_array($title, self::TENANT_TITLES, true);
                $rowBusinessId = $isTenant ? $businessId : null;
                $hash          = md5(mb_substr(strtolower(preg_replace('/\s+/', ' ', $content)), 0, 1000, 'UTF-8'));

                $existsQ = KnowledgeBase::withoutGlobalScopes()->where('content_hash', $hash);
                $rowBusinessId === null
                    ? $existsQ->whereNull('business_id')
                    : $existsQ->where('business_id', $rowBusinessId);
                if ($existsQ->exists()) {
                    $skipped++;
                    continue;
                }

                $preview = mb_substr($content, 0, 200, 'UTF-8');
                $id      = (string) Str::uuid();

                KnowledgeBase::withoutGlobalScopes()->create([
                    'id'           => $id,
                    'title'        => $title,
                    'content'      => $content,
                    'category'     => $category,
                    'tags'         => array_values(array_filter([
                        $category, 'curated',
                        $isTenant ? 'aviva' : 'platform',
                        $isDoctrine ? 'doctrine' : null,
                    ])),
                    'source'       => $isDoctrine ? 'seed:doctrine' : 'seed:agent-kb',
                    'business_id'  => $rowBusinessId,    // explicit (null = shared)
                    'chunk_index'  => 0,
                    'parent_id'    => null,
                    'content_hash' => $hash,
                    'node_id'      => '0001',
                    'index_tree'   => [
                        'title'   => $title,
                        'summary' => $preview,
                        'nodes'   => [['node_id' => '0001', 'title' => $title, 'summary' => $preview]],
                    ],
                    'access_count' => 0,
                ]);
                $isTenant ? $createdTenant++ : $createdShared++;

                // source_type stays the coarse knowledge|lesson bucket (what
                // ContentAssembler falls back to displaying), but $category
                // now carries the real value (e.g. 'agent-skills') so the
                // MemoryEmbeddingService::search() category filter has
                // something to actually match against.
                if ($memory->remember($rowBusinessId, $category === 'lesson' ? 'lesson' : 'knowledge', $id, $title . "\n" . $content, $importance, category: $category)) {
                    $embedded++;
                }

                // Doctrines also land in the ReasoningBank (category=lesson) so
                // LessonService::recallBlock surfaces them via FTS when
                // EnrichCalendarEntryJob composes a prompt — covering the lesson
                // retrieval path in addition to the category + vector paths.
                if ($isDoctrine) {
                    $lesson = $lessons->record(
                        businessId: $rowBusinessId,
                        signalType: 'doctrine',
                        title:      'Doctrine: ' . $title,
                        lesson:     $title . ' — ' . mb_substr($content, 0, 500),
                        tags:       ['doctrine', $category, 'aeo', 'strategy'],
                    );
                    if ($lesson) {
                        $doctrines++;
                        // Embed the lesson row immediately (don't wait for the 6h backfill).
                        $memory->remember($rowBusinessId, 'lesson', $lesson->id, $lesson->title . "\n" . $lesson->content, max($importance, 0.9));
                    }
                }
            }
        }

        $this->info("Agent KB seed: created {$createdShared} shared + {$createdTenant} tenant ({$businessId}), skipped {$skipped}, embedded {$embedded}, doctrines {$doctrines}.");
        return self::SUCCESS;
    }

    /**
     * @return array<string, array<int, array{0:string,1:string}>>
     */
    private function entries(): array
    {
        return [
            'content'   => $this->contentEntries(),
            'marketing' => $this->marketingEntries(),
            'media'     => $this->mediaEntries(),
            'hiring'    => $this->hiringEntries(),
            'growth'    => $this->growthEntries(),
            'knowledge' => $this->knowledgeEntries(),
            'brand'     => $this->brandEntries(),
            'general'   => $this->generalEntries(),
        ];
    }

    private function contentEntries(): array
    {
        return [
            ['Healthcare Content Pillars & Weekly Mix', <<<TXT
Run all social content against five pillars so the feed builds trust, not just noise:
1) EDUCATE — answer real patient questions (e.g. "What does a CBC blood test tell you?", "When should a child see a dentist?"). Position the clinic as a helpful expert.
2) TRUST & CREDENTIALS — qualified team, modern equipment, hygiene/safety standards, accreditations, transparent hours and pricing.
3) SERVICE SPOTLIGHT — one service at a time (lab, X-ray, ultrasound, ECG, dental, hydrafacial, laser hair removal, pharmacy, GP) explained simply with who it's for.
4) CARE & EMPATHY — reassurance, what to expect on a visit, reducing anxiety, family-friendly tone.
5) COMMUNITY & LOCAL — Faisalabad context, awareness days, seasonal health (dengue, flu, Ramadan fasting tips).
Weekly mix for a single platform: 2 Educate, 1 Service Spotlight, 1 Trust, 1 Care/Community. Never more than ~30% overtly promotional. Lead with patient value; the booking ask is the close, not the hook.
TXT],
            ['Platform Copy Playbook — length, tone, structure, CTA', <<<TXT
Write to each platform's native shape:
- LinkedIn: professional, 1–3 short paragraphs, a soft CTA, 5–8 hashtags. Best for credibility, hiring, B2B (corporate health tie-ups).
- Facebook: warm and conversational, can be longer, 8–12 hashtags. Strongest channel for a local Pakistani clinic; community tone wins.
- Instagram: punchy first line (the hook), short lines with line breaks, tasteful emoji, 10–15 hashtags. Carousels for "how it works"; Reels for reach.
- X/Twitter: under 280 chars INCLUDING hashtags; 2–4 tags max; one clear idea.
- TikTok: caption is a 1–2 sentence hook; the video carries the message; 8–12 hashtags.
- YouTube: descriptive titles + chapters; 5–10 tags; good for explainer/long-form.
Every post: HOOK (stop the scroll) → VALUE (teach/reassure) → CTA (one action). CTAs that work locally: "Book on WhatsApp", "Call to reserve your slot", "Walk in 9am–9pm". One CTA per post.
TXT],
            ['Compliance-Safe Medical Copywriting', <<<TXT
Healthcare copy must protect patients and the clinic's licence. Hard rules:
- NEVER promise cures, guaranteed results, or "100%/permanent" outcomes. Use measured language: "may help", "designed to", "many patients find".
- No fear-mongering or shaming to drive bookings.
- No fabricated statistics, fake reviews, or invented testimonials. Use real, consented patient stories only — and never reveal identifying details without written consent.
- Don't diagnose or prescribe in captions; encourage consultation.
- Before/after imagery (e.g. hydrafacial, laser): only with consent, no retouching that misrepresents results, add "results vary".
- Avoid comparative claims against named competitors.
- Prescription medicines: do not advertise prescription drugs to the public; keep pharmacy content about service/availability, not specific Rx promotion.
When in doubt, soften the claim and route to human approval. Trust compounds; one misleading post can cost the clinic's reputation.
TXT],
            ['Caption Frameworks, Hooks & CTA Library', <<<TXT
Frameworks:
- AIDA: Attention (hook) → Interest (why it matters) → Desire (benefit/reassurance) → Action (CTA).
- PAS: Problem → Agitate (gently) → Solution. Great for "nagging cough", "tooth sensitivity", "fatigue — get your levels checked".
First-line HOOKS that stop the scroll: a relatable question ("Ignoring that tooth pain?"), a myth-bust ("Ultrasound is not just for pregnancy"), a number ("3 signs you need a blood test"), or empathy ("Booking a test shouldn't be stressful").
CTA LIBRARY (pick ONE): "Message us on WhatsApp to book", "Call 9am–9pm to reserve", "Save this for your next checkup", "Tag someone who needs this", "Walk in — no appointment needed for lab tests".
Keep sentences short. One idea per post. End with the single next step.
TXT],
            ['Urdu / Roman Urdu Localization for Faisalabad', <<<TXT
The Faisalabad audience mixes languages. Match the platform and message:
- Use ENGLISH for clinical/credential content and LinkedIn.
- Use ROMAN URDU (Urdu written in English letters) for warm, everyday Facebook/Instagram captions — it feels personal and is widely read on phones.
- Use URDU SCRIPT for emotional, community, or elder-facing messages and festival greetings.
- Code-mixing is natural ("Apna annual checkup book karein — modern lab, fast reports"). Keep it respectful and clear.
- Address people warmly and formally (aap, not tum). Use inclusive, family-oriented framing.
- Localize references: Ramadan fasting tips, winter checkups, dengue season precautions, school health.
- Keep medical terms in English where that's how locals say them (e.g. "X-Ray", "ultrasound", "blood test") even inside Urdu sentences.
Always keep the core call-to-action unmistakable in whichever language the post uses.
TXT],
            ['Service-Specific Content Angles for Aviva', <<<TXT
Ready angles per service (rotate so no service is neglected):
- Pathology Lab: "fast, accurate reports", fasting prep tips, common test explainers (CBC, lipid, HbA1c, thyroid), home-sample mention if offered.
- Digital X-Ray: low-dose digital, quick imaging for injuries/chest, walk-in convenience.
- Ultrasound: not just pregnancy — abdominal, thyroid, soft-tissue; reassurance + what to expect.
- ECG: heart-health awareness, when your doctor may order one, quick & painless.
- Dental + Dental X-Ray: cleaning, fillings, sensitivity, kids' first visit, before-bed routine tips.
- Hydrafacial: gentle deep-clean glow, who it suits, "results vary", no downtime.
- Laser Hair Removal (LightSheer Duet): comfort, sessions explained honestly, skin-type suitability, realistic expectations.
- In-house Pharmacy: convenience of getting medicines on-site after consultation (no Rx-drug promotion).
- GP/General Consultation: one roof for diagnosis → tests → pharmacy; family doctor relationship.
Each angle = Educate first, then a soft booking CTA.
TXT],
            ['AEO Doctrine: When Search Visibility Is the Goal, Lead with a YouTube Short', <<<TXT
DOCTRINE — APPLY EVERY TIME SEO / DISCOVERABILITY / SEARCH-VISIBILITY / AWARENESS MATTERS.

Google's AI Overview surfaces YouTube Shorts and YouTube videos alongside web
results. That means YouTube is the only social format with direct AI Overview
inclusion potential. Text-only IG / FB / X / LinkedIn posts do NOT get this
benefit. For Answer Engine Optimization (AEO), YouTube is the lever.

Production rule when the brief is awareness, education, "how do I…", or any
search-driven topic:
1. Start with a YOUTUBE SHORT (or full video for explainers). Hook in the first
   second; speak the exact query a patient would type ("blood test fasting
   rules", "how does ultrasound work?", "tooth sensitivity what to do").
2. Caption + title MUST contain the search query verbatim — YouTube indexes
   them and Google AI Overview matches against them.
3. Repurpose the Short to Instagram Reels, TikTok, Facebook Reels — same vertical
   asset, platform-tuned caption. The Short is the source of truth.
4. Add a transcript/long description on YouTube; Google reads it.
5. Only fall back to text-first posts when the goal is NOT search visibility
   (e.g. booking nudge to existing followers).

Default deliverable for an SEO / AEO / discoverability brief is therefore: one
YouTube Short + 4-6 platform-adapted repurposes from it.
TXT, 0.95, true],
        ];
    }

    private function marketingEntries(): array
    {
        return [
            ['New Clinic Launch Marketing Playbook', <<<TXT
A new clinic launch has three phases:
PRE-LAUNCH (6–8 weeks out): build anticipation. "Coming soon to Faisalabad" teasers, founder/team story, facility/equipment sneak peeks, hiring announcements (doubles as buzz), an email/WhatsApp waitlist, and a countdown. Collect contacts early.
LAUNCH WEEK: opening announcement across all channels, opening-week health-check package, ribbon/visit invitation, behind-the-scenes Reels, respond fast to every enquiry. Make booking frictionless (WhatsApp + phone).
POST-LAUNCH (ongoing): convert curiosity into habit — first-visit experience, reviews request, recall reminders, consistent educational content.
For Aviva specifically, lead with the USP: multiple services (lab, imaging, dental, GP, pharmacy, aesthetics) under one roof with modern equipment — convenience + trust. Track waitlist size, enquiry volume, and first-month bookings as launch KPIs.
TXT],
            ['Patient Acquisition Funnel for Clinics', <<<TXT
Map every effort to a funnel stage:
- AWARENESS: educational + community content, local reach ads, Google Business Profile visibility. Metric: reach, profile views, new followers.
- CONSIDERATION: service explainers, trust content (team, equipment, hygiene), reviews, FAQs. Metric: saves, shares, profile clicks, WhatsApp opens.
- CONVERSION: clear offers, easy booking (WhatsApp/call/walk-in), reminders. Metric: enquiries, appointments booked, appointment conversion rate, cost per acquisition (CAC).
- RETENTION: recall reminders, follow-ups, loyalty, newsletters. Metric: repeat visits, referrals, no-show rate.
Rule: don't push conversion content to a cold audience. Warm them with awareness/consideration first. A healthy local clinic mix is roughly 60% awareness/education, 25% consideration/trust, 15% direct conversion. Review weekly and shift budget toward whatever produces booked appointments, not just likes.
TXT],
            ['Ethical Healthcare Promotions & Seasonal Campaigns', <<<TXT
Offers can drive bookings without cheapening trust:
- Health-check PACKAGES (e.g. "Annual Family Wellness Panel") bundle value and are easy to understand — better than discounting single tests.
- Opening / festival offers framed around care, not desperation.
- Seasonal hooks for Pakistan: Ramadan (fasting-friendly testing times, pre-fast checkups), winter (flu, vitamin D, elderly checkups), monsoon/dengue season (awareness + testing), back-to-school (kids' dental + vision), Independence Day community goodwill.
Guardrails: never discount in a way that implies lower quality; never advertise prescription drugs; be transparent about what a package includes and excludes; show real prices. Keep urgency honest ("offer ends 31st", not fake scarcity). Promotions should feel like a community service, reinforcing Aviva as the trusted local clinic.
TXT],
            ['Channel Strategy for Pakistan (WhatsApp-first)', <<<TXT
For a local Faisalabad clinic, prioritise where patients actually are:
1) WHATSAPP BUSINESS — the primary booking + reminder + support channel. Set up catalog, quick replies, broadcast lists (with consent), away messages. Most enquiries and confirmations happen here.
2) FACEBOOK + INSTAGRAM — top of funnel reach and community; Facebook skews broader/older locally, Instagram younger. Run modest geo-targeted reach/engagement ads around Faisalabad.
3) GOOGLE BUSINESS PROFILE — critical for "lab near me / clinic in Faisalabad" intent; keep hours, photos, services, reviews fresh.
4) SMS — appointment reminders and results-ready alerts.
5) LOCAL PARTNERSHIPS — schools, gyms, corporates, nearby pharmacies/doctors for referrals.
Spend guidance for a new clinic: keep paid spend small and local, weight toward Facebook/Instagram reach + GBP; let WhatsApp + organic content do the conversion. Measure cost per booked appointment, not per click.
TXT],
            ['KPIs & Campaign Measurement', <<<TXT
Define the goal before the campaign, then measure what matters:
- North-star for a clinic: booked appointments (and show-ups), not vanity likes.
- Track: reach, engagement rate, profile/website clicks, WhatsApp enquiries, appointments booked, appointment conversion rate, cost per acquisition (CAC), no-show rate, repeat-visit rate, review count/rating.
- Use UTM tags on any links; ask every new patient "how did you hear about us?" and log it.
- Weekly review: what drove bookings, what only drove vanity metrics, where to shift effort/budget.
- Run one test at a time (offer, creative, posting time) so you can attribute lift.
A campaign that gets 10,000 views but zero bookings is a content lesson, not a success. Report outcomes, not activity.
TXT],
            ['AEO Channel Strategy: YouTube Is the AI-Overview Lever — Treat It as Primary Search Channel', <<<TXT
DOCTRINE — STRATEGIC ALLOCATION.

Google's AI Overview now includes YouTube Shorts and YouTube videos in
answer pages. For Answer Engine Optimization (AEO), this changes the channel
hierarchy: YouTube is no longer a side channel — it is THE inclusion lever for
the AI-Overview surface that increasingly displaces classic blue links.

Strategic implications for Aviva's marketing budget + planning:
1. RE-RANK CHANNELS for AEO/awareness goals — YouTube first, then Instagram
   Reels / TikTok (which repurpose the Short), then Facebook / LinkedIn / X
   for engagement once awareness is captured.
2. EVERY awareness or education campaign must produce at least one YouTube
   Short tied to the target search query.
3. ALLOCATE production capacity (filming, voiceover, captions) toward short
   vertical video as the load-bearing asset.
4. KPIs FOR AEO CAMPAIGNS: YouTube impressions + watch time + suggested-by-
   Google traffic + AI-Overview citations (when measurable) — NOT IG vanity
   likes.
5. PAID: complement organic Shorts with YouTube Discovery ads on the same
   search-intent topics.
6. WHEN THIS DOES NOT APPLY: pure bottom-funnel booking nudges to existing
   followers — text/image posts on FB/IG/WhatsApp remain best there.

In short: if the question is "how do we show up when people search for clinics
/ tests / services in Faisalabad?", the answer is "ship a YouTube Short."
TXT, 0.95, true],
        ];
    }

    private function mediaEntries(): array
    {
        return [
            ['Aviva Visual Identity & Brand System', <<<TXT
Aviva's look should read calm, clean, modern and trustworthy — a healthcare brand families relax into.
- Palette: teal / soft green / white as primary; deep slate for text; one warm accent used sparingly. Avoid harsh reds (alarm) and clinical-cold blues.
- Photography style: warm natural light, real staff and real facility, genuine South Asian / Pakistani people and context. Avoid generic Western stock imagery — it breaks local trust.
- Composition: uncluttered, lots of breathing room, one clear subject, eye-level and welcoming (not intimidating equipment close-ups unless explaining a service).
- Typography: clean sans-serif, high legibility, minimal text on images.
- Logo: clear space around it; never on busy backgrounds.
- Consistency beats variety: the same palette and tone across every post is what makes a new clinic look established and safe.
TXT],
            ['Platform Image/Video Specs & Aspect Ratios', <<<TXT
Produce at the right size so nothing is cropped awkwardly:
- Instagram feed: 1:1 (1080×1080) or 4:5 (1080×1350, takes more screen). Stories/Reels: 9:16 (1080×1920).
- Facebook feed: 1:1 or 1.91:1 link images; Stories 9:16.
- LinkedIn: 1200×627 (1.91:1) for posts/links; square also works.
- TikTok: 9:16 (1080×1920) only.
- YouTube: 16:9 (1920×1080); Shorts 9:16.
- X/Twitter: 16:9 or 1:1.
Rules: keep critical content and logos inside a safe zone (avoid edges and the bottom third where UI sits on Reels/TikTok). Minimal text on-image (platforms suppress text-heavy creatives and it rarely localises well). Export high quality but compress for fast mobile loading.
TXT],
            ['What Makes a Strong Clinic Photo or Video', <<<TXT
Visuals must build trust and respect privacy:
DO show — clean reception/waiting area, modern equipment in context, friendly staff portraits (with consent), a service being performed on a consenting model/staff, hygiene cues (gloves, sanitised surfaces), the building exterior/signage for "we're real and findable".
DON'T show — identifiable patients without written consent, clutter or mess, anything that looks unhygienic, dramatic medical imagery that could distress, or misleading before/after edits.
For a NEW clinic with few photos: shoot a small high-quality set (reception, each key machine, team, exterior) and reuse via collages and Reels rather than resorting to generic stock. Real beats polished-but-fake every time. Always prefer the clinic's own enhanced photos over AI-generated visuals for credibility.
TXT],
            ['AI Image/Video Prompt Guidance (Flux / DALL-E / Seedance)', <<<TXT
When generating (only when no suitable real photo exists):
- Structure the prompt: subject + setting + style + lighting + mood + palette + "no text overlay".
- Healthcare style tokens: "clean modern clinic", "warm natural light", "calm teal and soft green palette", "professional, reassuring", "South Asian / Pakistani context".
- Always add: "no text overlay, no logos, no watermarks, no on-screen captions" (text renders badly and won't localise).
- Aspect ratio: map to platform (1:1 IG, 9:16 Reels/TikTok/Shorts, 16:9 LinkedIn/YouTube).
- Avoid: anything implying a specific medical outcome, identifiable real people, or fake "before/after".
- Prefer COLLAGES of the clinic's own real photos for facility/showcase posts — more authentic than synthetic images.
- Video (OpenMontage): short, slow smooth camera movement, single clear scene, no text; keep clips 5s and layer caption/voiceover after.
TXT],
            ['Short-Form Video Recipes (Reels / TikTok / Shorts)', <<<TXT
Short video drives the most reach. Keep it simple and tasteful:
- HOOK in the first 1 second (text or spoken): "3 signs you need a blood test", "What happens during an ultrasound?".
- 5–15s structure: hook → 1 quick value point → soft CTA.
- B-roll ideas per service: clean equipment shots, a report being handed over, a smiling consultation (consented), the pharmacy shelf, the reception welcome.
- Captions/voiceover: add a clear caption for sound-off viewing; an OmniVoice voiceover (calm, bilingual-friendly) can narrate the tip.
- Trend use: only adopt trends that stay professional and respectful for healthcare; skip anything jokey that could undercut trust.
- One idea per video. Post consistently (2–3 Reels/week) rather than one perfect video a month.
TXT],
        ];
    }

    private function hiringEntries(): array
    {
        return [
            ['Clinic Roles & Credentials (Pakistan)', <<<TXT
Core roles for a multi-service clinic and the credentials to verify:
- General Physician / Medical Officer — MBBS + valid PMDC registration; experience in OPD.
- Nurses — diploma/BSc Nursing + Pakistan Nursing Council (PNC) registration.
- Lab Technologist — relevant diploma/BSc MLT; sample handling + machine competence.
- Radiographer / Sonographer — qualification for X-Ray/ultrasound; familiarity with digital systems.
- Dentist — BDS + PMDC registration; + Dental Assistant for chair-side support.
- Pharmacist — Pharm-D / B-Pharm + Pharmacy Council registration to run the in-house pharmacy.
- Aesthetic Therapist — trained for hydrafacial + laser (LightSheer) with device-specific training and safety knowledge.
- Front Desk / Receptionist — communication, scheduling, basic computer + WhatsApp, courteous bedside manner.
Always verify registration numbers and prior experience. Patient-facing roles need empathy as much as technical skill.
TXT],
            ['Job Post Structure that Attracts Talent', <<<TXT
A strong healthcare job post:
1) Clear TITLE + location + type (full/part-time) — "Lab Technologist — Aviva Healthcare, Faisalabad (Full-time)".
2) ABOUT US — one warm paragraph: who Aviva is, the multi-service vision, that it's a fresh, modern clinic to grow with.
3) THE ROLE — what they'll actually do day to day.
4) REQUIREMENTS — qualifications, registration, experience, must-have skills (be realistic; over-asking shrinks the pool).
5) WHAT WE OFFER — growth, learning, supportive team, fair compensation, modern equipment.
6) HOW TO APPLY — easiest possible: WhatsApp number or email + what to send (CV, registration number).
Tone: respectful and inclusive, encouraging women and fresh graduates to apply where suitable. Keep it scannable. The application step must be frictionless on a phone.
TXT],
            ['Screening & Interview Criteria for Healthcare', <<<TXT
Screen for competence AND care:
- Credential check FIRST — verify degree + council registration (PMDC/PNC/Pharmacy Council) before interview.
- Experience relevance — has the candidate done this specific work (e.g. operated this class of ultrasound/lab analyser)?
- Practical assessment — a short hands-on or scenario for technical roles.
- Patient-care attitude — ask behavioural questions ("Tell me about an upset patient you handled"). Empathy, patience, and clear communication are non-negotiable in a clinic.
- Soft skills — punctuality, teamwork, hygiene discipline, honesty.
- Reference checks for clinical roles.
Red flags: unverifiable credentials, vague answers about procedures, dismissive attitude toward patients, gaps they won't explain. Hire slow for clinical roles; a bad clinical hire is a patient-safety and reputation risk.
TXT],
            ['Where to Recruit in Faisalabad / Pakistan', <<<TXT
Match the channel to the role:
- Rozee.pk — broad professional reach for most clinical and admin roles.
- Facebook job groups (Faisalabad jobs, medical/paramedical staff groups) — strong for local lab/nursing/front-desk hiring.
- LinkedIn — doctors, pharmacists, managers, and employer-brand building.
- Medical / nursing / paramedical college networks + alumni — fresh graduates and interns.
- Employee + community referrals — often the highest-quality hires; offer a referral thank-you.
- Local notice + word of mouth around Faisalabad medical community.
For urgent or specialised roles (sonographer, pharmacist), use LinkedIn + direct outreach + referrals together. Always post the role on the clinic's own social channels — it doubles as launch buzz.
TXT],
            ['Employer Branding for a New Clinic', <<<TXT
Talent chooses where it feels it will grow and be respected. For Aviva:
- Tell the STORY — a modern, multi-service clinic being built from the ground up; early team members shape the culture.
- Show the ENVIRONMENT — clean facility, modern equipment, supportive leadership.
- State the VALUE — learning opportunities, fair treatment, a respectful workplace, room to advance as the clinic grows.
- Feature the TEAM — short staff spotlights (with consent) humanise the brand and attract similar people.
- Be RESPONSIVE — reply to applicants quickly and courteously; candidate experience becomes your reputation.
Post hiring content on the same channels as marketing — it signals momentum to patients too ("a real, growing clinic"). Inclusive, warm employer messaging widens and improves the candidate pool.
TXT],
        ];
    }

    private function growthEntries(): array
    {
        return [
            ['Local SEO & Google Business Profile for Clinics', <<<TXT
For "clinic/lab near me" and "X-ray in Faisalabad" intent, Google Business Profile (GBP) is the highest-ROI growth asset:
- Claim and fully complete the profile: exact name, address, phone (NAP), hours (incl. 9am–9pm if applicable), website/WhatsApp link.
- Pick precise categories (Medical clinic, Medical laboratory, Dental clinic, Pharmacy) — primary + secondary.
- List every service with short descriptions.
- Add real photos (exterior, reception, equipment, team) and refresh monthly; profiles with photos get far more clicks.
- Post GBP updates (offers, tips, announcements) regularly.
- Seed and answer the Q&A section with real FAQs.
- Keep NAP identical everywhere online (citations/directories) — inconsistency hurts ranking.
- Use local keywords naturally in descriptions and posts ("blood test Faisalabad", "digital X-ray Faisalabad").
Reviews are the biggest local-ranking lever — see the reputation playbook.
TXT],
            ['Reviews & Reputation Engine', <<<TXT
Reviews drive both ranking and trust. Build a steady, ethical engine:
- ASK every satisfied patient at the right moment (after a good visit/result) with a direct GBP review link via WhatsApp/SMS. Make it one tap.
- Never buy or fake reviews — it's against platform rules and destroys trust if exposed.
- RESPOND to all reviews. Positive: thank them warmly, no medical details. Negative: respond calmly and publicly with empathy, never disclose any patient information or confirm they were a patient, and move specifics to a private channel ("Please WhatsApp us so we can make this right").
- Aim for a consistent trickle of genuine reviews rather than a one-time spike.
- Track average rating and review velocity monthly.
Privacy first: in healthcare, even acknowledging someone's visit publicly can breach confidentiality — keep public replies generic and caring.
TXT],
            ['Retention & Loyalty for Patients', <<<TXT
Acquiring a patient is expensive; keeping one is cheap and compounding:
- RECALL reminders: annual checkups, test follow-ups, dental cleanings, repeat prescriptions — via WhatsApp/SMS with consent. Timely recalls fill the calendar.
- HEALTH-TIP touches: a light monthly WhatsApp/newsletter tip keeps Aviva top-of-mind without selling.
- FAMILY framing: position Aviva as the family's clinic — one trusted place for everyone, all services under one roof.
- Ethical LOYALTY: family wellness packages or a simple health-card for repeat checkups (transparent, value-based — never tied to unnecessary tests).
- Make repeat booking effortless (saved details, WhatsApp quick-book).
Measure repeat-visit rate and recall response rate. A patient who returns and refers is worth more than ten cold impressions.
TXT],
            ['Referral & Community Growth', <<<TXT
Grow through trust networks and the local community:
- PATIENT referrals: a simple, compliant thank-you for referring family/friends (never reward unnecessary tests/treatment).
- DOCTOR/clinic relationships: build referral links with nearby GPs and specialists who need lab/imaging — reliable, fast reports earn repeat referrals.
- COMMUNITY health camps: free BP/sugar/BMI checks at schools, mosques, markets, corporates — goodwill + lead capture + content.
- AWARENESS days: World Diabetes Day, Heart Day, Oral Health Day — run an educational push + a relevant checkup offer.
- PARTNERSHIPS: schools (kids' dental/vision), gyms, corporates (staff health packages).
Community presence builds the kind of word-of-mouth trust that paid ads can't buy — especially valuable for a new clinic establishing itself in Faisalabad.
TXT],
            ['Experimentation & Analytics', <<<TXT
Grow by testing, not guessing:
- Test ONE variable at a time: an offer vs another, two creatives, two posting times, two CTAs. Run long enough to judge.
- Measure LIFT against a baseline, and judge by the bottom-of-funnel metric (booked appointments / WhatsApp enquiries), not vanity likes.
- Keep a simple weekly growth log: what was tried, the result, the decision.
- Watch LEADING indicators (reach, enquiries, profile clicks) for early signal and LAGGING indicators (bookings, repeat visits, reviews) for truth.
- Double down on what produces appointments; cut what only produces applause.
A disciplined weekly review loop beats sporadic big campaigns. Small, compounding improvements are how a local clinic outgrows competitors.
TXT],
        ];
    }

    private function knowledgeEntries(): array
    {
        return [
            ['Knowledge Base Curation Standards', <<<TXT
A useful knowledge base is curated, not hoarded:
- Each entry: a clear, specific TITLE, self-contained CONTENT (a reader/agent should act on it without other context), relevant TAGS, and a SOURCE.
- Categorise by the agent/domain that needs it (content, marketing, media, hiring, growth) plus shared 'brand' and 'general'.
- DEDUPLICATE: before storing, check for near-identical content; merge rather than duplicate (clutter degrades retrieval quality).
- Prefer ACTIONABLE knowledge (frameworks, checklists, do/don'ts) over generic prose.
- Keep it CURRENT: prune outdated facts (prices, hours, offers) and superseded tactics.
- Attribute sources so claims can be verified.
Quality over volume: 20 sharp, trusted entries beat 200 vague ones. The whole point is to make every agent's output more accurate and on-brand.
TXT],
            ['Competitor & Market Research Framework', <<<TXT
Understand the Faisalabad healthcare landscape to position Aviva well:
- IDENTIFY local competitors (other clinics, standalone labs, dental practices, aesthetic centres) and what each offers.
- POSITIONING: note their pricing signals, service range, hours, online presence, review sentiment, and visible strengths/weaknesses.
- GAP ANALYSIS: where is the unmet need? (e.g. all-services-under-one-roof convenience, evening hours, faster lab reports, family focus, modern equipment.) Aviva's multi-service model is a real differentiator — lean into it.
- ETHICS: research public information only; never disparage named competitors in content; compete on value and trust, not attacks.
- Summarise findings into clear positioning statements the marketing + content agents can use.
Re-scan periodically; the local market shifts as new players open.
TXT],
            ['Source Evaluation & Summarization', <<<TXT
Protect output quality by being disciplined about inputs:
- Prefer CREDIBLE sources: recognised health bodies (WHO), peer-reviewed guidance, official platform docs, reputable industry publications. Treat random blogs/forums with caution.
- For medical facts, defer to authoritative guidance and keep claims conservative; when unsure, flag for human/clinician review rather than inventing specifics.
- SUMMARISE into actionable lessons: the key takeaway + how it applies to Aviva, not a wall of quotes.
- NEVER fabricate statistics, study results, or citations. If a number isn't verified, don't state it as fact.
- Capture the SOURCE with each stored insight so it can be re-checked.
The knowledge agent's job is to turn raw information into trustworthy, reusable guidance — accuracy is the product.
TXT],
            ['Regulatory & Advertising Standards Awareness (Pakistan)', <<<TXT
High-level guardrails the whole system should respect (not legal advice — flag uncertainty for human review):
- TRUTHFUL advertising only: no misleading or exaggerated claims about diagnoses, cures, or outcomes.
- Practitioners must hold valid registration (PMDC for doctors/dentists, PNC for nurses, Pharmacy Council for pharmacists); don't imply qualifications the team doesn't have.
- PRESCRIPTION medicines: do not advertise/promote specific prescription drugs to the public; pharmacy content should focus on service and availability.
- PATIENT PRIVACY: never publish identifiable patient information, images, or confirm someone's attendance without written consent.
- Aesthetic/medical procedures (laser, hydrafacial): set realistic expectations, "results vary", no guarantees.
When a request would push past these lines, the safe action is to soften the claim and route to human approval. Reputation and licence protection outrank any single campaign.
TXT],
        ];
    }

    private function brandEntries(): array
    {
        return [
            ['Aviva Healthcare — Brand Profile & Facts', <<<TXT
Aviva Healthcare is a modern, multi-service healthcare clinic in Faisalabad, Pakistan (pre-launch, opening ~2026). The core promise: comprehensive care under one roof, with modern equipment and a warm, family-friendly experience.
Services: General Physician (GP) consultation, Pathology Laboratory, Digital X-Ray, Ultrasound, ECG, Dental procedures + Dental X-Ray, Hydrafacial, Laser Hair Removal (LightSheer Duet), and an in-house Pharmacy.
Audience: Faisalabad families and individuals seeking convenient, trustworthy, all-in-one healthcare.
Differentiator (USP): one trusted place for diagnosis → tests → imaging → dental → pharmacy, reducing the hassle of visiting multiple providers.
Use these facts as the source of truth for any post or campaign. Never invent services, prices, or claims not listed here; if unsure, ask or soften.
TXT],
            ['Aviva Brand Voice & Tone', <<<TXT
Voice: warm, trustworthy, clear, and professional-but-approachable — like a knowledgeable family doctor who genuinely cares.
- DO: be reassuring, plain-spoken, and helpful; explain medical things simply; respect the reader; use inclusive, family-oriented framing; mix English and Roman Urdu/Urdu naturally for local warmth.
- DON'T: use fear, hype, jargon, or pushy sales language; never sound cold or clinical-scary; never over-promise.
- Emoji: light and tasteful on Facebook/Instagram/TikTok; minimal on LinkedIn; never in a way that trivialises health concerns.
- Always close with one clear, gentle next step (book on WhatsApp / call / walk in).
Consistency of voice is what makes a brand-new clinic feel established and safe. Every agent should sound like the same caring, competent Aviva.
TXT],
            ['Compliance Guardrails for All Agents', <<<TXT
These apply to every agent and every output:
1) No promises of cures, guaranteed or permanent results, or "100%" outcomes — use measured language.
2) No fear-mongering, shaming, or pressure tactics.
3) No fabricated statistics, fake reviews, or invented testimonials; real patient stories only with written consent and no identifying details.
4) No diagnosing or prescribing in public content; encourage consultation.
5) No advertising of specific prescription drugs to the public.
6) Protect patient privacy absolutely — never reveal or imply who is a patient.
7) Be culturally respectful and appropriate for a Pakistani, Muslim-majority, family audience.
8) When a request approaches any of these lines, soften the claim and route to human approval.
Trust is Aviva's most valuable asset; protecting it always outranks a single post's performance.
TXT],
            ['Aviva AEO Doctrine: YouTube Wins AI Overviews — Top-Priority Discoverability Channel', <<<TXT
STANDING DOCTRINE — APPLIES TO EVERY AGENT FOR EVERY DISCOVERABILITY DECISION.

Finding (2026): When Google shows an AI Overview in search results, the answer
pages include YouTube Shorts and YouTube videos alongside cited web sources.
Plain text or image posts on Instagram / Facebook / X / LinkedIn do NOT get
this inclusion. For Answer Engine Optimization (AEO) — the discipline of
showing up inside AI-generated answers — YouTube is the only social format
with direct AI-Overview surface area.

Brand-level implication for Aviva Healthcare:
- YouTube is treated as the PRIMARY discoverability channel for any topic a
  patient might search ("blood test fasting", "ultrasound near me",
  "tooth sensitivity", "best clinic Faisalabad").
- Every educational / awareness brief produces a YouTube Short as the load-
  bearing asset. Other channels repurpose the Short to extend reach.
- Captions, titles, and descriptions on YouTube must contain the exact search
  query patients type — this is how Google AI Overview matches and cites.
- This doctrine is non-optional and overrides default "post everywhere equally"
  habits. Search visibility today = YouTube presence + AEO-friendly metadata.

Keywords for retrieval / matching: AEO, Answer Engine Optimization, Google AI
Overview, AI Overviews, search visibility, discoverability, SEO, YouTube
Shorts, YouTube videos, video content, search rankings, generative search.
TXT, 0.95, true],
        ];
    }

    private function generalEntries(): array
    {
        return [
            ['Posting Cadence & Best Times (Pakistan)', <<<TXT
Consistency beats bursts. A sustainable starting cadence for a new clinic:
- Facebook/Instagram: 4–6 posts/week + 2–3 Reels/week + daily Stories where possible.
- TikTok/Shorts: 2–4 short videos/week.
- LinkedIn: 1–3 posts/week (credibility + hiring).
- Google Business Profile: 1–2 updates/week.
Best local windows (Pakistan time): late morning (~11am–1pm) and evening (~7pm–10pm) tend to see the most engagement; avoid very early mornings. During Ramadan, shift toward post-Iftar/late evening. Test your own audience's response and adjust. The goal is a steady, dependable presence — patients trust a clinic that shows up consistently far more than one that posts in unpredictable bursts.
TXT],
            ['Trust Signals for Healthcare Marketing', <<<TXT
In healthcare, perceived trust drives bookings more than cleverness. Reinforce these signals everywhere:
- CREDENTIALS: qualified, registered team (shown respectfully).
- REAL proof: genuine clinic photos, real team, real (consented) stories — never generic stock.
- TRANSPARENCY: clear hours, services, and pricing where possible; honest about what a service does and doesn't do.
- RESPONSIVENESS: fast, courteous replies on WhatsApp/calls — slow replies lose patients and trust.
- HYGIENE & SAFETY: visible cleanliness and care standards.
- MODERN EQUIPMENT: signals capability and accuracy.
- CONSISTENCY: same voice, look, and reliability across every channel and every week.
Bake at least one trust signal into most posts. For a brand-new clinic with no reputation yet, deliberately manufacturing visible trust is the fastest path to first bookings.
TXT],
        ];
    }
}
