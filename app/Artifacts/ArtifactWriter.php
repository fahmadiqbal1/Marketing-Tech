<?php

namespace App\Artifacts;

use App\Models\Artifact;
use App\Workflows\ExecutionEnvelope;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The single way to record a typed artifact.
 *
 * Validates the payload against the kind's contract and stamps tenant identity
 * from the ExecutionEnvelope, so an artifact can never be written without a
 * client or with a body that downstream consumers cannot read.
 */
class ArtifactWriter
{
    public const SCHEMA_VERSION = '2026-08-03.1';

    /**
     * @throws \DomainException when the payload does not satisfy the kind
     */
    public function write(
        ArtifactKind      $kind,
        array             $payload,
        ExecutionEnvelope $envelope,
        string            $name,
        ?string           $content = null,
        array             $metadata = [],
        bool              $isFinal = false,
        ?string           $parentArtifactId = null,
        ?string           $agentJobId = null,
    ): Artifact {
        $this->assertPayload($kind, $payload);

        return Artifact::create([
            'id'                 => (string) Str::uuid(),
            'business_id'        => $envelope->businessId,
            'workflow_id'        => $envelope->workflowId,
            'agent_job_id'       => $agentJobId,
            'parent_artifact_id' => $parentArtifactId,
            'kind'               => $kind->value,
            'type'               => $kind->value, // legacy free-text column kept in sync
            'name'               => Str::limit($name, 250, ''),
            'content'            => $content,
            'payload'            => $payload,
            'schema_version'     => self::SCHEMA_VERSION,
            'metadata'           => $metadata + ['envelope' => $envelope->toArray()],
            'is_final'           => $isFinal,
        ]);
    }

    /**
     * Record an agent job's final answer as a typed artifact.
     *
     * This is the wire the audit called weakest: "useful marketing, growth,
     * knowledge or hiring conclusions can remain job-result strings rather than
     * typed, queryable artifacts." Every completed agent run now leaves one.
     */
    public function recordAgentConclusion(
        \App\Models\AgentJob $job,
        string               $result,
        ArtifactKind         $kind = ArtifactKind::Conclusion,
        array                $extraPayload = [],
    ): ?Artifact {
        try {
            $envelope = ExecutionEnvelope::fromAgentJob($job);

            $payload = $extraPayload + [
                'summary'    => Str::limit($result, 2000),
                'agent_type' => $job->agent_type,
                'instruction'=> Str::limit((string) $job->instruction, 500),
            ];

            return $this->write(
                kind:       $kind,
                payload:    $payload,
                envelope:   $envelope,
                name:       $job->short_description ?: Str::limit((string) $job->instruction, 80),
                content:    $result,
                metadata:   ['steps' => $job->steps_taken, 'tokens' => $job->total_tokens],
                isFinal:    true,
                agentJobId: $job->id,
            );
        } catch (\Throwable $e) {
            // Never fail a completed agent run because bookkeeping failed.
            Log::warning('ArtifactWriter: could not record agent conclusion', [
                'agent_job_id' => $job->id,
                'error'        => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function assertPayload(ArtifactKind $kind, array $payload): void
    {
        $missing = array_values(array_filter(
            $kind->requiredKeys(),
            fn (string $key) => ! array_key_exists($key, $payload)
                || $payload[$key] === null
                || $payload[$key] === ''
                || $payload[$key] === [],
        ));

        if ($missing !== []) {
            throw new \DomainException(sprintf(
                'Artifact of kind "%s" is missing required payload key(s): %s. '
                . 'Typed handoffs must satisfy their contract — see App\Artifacts\ArtifactKind.',
                $kind->value,
                implode(', ', $missing),
            ));
        }
    }
}
