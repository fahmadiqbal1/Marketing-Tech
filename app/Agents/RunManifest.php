<?php

namespace App\Agents;

use App\Briefs\CampaignBrief;
use App\Governance\PolicyDecision;
use App\Models\AgentJob;

/**
 * What this run actually ran with.
 *
 * The audit asked to "version prompts, models, tools, policies, context
 * snapshots, and schemas on every run", because without it a quality regression
 * is untraceable: the same instruction returns worse output next month and
 * nothing records that the model tier, the prompt or the policy moved
 * underneath it.
 *
 * Prompts are stored as a hash plus length, not verbatim — the point is to
 * detect that the prompt CHANGED, and system prompts carry client business
 * context that does not need duplicating on every job row.
 */
final class RunManifest
{
    public const MANIFEST_VERSION = '2026-08-03.1';

    public static function capture(
        AgentJob $job,
        string   $agentType,
        string   $provider,
        string   $model,
        string   $systemPrompt,
        array    $toolNames,
        int      $maxSteps,
    ): array {
        return [
            'manifest_version' => self::MANIFEST_VERSION,
            'captured_at'      => now()->toIso8601String(),

            'agent' => [
                'type'      => $agentType,
                'class'     => $job->agent_class,
                'max_steps' => $maxSteps,
            ],

            'model' => [
                'provider' => $provider,
                'name'     => $model,
            ],

            // Hash, not the text: detects change without duplicating tenant
            // context on every row.
            'prompt' => [
                'system_sha256' => hash('sha256', $systemPrompt),
                'system_length' => mb_strlen($systemPrompt),
            ],

            'tools' => [
                'names' => array_values($toolNames),
                'count' => count($toolNames),
                // Order-independent: a reordering is not a change.
                'sha256' => hash('sha256', implode('|', collect($toolNames)->sort()->values()->all())),
            ],

            'schemas' => [
                'campaign_brief' => CampaignBrief::SCHEMA_VERSION,
                'policy'         => PolicyDecision::POLICY_VERSION,
                'artifact'       => \App\Artifacts\ArtifactWriter::SCHEMA_VERSION,
            ],

            'context' => [
                // Filled by BaseAgent once retrieval has run.
                'sources' => [],
            ],
        ];
    }

    /** Record what the context assembler actually returned for this run. */
    public static function withContext(array $manifest, int $documentCount, array $categories): array
    {
        $manifest['context'] = [
            'document_count' => $documentCount,
            'categories'     => array_values($categories),
        ];

        return $manifest;
    }

    /**
     * Fields whose change plausibly explains an output-quality change.
     * Used by drift detection to say WHAT moved, not just that something did.
     */
    public static function fingerprint(array $manifest): array
    {
        return [
            'model'  => data_get($manifest, 'model.name'),
            'prompt' => data_get($manifest, 'prompt.system_sha256'),
            'tools'  => data_get($manifest, 'tools.sha256'),
            'policy' => data_get($manifest, 'schemas.policy'),
        ];
    }
}
