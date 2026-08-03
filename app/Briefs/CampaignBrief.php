<?php

namespace App\Briefs;

use App\Models\Campaign;
use Illuminate\Contracts\Support\Arrayable;

/**
 * The canonical campaign brief — one typed strategic contract that campaign,
 * agents, calendar, policy and reporting all consume.
 *
 * The audit's finding: "The current planner returns generic task JSON.
 * Campaign, workflow, content, experiment and agent-job records are linked in
 * places, but there is no single typed brief that all modules consume. This is
 * why modules can work individually while the overall strategic intent becomes
 * diluted between prompts and records."
 *
 * Sections map 1:1 to the audit's list: identity, objective + measurable
 * target, audience + insight, offer/promise/proof/constraints, channel plan and
 * funnel stage, deliverables + creative hypothesis, commercials (budget, dates,
 * owner, approval policy, stop conditions), and the measurement plan.
 *
 * Stored on `campaigns.brief_data`. The legacy `campaigns.concept` blob is now a
 * DERIVED projection of this (see toConcept()) so the two cannot diverge, and
 * fromCampaign() adapts pre-brief campaigns that only have a concept.
 */
final class CampaignBrief implements Arrayable
{
    /** Bump when the shape changes meaning; stored on every brief. */
    public const SCHEMA_VERSION = '2026-08-03.1';

    public const OBJECTIVES = ['awareness', 'leads', 'sales', 'retention'];
    public const FUNNEL_STAGES = ['top', 'middle', 'bottom'];

    /** content_calendar.platform is a real Postgres enum — nothing else can be inserted. */
    public const PLATFORMS = ['tiktok', 'instagram', 'facebook', 'twitter', 'linkedin'];

    public function __construct(
        public readonly array $identity,
        public readonly array $objective,
        public readonly array $audience,
        public readonly array $offer,
        public readonly array $plan,
        public readonly array $deliverables,
        public readonly array $commercials,
        public readonly array $measurement,
        public readonly ?string $rationale = null,
        public readonly array $revisions = [],
        public readonly string $schemaVersion = self::SCHEMA_VERSION,
    ) {}

    // ── Construction ──────────────────────────────────────────────

    public static function fromArray(array $d): self
    {
        return new self(
            identity:      (array) ($d['identity'] ?? []),
            objective:     (array) ($d['objective'] ?? []),
            audience:      (array) ($d['audience'] ?? []),
            offer:         (array) ($d['offer'] ?? []),
            plan:          (array) ($d['plan'] ?? []),
            deliverables:  (array) ($d['deliverables'] ?? []),
            commercials:   (array) ($d['commercials'] ?? []),
            measurement:   (array) ($d['measurement'] ?? []),
            rationale:     $d['rationale'] ?? null,
            revisions:     (array) ($d['revisions'] ?? []),
            schemaVersion: (string) ($d['schema_version'] ?? self::SCHEMA_VERSION),
        );
    }

    /**
     * Read the brief for a campaign, adapting a legacy concept-only campaign.
     * Returns null when there is nothing to build one from.
     */
    public static function fromCampaign(Campaign $campaign): ?self
    {
        if (! empty($campaign->brief_data)) {
            return self::fromArray($campaign->brief_data);
        }

        $concept = (array) ($campaign->concept ?? []);

        return empty($concept['objective']) ? null : self::fromLegacyConcept($campaign, $concept);
    }

    /**
     * Adapter for campaigns generated before the typed brief existed. Lossy by
     * definition — the old concept never captured offer, budget, stop
     * conditions or a measurement plan — so those sections come back empty
     * rather than invented, and isComplete() will say so.
     */
    public static function fromLegacyConcept(Campaign $campaign, array $concept): self
    {
        $deliverables = collect($concept['sample_posts'] ?? [])
            ->map(fn ($p) => [
                'platform'     => $p['platform'] ?? null,
                'content_type' => ($p['platform'] ?? null) === 'tiktok' ? 'reel' : 'post',
                'count'        => 1,
                'draft'        => $p['content'] ?? '',
                'hashtags'     => array_values((array) ($p['hashtags'] ?? [])),
            ])
            ->filter(fn ($d) => in_array($d['platform'], self::PLATFORMS, true))
            ->values()
            ->all();

        return new self(
            identity: [
                'campaign_id' => $campaign->id,
                'business_id' => $campaign->business_id,
                'name'        => $campaign->name,
            ],
            objective: [
                'type'      => null,
                'statement' => $concept['objective'] ?? null,
                'target'    => null,
            ],
            audience: [
                'description' => $concept['audience'] ?? null,
                'insight'     => null,
            ],
            offer: [],
            plan: [
                'channels'     => array_values((array) ($concept['channels'] ?? [])),
                'funnel_stage' => null,
                'key_messages' => array_values((array) ($concept['key_messages'] ?? [])),
            ],
            deliverables: [
                'items'               => $deliverables,
                'creative_hypothesis' => null,
            ],
            commercials: [
                'schedule_note' => $concept['schedule_suggestion'] ?? null,
            ],
            measurement: [
                'primary_metric' => $concept['kpi'] ?? null,
            ],
            rationale: $concept['rationale'] ?? null,
            revisions: (array) ($concept['revisions'] ?? []),
            // Marked as legacy so consumers can tell an adapted brief from a real one.
            schemaVersion: 'legacy-concept',
        );
    }

