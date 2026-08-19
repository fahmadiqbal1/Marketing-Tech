<?php

namespace Tests\Feature;

use App\Artifacts\ArtifactKind;
use App\Artifacts\ArtifactWriter;
use App\Models\AgentJob;
use App\Models\Artifact;
use App\Models\Business;
use App\Models\User;
use App\Workflows\ExecutionEnvelope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Every production output type has a required schema" and the audit's weakest
 * wire: agent conclusions must become typed, queryable artifacts rather than
 * job-result strings.
 */
class ArtifactProtocolTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private ArtifactWriter $writer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::factory()->create();
        User::factory()->create(['business_id' => $this->business->id]);
        $this->writer = app(ArtifactWriter::class);
    }

    private function envelope(): ExecutionEnvelope
    {
        return new ExecutionEnvelope(businessId: $this->business->id);
    }

    // ── Contract enforcement ──────────────────────────────────────

    public function test_writes_a_typed_artifact_with_tenant_and_schema_version(): void
    {
        $artifact = $this->writer->write(
            kind:     ArtifactKind::Observation,
            payload:  ['metric' => 'reach', 'value' => 1200, 'measured_at' => now()->toIso8601String()],
            envelope: $this->envelope(),
            name:     'Weekly reach',
        );

        $this->assertSame($this->business->id, $artifact->business_id);
        $this->assertSame(ArtifactKind::Observation, $artifact->artifactKind());
        $this->assertSame(ArtifactWriter::SCHEMA_VERSION, $artifact->schema_version);
        $this->assertSame(1200, $artifact->payload['value']);
    }

    public function test_a_payload_missing_a_required_key_is_refused(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('missing required payload key(s): measured_at');

        $this->writer->write(
            kind:     ArtifactKind::Observation,
            payload:  ['metric' => 'reach', 'value' => 1200],
            envelope: $this->envelope(),
            name:     'Incomplete observation',
        );
    }

    public function test_an_empty_required_value_counts_as_missing(): void
    {
        $this->expectException(\DomainException::class);

        $this->writer->write(
            kind:     ArtifactKind::Draft,
            payload:  ['body' => '', 'channel' => 'instagram'],
            envelope: $this->envelope(),
            name:     'Empty draft',
        );
    }

    /** @dataProvider kindProvider */
    public function test_every_kind_declares_a_contract(ArtifactKind $kind): void
    {
        $this->assertNotEmpty($kind->requiredKeys(), "{$kind->value} must declare required keys");
    }

    public static function kindProvider(): array
    {
        return collect(ArtifactKind::cases())
            ->mapWithKeys(fn (ArtifactKind $k) => [$k->value => [$k]])
            ->all();
    }

    // ── Agent conclusions ─────────────────────────────────────────

    public function test_agent_conclusion_becomes_a_queryable_artifact(): void
    {
        $job = AgentJob::create([
            'business_id'       => $this->business->id,
            'agent_type'        => 'growth',
            'agent_class'       => \App\Agents\GrowthAgent::class,
            'instruction'       => 'Diagnose the drop in enquiries',
            'short_description' => 'Diagnose enquiry drop',
            'status'            => 'completed',
            'steps_taken'       => 4,
            'total_tokens'      => 1800,
        ]);

        $artifact = $this->writer->recordAgentConclusion($job, 'Enquiries fell because the booking link 404d.');

        $this->assertNotNull($artifact);
        $this->assertSame($job->id, $artifact->agent_job_id);
        $this->assertSame($this->business->id, $artifact->business_id);
        $this->assertTrue($artifact->is_final);
        $this->assertSame('growth', $artifact->payload['agent_type']);
        $this->assertStringContainsString('booking link', $artifact->content);

        // The point of the exercise: it is findable by kind + tenant.
        $this->assertTrue(
            Artifact::where('business_id', $this->business->id)
                ->ofKind(ArtifactKind::Conclusion)
                ->exists()
        );
    }

    public function test_recording_a_conclusion_never_throws(): void
    {
        // A job with no tenant would fail the write; the agent run already
        // succeeded, so bookkeeping must degrade rather than blow up. Built
        // unsaved (never persisted) rather than via AgentJob::create() —
        // agent_jobs.business_id is NOT NULL at the DB level (Gate 1, G1-5),
        // so a real insert with no tenant can no longer happen; this
        // exercises ArtifactWriter's own defensive handling of an in-memory
        // job that happens to carry no business_id, not a DB write path.
        $job = new AgentJob([
            'agent_type'  => 'knowledge',
            'agent_class' => \App\Agents\KnowledgeAgent::class,
            'instruction' => 'Summarise',
            'status'      => 'completed',
        ]);
        $job->forceFill(['id' => (string) \Illuminate\Support\Str::uuid()]);

        $result = $this->writer->recordAgentConclusion($job, '');

        $this->assertNull($result, 'an unwritable conclusion returns null instead of throwing');
    }

    public function test_artifacts_are_tenant_isolated_by_query(): void
    {
        $other = Business::factory()->create();

        $this->writer->write(
            kind:     ArtifactKind::Lesson,
            payload:  ['lesson' => 'Mine'],
            envelope: $this->envelope(),
            name:     'Mine',
        );

        $this->writer->write(
            kind:     ArtifactKind::Lesson,
            payload:  ['lesson' => 'Theirs'],
            envelope: new ExecutionEnvelope(businessId: $other->id),
            name:     'Theirs',
        );

        $mine = Artifact::where('business_id', $this->business->id)->ofKind(ArtifactKind::Lesson)->get();

        $this->assertCount(1, $mine);
        $this->assertSame('Mine', $mine->first()->payload['lesson']);
    }

    public function test_envelope_is_recorded_on_the_artifact_for_traceability(): void
    {
        // artifacts.workflow_id carries a real FK to workflows.
        $workflow = \App\Models\Workflow::create([
            'business_id'   => $this->business->id,
            'name'          => 'Launch',
            'type'          => 'marketing',
            'status'        => \App\Models\Workflow::STATUS_INTAKE,
            'input_payload' => ['instruction' => 'Ship the launch campaign'],
        ]);

        $artifact = $this->writer->write(
            kind:     ArtifactKind::Lesson,
            payload:  ['lesson' => 'Always claim before publishing.'],
            envelope: new ExecutionEnvelope(
                businessId: $this->business->id,
                workflowId: $workflow->id,
                goal:       'Ship the launch campaign',
            ),
            name:     'Idempotency lesson',
        );

        $this->assertSame($this->business->id, $artifact->metadata['envelope']['business_id']);
        $this->assertSame('Ship the launch campaign', $artifact->metadata['envelope']['goal']);
    }
}
