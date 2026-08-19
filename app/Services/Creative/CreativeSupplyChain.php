<?php

namespace App\Services\Creative;

use App\Artifacts\ArtifactKind;
use App\Artifacts\ArtifactWriter;
use App\Models\ContentCalendar;
use App\Models\SystemEvent;
use App\Workflows\ExecutionEnvelope;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * "Creative supply chain: turns one approved idea into governed platform-native
 * variants, tracks lineage, and learns at component level."
 *
 * Three properties that make this a supply chain rather than a copy-paste loop:
 *
 *  1. GOVERNED — each variant is a fresh policy decision, not an inherited
 *     approval. Approving a post for Instagram is not approval to publish it to
 *     LinkedIn, and a variant that escalates risk (a longer claim, a new
 *     platform's audience) must be able to land back in the approval queue.
 *
 *  2. LINEAGE — every variant records the idea it came from, both on the
 *     calendar entry and as a parented Artifact, so "where did this come from
 *     and what else came from it" is answerable.
 *
 *  3. COMPONENT-LEVEL — variants carry the component tags (hook type, format,
 *     length bucket) that PatternDistiller groups by, so learning attaches to
 *     the reusable pieces rather than to whole posts.
 *
 * Platform-native rewriting is NOT done here. Variants are created flagged for
 * enrichment and the existing EnrichCalendarEntryJob does the real adaptation —
 * reusing the pipeline that already handles brand voice, compliance and the
 * self-critique pass, rather than a second, weaker copy of it.
 */
class CreativeSupplyChain
{
    /** content_calendar.platform is a DB enum — nothing else can be inserted. */
    private const PLATFORMS = ['tiktok', 'instagram', 'facebook', 'twitter', 'linkedin'];

    /** Platform/content-type combinations the calendar rejects. */
    private const INVALID_TYPES = [
        'instagram' => ['thread'],
        'twitter'   => ['reel', 'story', 'carousel'],
        'linkedin'  => ['reel', 'story'],
        'facebook'  => ['thread'],
    ];

    public function __construct(
        private readonly ArtifactWriter $artifacts,
        private readonly \App\Services\Content\CalendarApprovalService $calendarApproval,
    ) {}

    /**
     * Fan one approved idea out into platform-native variants.
     *
     * @param  list<string> $platforms
     * @return array{created: list<string>, skipped: list<array>}
     */
    public function fanOut(ContentCalendar $source, array $platforms): array
    {
        $created = [];
        $skipped = [];

        $components = $this->components($source);
        $lineageId  = $source->metadata['lineage_id'] ?? (string) Str::uuid();

        // Stamp the source as the root of this lineage so the family is
        // discoverable from either end.
        if (! isset($source->metadata['lineage_id'])) {
            $source->update(['metadata' => array_merge($source->metadata ?? [], [
                'lineage_id'   => $lineageId,
                'lineage_role' => 'source',
            ])]);
        }

        foreach (array_unique($platforms) as $platform) {
            if (! in_array($platform, self::PLATFORMS, true)) {
                $skipped[] = ['platform' => $platform, 'reason' => 'Platform is not supported by the content calendar.'];
                continue;
            }

            if ($platform === $source->platform) {
                $skipped[] = ['platform' => $platform, 'reason' => 'Same platform as the source idea.'];
                continue;
            }

            if ($this->alreadyDerived($lineageId, $platform)) {
                $skipped[] = ['platform' => $platform, 'reason' => 'A variant for this platform already exists in this lineage.'];
                continue;
            }

            try {
                $created[] = $this->createVariant($source, $platform, $lineageId, $components)->id;
            } catch (\Throwable $e) {
                Log::error('CreativeSupplyChain: variant failed', [
                    'source_id' => $source->id,
                    'platform'  => $platform,
                    'error'     => $e->getMessage(),
                ]);
                $skipped[] = ['platform' => $platform, 'reason' => $e->getMessage()];
            }
        }

        if ($created !== []) {
            SystemEvent::emit(
                type:       'creative.fanned_out',
                message:    sprintf(
                    '"%s" fanned out into %d platform variant(s), each awaiting its own approval.',
                    $source->title,
                    count($created),
                ),
                severity:   'info',
                source:     'creative',
                entityId:   $source->id,
                entityType: 'ContentCalendar',
                payload:    ['lineage_id' => $lineageId, 'created' => $created, 'skipped' => $skipped],
            );
        }

        return ['created' => $created, 'skipped' => $skipped, 'lineage_id' => $lineageId];
    }

    /** Everything derived from the same original idea. */
    public function lineage(string $lineageId): \Illuminate\Support\Collection
    {
        return ContentCalendar::where('metadata->lineage_id', $lineageId)
            ->orderBy('created_at')
            ->get();
    }

    // ── Internals ─────────────────────────────────────────────────

    private function createVariant(ContentCalendar $source, string $platform, string $lineageId, array $components): ContentCalendar
    {
        $contentType = $this->contentTypeFor($platform);

        $variant = new ContentCalendar([
            'business_id'   => $source->business_id,
            'title'         => Str::limit($source->title . ' — ' . ucfirst($platform), 120, ''),
            'platform'      => $platform,
            'content_type'  => $contentType,
            'status'        => 'draft',
            // Seeded from the source; EnrichCalendarEntryJob does the real
            // platform-native rewrite through the existing brand-voice and
            // compliance pipeline.
            'draft_content' => $source->draft_content,
            'hashtags'      => $this->hashtagsFor($platform, (array) ($source->hashtags ?? [])),
            'campaign_id'   => $source->campaign_id,
            'metadata'      => [
                'source'             => 'creative_supply_chain',
                'lineage_id'         => $lineageId,
                'lineage_role'       => 'variant',
                'derived_from'       => $source->id,
                'components'         => $components,
                'pending_enrichment' => true,
            ],
        ]);

        // A variant is a NEW policy decision. Inheriting the source's approval
        // would mean one operator click silently authorised publishing to
        // audiences they never saw. applyInitialModeration() is the one
        // place that decides whether approved/auto_approved also becomes
        // schedulable — see CalendarApprovalService.
        $this->calendarApproval->applyInitialModeration($variant, [
            'text'         => $source->draft_content,
            'platform'     => $platform,
            'new_creative' => true,
        ]);
        $variant->save();

        // Lineage as a first-class artifact, parented to the idea it came from.
        $this->artifacts->write(
            kind:     ArtifactKind::Draft,
            payload:  [
                'body'         => $source->draft_content,
                'channel'      => $platform,
                'derived_from' => $source->id,
                'components'   => $components,
            ],
            envelope: new ExecutionEnvelope(
                businessId: $source->business_id,
                campaignId: $source->campaign_id,
                goal:       "Adapt \"{$source->title}\" for {$platform}",
            ),
            name:     $variant->title,
            metadata: ['lineage_id' => $lineageId, 'calendar_entry_id' => $variant->id],
        );

        return $variant;
    }

    private function alreadyDerived(string $lineageId, string $platform): bool
    {
        return ContentCalendar::where('metadata->lineage_id', $lineageId)
            ->where('platform', $platform)
            ->exists();
    }

    /**
     * The reusable pieces PatternDistiller groups by. Tagging them on the
     * variant is what lets learning attach to a hook or a format rather than to
     * one particular post.
     */
    private function components(ContentCalendar $source): array
    {
        $body = trim((string) $source->draft_content);
        $meta = $source->metadata ?? [];

        return array_filter([
            'hook_type' => $meta['components']['hook_type'] ?? $this->hookType($body),
            'format'    => $meta['components']['format'] ?? $source->content_type,
            'length'    => mb_strlen($body),
        ], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Cheap structural read of the opening line. Deliberately not an AI call —
     * this runs on every variant and a wrong label is cheaper than a slow one.
     */
    private function hookType(string $body): ?string
    {
        $firstLine = trim(Str::before($body, "\n"));

        if ($firstLine === '') {
            return null;
        }

        // Order matters. A question mark wins outright — "Why do clinics run
        // late?" is a question hook, not an explainer. An interrogative opener
        // WITHOUT a question mark ("How we cut waits to three days") is the
        // explainer form, which behaves differently and is worth learning apart.
        return match (true) {
            str_contains($firstLine, '?')                                      => 'question',
            (bool) preg_match('/^\d|\b\d+%|\b\d+ (days?|weeks?)/i', $firstLine) => 'number',
            (bool) preg_match('/^(how|why|what|when|where)\b/i', $firstLine)    => 'explainer',
            default                                                            => 'statement',
        };
    }

    private function contentTypeFor(string $platform): string
    {
        $preferred = $platform === 'tiktok' ? 'reel' : 'post';

        return in_array($preferred, self::INVALID_TYPES[$platform] ?? [], true) ? 'post' : $preferred;
    }

    /**
     * Per-platform hashtag conventions (see app/Agents/CLAUDE.md).
     * @param list<string> $tags
     */
    private function hashtagsFor(string $platform, array $tags): array
    {
        $limit = match ($platform) {
            'twitter'   => 3,
            'tiktok'    => 5,
            'linkedin'  => 5,
            'instagram' => 10,
            'facebook'  => 12,
            default     => 5,
        };

        return array_values(array_slice(array_filter($tags), 0, $limit));
    }
}
