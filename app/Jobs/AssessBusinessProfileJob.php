<?php

namespace App\Jobs;

use App\Models\Business;
use App\Models\BusinessProfile;
use App\Models\BusinessQuestion;
use App\Services\AI\AiTierService;
use App\Services\AiCostTrackerService;
use App\Services\BusinessProfileService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Asks Claude to:
 *  1. Synthesise newly-arrived raw answers into structured dimension JSON
 *  2. Score 0-100 confidence per dimension
 *  3. Generate the next high-priority questions for under-confident dimensions
 *
 * Dispatched:
 *   - Daily for every active business (Console\Kernel scheduler)
 *   - Immediately after each BusinessProfileService::applyAnswer() so the next
 *     question fires within ~30s (matches owner's preferred onboarding cadence)
 *
 * Stops generating questions once overall_confidence >= 90. Below that it
 * keeps the open-question queue topped up so the Telegram nudger always has
 * something to ask.
 */
class AssessBusinessProfileJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 2;
    public int $timeout = 90;

    public function __construct(public readonly string $businessId)
    {
        $this->onQueue('agents');
    }

    public function handle(
        BusinessProfileService $profileSvc,
        AiTierService          $ai,
        AiCostTrackerService   $costs,
    ): void {
        $business = Business::find($this->businessId);
        if (! $business || ! $business->is_active) {
            return;
        }

        // Cost gate — Opus call ~$0.04 per assessment, capped per tenant.
        if ($costs->canSpend($business, 0.05) === 'capped') {
            Log::info('[AssessBusinessProfile] skipped — AI cap reached', ['business' => $business->slug]);
            return;
        }

        $profile = $profileSvc->for($business);

        // Build a single payload for Claude with: current profile + open
        // questions + recently-answered (so it can synthesise raw answers into
        // structured fields).
        $currentProfileJson = json_encode([
            'identity'            => $profile->identity,
            'services'            => $profile->services,
            'team'                => $profile->team,
            'brand_voice'         => $profile->brand_voice,
            'visual_identity'     => $profile->visual_identity,
            'target_audience'     => $profile->target_audience,
            'location_hours'      => $profile->location_hours,
            'competitors'         => $profile->competitors,
            'compliance'          => $profile->compliance,
            'content_inspiration' => $profile->content_inspiration,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        $openQuestionsList = BusinessQuestion::open()
            ->where('business_id', $business->id)
            ->orderByDesc('priority')
            ->limit(20)
            ->get(['dimension', 'question'])
            ->map(fn ($q) => "- ({$q->dimension}) {$q->question}")
            ->implode("\n");

        // Answered Q&A history — so the assessor does NOT regenerate questions
        // about topics already covered (the core cause of the "asks the same
        // thing again" loop). Includes the answer so it can judge sufficiency.
        $answeredList = BusinessQuestion::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->whereNotNull('answered_at')
            ->latest('answered_at')
            ->limit(40)
            ->get(['dimension', 'question', 'answer'])
            ->map(fn ($q) => "- ({$q->dimension}) Q: {$q->question}\n    A: " . Str::limit((string) $q->answer, 160))
            ->implode("\n");
        if ($answeredList === '') {
            $answeredList = '(none yet)';
        }

        $systemPrompt = <<<SYS
You are the Business Awareness assessor for a marketing automation platform.

Your job has THREE parts. Return them all in the structured tool call.

1. SYNTHESISE — Look at any `_raw_answers` array inside each dimension. Merge the
   answers into clean structured fields for that dimension. Then delete the
   `_raw_answers` array from your output (it's been processed). For dimensions
   with no raw answers, just return the dimension's existing structure unchanged.

2. SCORE — Give each of the 10 dimensions a 0-100 confidence score representing
   how well the dimension is filled. Empty/null = 0. Few fields = 20-40.
   Rich, specific, owner-confirmed = 80-100. Be honest — don't inflate.
   IMPORTANT: if a dimension contains a `_media` array, the owner HAS ALREADY
   provided that media (logo, equipment photo, etc). Treat it as supplied —
   score the dimension accordingly and NEVER generate a question asking for
   media that already exists in `_media`. Keep the `_media` array intact in
   your synthesised output; do not delete it.

3. ASK — Generate up to 8 new questions for the LOWEST-confidence dimensions.
   Each question must be:
     - Short, conversational (the owner answers via Telegram on their phone)
     - Specific (not "tell me about your brand" — ask "what 3 phrases would
       customers use to describe how you make them feel?")
     - Avoid duplicating any question in the existing open list
     - NEVER ask about a topic that appears in the ALREADY ANSWERED list with a
       real answer — not even reworded. This is the #1 rule: no repeats.
     - Include `why_we_ask` — a one-liner the owner sees explaining why the
       question matters (e.g. "We need this so our IG captions name the
       service correctly instead of using generic phrases.")
     - priority 1-100, higher = more urgent (services/brand_voice/compliance
       usually highest)
     - confidence_gain_estimate 5-30, your estimate of how many points
       confidence will jump once this is answered

Dimensions are: identity, services, team, brand_voice, visual_identity,
target_audience, location_hours, competitors, compliance, content_inspiration.
SYS;

        $userPrompt = <<<USR
Business name: {$business->name}
Business slug: {$business->slug}

Current profile JSON:
{$currentProfileJson}

Currently-open questions (do NOT regenerate any of these):
{$openQuestionsList}

ALREADY ANSWERED — do NOT ask about any of these topics again, even reworded.
If an answer looks like a clarifying question, an empty string, or junk
(e.g. "which one first?"), IGNORE it as unanswered and you MAY re-ask that
ONE topic clearly — but never duplicate a topic that has a real answer:
{$answeredList}

Assess and return: synthesised profile, confidence per dimension, new questions.
USR;

        $startedAt = microtime(true);

        try {
            // 'standard' tier — assessment is reasoning/scoring, not public copy.
            // Cheaper than the creative tier; flip via config/ai_tiers.php.
            $resp = $ai->forBusiness($business->id)->chat(
                tier:         'standard',
                messages:     [['role' => 'user', 'content' => $userPrompt]],
                systemPrompt: $systemPrompt,
                maxTokens:    4000,
                temperature:  null,
                jsonSchema:   $this->responseSchema(),
            );
        } catch (\Throwable $e) {
            Log::warning('[AssessBusinessProfile] Claude call failed', [
                'business' => $business->slug,
                'error'    => $e->getMessage(),
            ]);
            return;
        }

        // ── GUARD: a malformed/empty LLM response must NOT wipe the profile.
        // If scores are missing or all-zero while we already have data, bail
        // and keep what we have (this is what zeroed confidence to 0% before).
        $scores = (array) ($resp['confidence_by_dimension'] ?? []);
        $hasRealScores = false;
        foreach ($scores as $v) { if ((int) $v > 0) { $hasRealScores = true; break; } }
        $alreadyHadConfidence = ($profile->overall_confidence ?? 0) > 0;
        if (! $hasRealScores && $alreadyHadConfidence) {
            Log::warning('[AssessBusinessProfile] empty/zero scores returned — preserving existing confidence', [
                'business' => $business->slug,
            ]);
            return;
        }

        // ── 1. Persist synthesised dimension data (only non-empty dims) ──
        $synth = $resp['synthesised_profile'] ?? [];
        foreach (array_keys(BusinessProfile::DIMENSION_WEIGHTS) as $dim) {
            // Never overwrite existing data with empty synthesis.
            if (array_key_exists($dim, $synth) && ! empty($synth[$dim])) {
                $profile->{$dim} = $synth[$dim];
            }
        }

        // ── 2. Persist confidence scores ─────────────────────────────────
        $cleanScores = [];
        foreach (array_keys(BusinessProfile::DIMENSION_WEIGHTS) as $dim) {
            $cleanScores[$dim] = max(0, min(100, (int) ($scores[$dim] ?? 0)));
        }
        $profile->confidence_by_dimension = $cleanScores;
        $profile->last_assessed_at        = now();
        $profile->assessment_metadata     = [
            'model'    => $ai->modelFor('standard'),
            'took_ms'  => (int) ((microtime(true) - $startedAt) * 1000),
            'run_at'   => now()->toIso8601String(),
        ];
        $profile->save();
        $newOverall = $profile->recomputeOverallConfidence();

        // ── 3. Insert new questions (skip if confidence >= 90 OR queue is full) ──
        // Cap the open queue so repeated assessments don't pile up hundreds of
        // questions. We only top up to TARGET_OPEN_QUESTIONS; the owner works
        // the queue down by answering, and the next assessment refills it.
        $TARGET_OPEN_QUESTIONS = 12;
        $newQuestionsCount = 0;
        $openCount = BusinessQuestion::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->whereNull('answered_at')
            ->count();

        if ($newOverall < 90 && $openCount < $TARGET_OPEN_QUESTIONS) {
            $slotsLeft    = $TARGET_OPEN_QUESTIONS - $openCount;
            $newQuestions = array_slice($resp['new_questions'] ?? [], 0, $slotsLeft);
            foreach ($newQuestions as $q) {
                if (empty($q['question']) || empty($q['dimension'])) {
                    continue;
                }
                if (! in_array($q['dimension'], array_keys(BusinessProfile::DIMENSION_WEIGHTS), true)) {
                    continue;
                }
                // Dedupe against existing open questions (case-insensitive)
                $exists = BusinessQuestion::withoutGlobalScopes()
                    ->where('business_id', $business->id)
                    ->whereNull('answered_at')
                    ->whereRaw('LOWER(question) = ?', [mb_strtolower(trim($q['question']))])
                    ->exists();
                if ($exists) {
                    continue;
                }
                BusinessQuestion::create([
                    'id'                       => (string) Str::uuid(),
                    'business_id'              => $business->id,
                    'dimension'                => $q['dimension'],
                    'question'                 => trim($q['question']),
                    'why_we_ask'               => $q['why_we_ask'] ?? null,
                    'priority'                 => max(1, min(100, (int) ($q['priority'] ?? 50))),
                    'confidence_gain_estimate' => max(1, min(50, (int) ($q['confidence_gain_estimate'] ?? 10))),
                    'source'                   => 'auto_generated',
                ]);
                $newQuestionsCount++;
            }
        }

        Log::info('[AssessBusinessProfile] done', [
            'business'              => $business->slug,
            'overall_confidence'    => $newOverall,
            'new_questions_created' => $newQuestionsCount,
            'took_ms'               => $profile->assessment_metadata['took_ms'],
        ]);

        // ── 4. If onboarding still active, push the next question to TG ──
        // Only if we have a Telegram bot configured for this business.
        if ($newOverall < 90) {
            \App\Jobs\AskNextBusinessQuestionJob::dispatch($business->id);
        }
    }

    private function responseSchema(): array
    {
        $dimensionsObj = [
            'type'                 => 'object',
            'additionalProperties' => false,
            'properties'           => array_fill_keys(
                array_keys(BusinessProfile::DIMENSION_WEIGHTS),
                ['type' => ['object', 'array', 'null']]
            ),
            'required'             => array_keys(BusinessProfile::DIMENSION_WEIGHTS),
        ];

        $scoresObj = [
            'type'                 => 'object',
            'additionalProperties' => false,
            'properties'           => array_fill_keys(
                array_keys(BusinessProfile::DIMENSION_WEIGHTS),
                ['type' => 'integer', 'minimum' => 0, 'maximum' => 100]
            ),
            'required'             => array_keys(BusinessProfile::DIMENSION_WEIGHTS),
        ];

        return [
            'name'   => 'business_profile_assessment',
            'schema' => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'properties'           => [
                    'synthesised_profile'     => $dimensionsObj,
                    'confidence_by_dimension' => $scoresObj,
                    'new_questions'           => [
                        'type'  => 'array',
                        'items' => [
                            'type'                 => 'object',
                            'additionalProperties' => false,
                            'properties'           => [
                                'dimension'                => ['type' => 'string', 'enum' => array_keys(BusinessProfile::DIMENSION_WEIGHTS)],
                                'question'                 => ['type' => 'string'],
                                'why_we_ask'               => ['type' => 'string'],
                                'priority'                 => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                                'confidence_gain_estimate' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                            ],
                            'required'             => ['dimension', 'question', 'why_we_ask', 'priority', 'confidence_gain_estimate'],
                        ],
                    ],
                ],
                'required' => ['synthesised_profile', 'confidence_by_dimension', 'new_questions'],
            ],
        ];
    }
}