    /** Attach identity from the campaign it belongs to. */
    public function withIdentity(Campaign $campaign): self
    {
        return self::fromArray(array_replace($this->toArray(), [
            'identity' => [
                'campaign_id' => $campaign->id,
                'business_id' => $campaign->business_id,
                'name'        => $campaign->name,
            ],
        ]));
    }

    public function withRevisions(array $revisions): self
    {
        return self::fromArray(array_replace($this->toArray(), ['revisions' => $revisions]));
    }

    // ── Validation ────────────────────────────────────────────────

    /**
     * Fields that must be present for the brief to drive real work.
     * @return list<string> human-readable gaps; empty means complete
     */
    public function gaps(): array
    {
        $gaps = [];

        if (empty($this->objective['statement'])) {
            $gaps[] = 'objective statement';
        }

        if (! in_array($this->objective['type'] ?? null, self::OBJECTIVES, true)) {
            $gaps[] = 'objective type (' . implode('/', self::OBJECTIVES) . ')';
        }

        if (empty($this->objective['target'])) {
            $gaps[] = 'measurable target';
        }

        if (empty($this->audience['description'])) {
            $gaps[] = 'audience';
        }

        if (empty($this->plan['channels'])) {
            $gaps[] = 'channel plan';
        }

        if (empty($this->deliverables['items'])) {
            $gaps[] = 'content deliverables';
        }

        if (empty($this->measurement['primary_metric'])) {
            $gaps[] = 'primary metric';
        }

        if (empty($this->measurement['source_of_truth'])) {
            $gaps[] = 'source of truth for the metric';
        }

        if (empty($this->commercials['stop_conditions'])) {
            $gaps[] = 'stop conditions';
        }

        return $gaps;
    }

    public function isComplete(): bool
    {
        return $this->gaps() === [];
    }

    public function isLegacy(): bool
    {
        return $this->schemaVersion === 'legacy-concept';
    }

    // ── Consumption ───────────────────────────────────────────────

    /**
     * Deliverables that can actually become calendar entries — platform must be
     * in the DB enum and there must be copy to publish.
     *
     * @return list<array{platform: string, content_type: string, draft: string, hashtags: list<string>}>
     */
    public function publishableDeliverables(): array
    {
        return collect($this->deliverables['items'] ?? [])
            ->filter(fn ($d) => in_array($d['platform'] ?? null, self::PLATFORMS, true)
                && trim((string) ($d['draft'] ?? '')) !== '')
            ->map(fn ($d) => [
                'platform'     => $d['platform'],
                'content_type' => in_array($d['content_type'] ?? '', ['reel', 'story', 'post', 'thread', 'carousel', 'live', 'ad'], true)
                    ? $d['content_type']
                    : ($d['platform'] === 'tiktok' ? 'reel' : 'post'),
                'draft'        => trim((string) $d['draft']),
                'hashtags'     => array_values(array_filter((array) ($d['hashtags'] ?? []))),
            ])
            ->values()
            ->all();
    }

    public function budgetUsd(): ?float
    {
        $budget = $this->commercials['budget_usd'] ?? null;

        return is_numeric($budget) ? (float) $budget : null;
    }

    /**
     * Risk signals for AutonomyPolicy. A brief that commits money or makes a
     * proof claim should not be auto-approved just because the copy reads calmly.
     */
    public function policyContext(): array
    {
        return array_filter([
            'risk'         => null,
            'spend'        => $this->budgetUsd(),
            'item_count'   => count($this->deliverables['items'] ?? []),
            'new_offer'    => ! empty($this->offer['promise']),
            'new_audience' => ! empty($this->audience['insight']),
            'text'         => trim(implode(' ', array_filter([
                $this->objective['statement'] ?? null,
                $this->offer['promise'] ?? null,
                implode(' ', (array) ($this->offer['proof'] ?? [])),
                implode(' ', (array) ($this->plan['key_messages'] ?? [])),
            ]))) ?: null,
        ], fn ($v) => $v !== null && $v !== false && $v !== '');
    }

    // ── Serialisation ─────────────────────────────────────────────

    public function toArray(): array
    {
        return [
            'schema_version' => $this->schemaVersion,
            'identity'       => $this->identity,
            'objective'      => $this->objective,
            'audience'       => $this->audience,
            'offer'          => $this->offer,
            'plan'           => $this->plan,
            'deliverables'   => $this->deliverables,
            'commercials'    => $this->commercials,
            'measurement'    => $this->measurement,
            'rationale'      => $this->rationale,
            'revisions'      => $this->revisions,
        ];
    }

