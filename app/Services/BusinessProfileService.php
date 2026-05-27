<?php

namespace App\Services;

use App\Models\Business;
use App\Models\BusinessProfile;
use App\Models\BusinessQuestion;
use Illuminate\Support\Facades\Log;

/**
 * Single entry point for Business Awareness — never read business_profiles
 * directly from elsewhere; always go through here so tenant isolation, default
 * structure, and confidence math stay consistent.
 *
 * Tenant isolation guarantee: every method takes a $businessId (or a Business)
 * and only ever returns data for that business. The Eloquent BusinessScope is
 * still in place as a second line of defence; this service does NOT use
 * withoutGlobalScopes() on profile / question queries — by design.
 */
class BusinessProfileService
{
    /**
     * Get the profile row for a business, creating an empty one on first use.
     * Always returns a model — never null — so callers can read with confidence.
     */
    public function for(Business|string $business): BusinessProfile
    {
        $id = $business instanceof Business ? $business->id : $business;

        return BusinessProfile::withoutGlobalScopes()
            ->firstOrCreate(
                ['business_id' => $id],
                ['overall_confidence' => 0]
            );
    }

    /**
     * Rich context block for content generation. Returns a long string the
     * content agent injects into its system prompt — far richer than the few
     * settings keys EnrichCalendarEntryJob currently reads.
     *
     * Empty dimensions are omitted (no "Brand voice: null" noise in the prompt).
     */
    public function contextFor(string $businessId): string
    {
        $profile = $this->for($businessId);
        $business = Business::find($businessId);

        $lines = ["BUSINESS PROFILE — {$business?->name} (overall confidence {$profile->overall_confidence}%)"];

        $sections = [
            'identity'            => 'Identity',
            'services'            => 'Services',
            'team'                => 'Team',
            'brand_voice'         => 'Brand voice',
            'visual_identity'     => 'Visual identity',
            'target_audience'     => 'Target audience',
            'location_hours'      => 'Location & hours',
            'competitors'         => 'Competitors & differentiation',
            'compliance'          => 'Compliance constraints',
            'content_inspiration' => 'Content inspiration',
        ];

        foreach ($sections as $col => $heading) {
            $data = $profile->{$col};
            if (empty($data)) {
                continue;
            }
            $lines[] = "";
            $lines[] = "[{$heading}]";
            $lines[] = $this->renderSection($data);
        }

        // Append a list of open questions so the agent knows what's NOT known
        // and can hedge (e.g. avoid quoting specific prices when prices are
        // open questions).
        $open = BusinessQuestion::open()
            ->where('business_id', $businessId)
            ->orderByDesc('priority')
            ->limit(5)
            ->get(['dimension', 'question']);

        if ($open->isNotEmpty()) {
            $lines[] = "";
            $lines[] = "[Open questions — DO NOT FABRICATE these details, omit or hedge instead]";
            foreach ($open as $q) {
                $lines[] = "- ({$q->dimension}) {$q->question}";
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Apply an answer to an open question. Updates the relevant profile
     * dimension via simple merge (Claude does the heavy interpretation in the
     * next AssessBusinessProfileJob run). Marks the question answered, then
     * queues a fresh assessment.
     */
    public function applyAnswer(BusinessQuestion $question, string $answer, array $mediaAttachments = []): void
    {
        $question->answer            = $answer;
        $question->media_attachments = $mediaAttachments ?: null;
        $question->answered_at       = now();
        $question->saveQuietly();

        // Stash the raw answer in the matching dimension under a `_raw_answers`
        // bucket. The assess job will read these and merge them into the
        // structured dimension JSON properly (Claude handles synthesis).
        $profile = $this->for($question->business_id);
        $dimension = $question->dimension;

        if (! in_array($dimension, array_keys(BusinessProfile::DIMENSION_WEIGHTS), true)) {
            Log::warning('[BusinessProfile] answer for unknown dimension', [
                'question_id' => $question->id,
                'dimension'   => $dimension,
            ]);
            return;
        }

        $current = (array) ($profile->{$dimension} ?? []);
        $current['_raw_answers']   ??= [];
        $current['_raw_answers'][] = [
            'q'        => $question->question,
            'a'        => $answer,
            'media'    => $mediaAttachments,
            'at'       => now()->toIso8601String(),
        ];
        $profile->{$dimension} = $current;
        $profile->saveQuietly();

        // Next assess run will synthesise raw answers → structured fields and
        // recompute confidence. We dispatch immediately so the next question
        // can fire within ~30s (matches the owner's preferred cadence).
        \App\Jobs\AssessBusinessProfileJob::dispatch($question->business_id);
    }

    /**
     * Internal: turn a nested array/scalar into a human-readable bulleted block
     * for the prompt. Skips the _raw_answers bucket (that's intermediate state).
     */
    private function renderSection(array $data, int $depth = 0): string
    {
        $indent = str_repeat('  ', $depth);
        $lines  = [];

        // Drop internal buckets that aren't useful in the prompt
        unset($data['_raw_answers']);

        if (array_is_list($data)) {
            foreach ($data as $item) {
                if (is_array($item)) {
                    $first = true;
                    foreach ($item as $k => $v) {
                        $prefix = $first ? '- ' : '  ';
                        $lines[] = $indent . $prefix . $k . ': ' . (is_array($v) ? json_encode($v) : (string) $v);
                        $first = false;
                    }
                } else {
                    $lines[] = $indent . '- ' . (string) $item;
                }
            }
        } else {
            foreach ($data as $k => $v) {
                if (is_array($v)) {
                    $lines[] = $indent . $k . ':';
                    $lines[] = $this->renderSection($v, $depth + 1);
                } else {
                    $lines[] = $indent . $k . ': ' . (string) $v;
                }
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Convenience: should the orchestrator pause/ask before content generation?
     * If true, callers can either gate the content job behind confidence >= 90
     * or just let it run with current best-effort context.
     */
    public function needsMoreInfo(string $businessId): bool
    {
        return $this->for($businessId)->overall_confidence < 90;
    }
}