    /**
     * The legacy `concept` shape, derived from this brief.
     *
     * Kept so the existing campaign-detail UI and the accept flow keep working
     * unchanged, but DERIVED rather than separately authored — one source of
     * truth, no drift.
     */
    public function toConcept(): array
    {
        return array_filter([
            'objective'           => $this->objective['statement'] ?? null,
            'kpi'                 => $this->measurement['primary_metric'] ?? null,
            'audience'            => $this->audience['description'] ?? null,
            'channels'            => array_values((array) ($this->plan['channels'] ?? [])),
            'key_messages'        => array_values((array) ($this->plan['key_messages'] ?? [])),
            'sample_posts'        => collect($this->publishableDeliverables())
                ->map(fn ($d) => [
                    'platform' => $d['platform'],
                    'content'  => $d['draft'],
                    'hashtags' => $d['hashtags'],
                ])->all(),
            'schedule_suggestion' => $this->commercials['schedule_note'] ?? null,
            'rationale'           => $this->rationale,
            'revisions'           => $this->revisions,
        ], fn ($v) => $v !== null && $v !== []);
    }

    // ── AI structured-output schema ───────────────────────────────

    /**
     * JSON schema for the model that authors a brief. Deliberately mirrors the
     * value object so a valid response deserialises without massaging.
     */
    public static function jsonSchema(): array
    {
        $stringArray = ['type' => 'array', 'items' => ['type' => 'string']];

        return [
            'name'   => 'campaign_brief',
            'schema' => [
                'type'       => 'object',
                'properties' => [
                    'objective' => [
                        'type'       => 'object',
                        'properties' => [
                            'type'      => ['type' => 'string', 'enum' => self::OBJECTIVES],
                            'statement' => ['type' => 'string'],
                            'target'    => ['type' => 'string', 'description' => 'One concrete, countable target, e.g. "40 booked consultations by 30 September".'],
                        ],
                        'required'             => ['type', 'statement', 'target'],
                        'additionalProperties' => false,
                    ],
                    'audience' => [
                        'type'       => 'object',
                        'properties' => [
                            'description' => ['type' => 'string'],
                            'insight'     => ['type' => 'string', 'description' => 'The non-obvious thing we know about them that shapes the creative.'],
                        ],
                        'required'             => ['description', 'insight'],
                        'additionalProperties' => false,
                    ],
                    'offer' => [
                        'type'       => 'object',
                        'properties' => [
                            'promise'     => ['type' => 'string'],
                            'proof'       => $stringArray + ['description' => 'Only evidence present in the business context. Empty if there is none.'],
                            'constraints' => $stringArray + ['description' => 'Things the campaign must not claim or do.'],
                        ],
                        'required'             => ['promise', 'proof', 'constraints'],
                        'additionalProperties' => false,
                    ],
                    'plan' => [
                        'type'       => 'object',
                        'properties' => [
                            'channels'     => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => self::PLATFORMS]],
                            'funnel_stage' => ['type' => 'string', 'enum' => self::FUNNEL_STAGES],
                            'key_messages' => $stringArray,
                        ],
                        'required'             => ['channels', 'funnel_stage', 'key_messages'],
                        'additionalProperties' => false,
                    ],
                    'deliverables' => [
                        'type'       => 'object',
                        'properties' => [
                            'items' => [
                                'type'  => 'array',
                                'items' => [
                                    'type'       => 'object',
                                    'properties' => [
                                        'platform' => ['type' => 'string', 'enum' => self::PLATFORMS],
                                        'draft'    => ['type' => 'string', 'description' => 'Publish-ready copy, hook first, exactly one CTA.'],
                                        'hashtags' => $stringArray + ['description' => 'Tag text only, no leading "#".'],
                                    ],
                                    'required'             => ['platform', 'draft', 'hashtags'],
                                    'additionalProperties' => false,
                                ],
                            ],
                            'creative_hypothesis' => ['type' => 'string', 'description' => 'What we believe will make this work, stated so it can be proved wrong.'],
                        ],
                        'required'             => ['items', 'creative_hypothesis'],
                        'additionalProperties' => false,
                    ],
                    'commercials' => [
                        'type'       => 'object',
                        'properties' => [
                            'schedule_note'   => ['type' => 'string'],
                            'stop_conditions' => $stringArray + ['description' => 'Concrete kill rules, e.g. "stop if CPL exceeds $40 after 200 clicks".'],
                        ],
                        'required'             => ['schedule_note', 'stop_conditions'],
                        'additionalProperties' => false,
                    ],
                    'measurement' => [
                        'type'       => 'object',
                        'properties' => [
                            'primary_metric'    => ['type' => 'string'],
                            'guardrail_metrics' => $stringArray,
                            'source_of_truth'   => ['type' => 'string', 'description' => 'Where the number is read from, e.g. "Instagram Insights" or "clinic booking system".'],
                            'check_in'          => ['type' => 'string'],
                        ],
                        'required'             => ['primary_metric', 'guardrail_metrics', 'source_of_truth', 'check_in'],
                        'additionalProperties' => false,
                    ],
                    'rationale' => ['type' => 'string'],
                ],
                'required' => ['objective', 'audience', 'offer', 'plan', 'deliverables', 'commercials', 'measurement', 'rationale'],
                'additionalProperties' => false,
            ],
        ];
    }
}
