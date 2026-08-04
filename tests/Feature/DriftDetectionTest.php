<?php

namespace Tests\Feature;

use App\Agents\RunManifest;
use App\Governance\AutonomyLevel;
use App\Governance\ClientReadinessService;
use App\Governance\DriftDetector;
use App\Jobs\DetectQualityDrift;
use App\Models\AgentJob;
use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * "Add drift detection and automatic autonomy downgrade."
 */
class DriftDetectionTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private DriftDetector $detector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::factory()->create([
            'autonomy_level' => AutonomyLevel::GuardedAuto->value,
            'settings'       => ['onboarding_completed' => true],
        ]);
        User::factory()->create(['business_id' => $this->business->id]);

        $this->detector = app(DriftDetector::class);
        app(ClientReadinessService::class)->forget($this->business);
    }

    /** @param 'approved'|'rejected' $status */
    private function reviewedDrafts(int $count, string $status, Carbon $at): void
    {
        for ($i = 0; $i < $count; $i++) {
            $entry = ContentCalendar::create([
                'business_id'       => $this->business->id,
                'title'             => "Draft {$status} {$i} {$at->timestamp}",
                'platform'          => 'instagram',
                'content_type'      => 'post',
                'draft_content'     => 'Body copy.',
                'status'            => 'draft',
                'moderation_status' => 'pending',
            ]);

            $entry->forceFill(['moderation_status' => $status, 'updated_at' => $at])->saveQuietly();
        }
    }

    private function agentJobs(int $count, string $status, Carbon $at): void
    {
        for ($i = 0; $i < $count; $i++) {
            $job = AgentJob::create([
                'business_id' => $this->business->id,
                'agent_type'  => 'content',
                'agent_class' => \App\Agents\ContentAgent::class,
                'instruction' => "Job {$i}",
                'status'      => $status,
            ]);

            $job->forceFill(['created_at' => $at])->saveQuietly();
        }
    }

    // ── No drift ──────────────────────────────────────────────────

    public function test_a_stable_client_is_not_downgraded(): void
    {
        $this->reviewedDrafts(8, 'approved', Carbon::now()->subDays(2));
        $this->reviewedDrafts(8, 'approved', Carbon::now()->subDays(10));

        $result = $this->detector->evaluate($this->business);

        $this->assertFalse($result['drifted']);
        $this->assertSame(AutonomyLevel::GuardedAuto, $this->business->fresh()->autonomyLevel());
    }

    public function test_too_few_samples_is_not_treated_as_drift(): void
    {
        // Two rejections out of two looks catastrophic but is noise.
        $this->reviewedDrafts(2, 'rejected', Carbon::now()->subDays(2));
        $this->reviewedDrafts(2, 'approved', Carbon::now()->subDays(10));

        $result = $this->detector->evaluate($this->business);

        $this->assertFalse($result['drifted']);
        $this->assertSame(AutonomyLevel::GuardedAuto, $this->business->fresh()->autonomyLevel());
    }

    // ── Drift ─────────────────────────────────────────────────────

    public function test_a_jump_in_rejections_downgrades_autonomy(): void
    {
        // Baseline: 1 in 8 rejected. Recent: 7 in 8.
        $this->reviewedDrafts(7, 'approved', Carbon::now()->subDays(10));
        $this->reviewedDrafts(1, 'rejected', Carbon::now()->subDays(10));
        $this->reviewedDrafts(1, 'approved', Carbon::now()->subDays(2));
        $this->reviewedDrafts(7, 'rejected', Carbon::now()->subDays(2));

        $result = $this->detector->evaluate($this->business);

        $this->assertTrue($result['drifted']);
        $this->assertSame(AutonomyLevel::ApprovalRequired, $this->business->fresh()->autonomyLevel());
        $this->assertSame(AutonomyLevel::GuardedAuto->value, $result['changed']['from']);
    }

    public function test_a_high_agent_failure_rate_downgrades_autonomy(): void
    {
        $this->agentJobs(6, 'failed', Carbon::now()->subDays(2));
        $this->agentJobs(4, 'completed', Carbon::now()->subDays(2));

        $result = $this->detector->evaluate($this->business);

        $this->assertTrue($result['drifted']);
        $this->assertSame(AutonomyLevel::ApprovalRequired, $this->business->fresh()->autonomyLevel());
    }

    public function test_downgrade_is_recorded_as_a_system_event(): void
    {
        $this->agentJobs(8, 'failed', Carbon::now()->subDays(2));

        $this->detector->evaluate($this->business);

        $this->assertDatabaseHas('system_events', [
            'event_type' => 'governance.autonomy_downgraded',
            'severity'   => 'error',
        ]);
    }

    public function test_downgrade_never_goes_below_approval_required(): void
    {
        $this->business->forceFill(['autonomy_level' => AutonomyLevel::ApprovalRequired->value])->save();
        $this->agentJobs(8, 'failed', Carbon::now()->subDays(2));

        $result = $this->detector->evaluate($this->business->fresh());

        $this->assertTrue($result['drifted']);
        $this->assertSame([], $result['changed'], 'nothing left to revoke');
        $this->assertSame(AutonomyLevel::ApprovalRequired, $this->business->fresh()->autonomyLevel());
    }

    public function test_evaluate_can_report_without_applying(): void
    {
        $this->agentJobs(8, 'failed', Carbon::now()->subDays(2));

        $result = $this->detector->evaluate($this->business, apply: false);

        $this->assertTrue($result['drifted']);
        $this->assertSame(AutonomyLevel::GuardedAuto, $this->business->fresh()->autonomyLevel());
    }

    // ── Manifest change explains, never accuses ───────────────────

    public function test_a_model_change_is_reported_but_is_not_itself_drift(): void
    {
        $old = AgentJob::create([
            'business_id' => $this->business->id,
            'agent_type'  => 'content',
            'agent_class' => \App\Agents\ContentAgent::class,
            'instruction' => 'Old',
            'status'      => 'completed',
        ]);
        $old->forceFill([
            'created_at'   => Carbon::now()->subDays(10),
            'run_manifest' => ['model' => ['name' => 'claude-sonnet-4-6'], 'prompt' => ['system_sha256' => 'a'], 'tools' => ['sha256' => 't'], 'schemas' => ['policy' => 'v1']],
        ])->saveQuietly();

        $new = AgentJob::create([
            'business_id' => $this->business->id,
            'agent_type'  => 'content',
            'agent_class' => \App\Agents\ContentAgent::class,
            'instruction' => 'New',
            'status'      => 'completed',
        ]);
        $new->forceFill([
            'created_at'   => Carbon::now()->subDays(2),
            'run_manifest' => ['model' => ['name' => 'claude-opus-4-8'], 'prompt' => ['system_sha256' => 'a'], 'tools' => ['sha256' => 't'], 'schemas' => ['policy' => 'v1']],
        ])->saveQuietly();

        $result = $this->detector->evaluate($this->business);

        $manifest = collect($result['signals'])->firstWhere('signal', 'run_manifest_change');

        $this->assertNotNull($manifest);
        $this->assertFalse($manifest['drifted'], 'a new model is a change, not a fault');
        $this->assertStringContainsString('model', $manifest['detail']);
        $this->assertFalse($result['drifted']);
    }

    // ── Job ───────────────────────────────────────────────────────

    public function test_job_only_checks_clients_running_unattended(): void
    {
        $supervised = Business::factory()->create(['autonomy_level' => AutonomyLevel::ApprovalRequired->value]);
        User::factory()->create(['business_id' => $supervised->id]);

        // Failing badly, but a human is already in the loop.
        for ($i = 0; $i < 8; $i++) {
            AgentJob::create([
                'business_id' => $supervised->id,
                'agent_type'  => 'content',
                'agent_class' => \App\Agents\ContentAgent::class,
                'instruction' => "J{$i}",
                'status'      => 'failed',
            ]);
        }

        (new DetectQualityDrift)->handle($this->detector);

        $this->assertSame(AutonomyLevel::ApprovalRequired, $supervised->fresh()->autonomyLevel());
        $this->assertDatabaseMissing('system_events', ['event_type' => 'governance.autonomy_downgraded']);
    }

    // ── Run manifest ──────────────────────────────────────────────

    public function test_manifest_captures_what_the_run_used(): void
    {
        $job = AgentJob::create([
            'business_id' => $this->business->id,
            'agent_type'  => 'content',
            'agent_class' => \App\Agents\ContentAgent::class,
            'instruction' => 'Write',
            'status'      => 'pending',
        ]);

        $manifest = RunManifest::capture(
            job: $job, agentType: 'content', provider: 'anthropic',
            model: 'claude-sonnet-4-6', systemPrompt: 'You are helpful.',
            toolNames: ['generate_content', 'check_seo'], maxSteps: 15,
        );

        $this->assertSame('claude-sonnet-4-6', $manifest['model']['name']);
        $this->assertSame(hash('sha256', 'You are helpful.'), $manifest['prompt']['system_sha256']);
        $this->assertSame(2, $manifest['tools']['count']);
        $this->assertSame(\App\Governance\PolicyDecision::POLICY_VERSION, $manifest['schemas']['policy']);
    }

    public function test_tool_fingerprint_ignores_ordering(): void
    {
        $job = AgentJob::create([
            'business_id' => $this->business->id,
            'agent_type'  => 'content',
            'agent_class' => \App\Agents\ContentAgent::class,
            'instruction' => 'x',
            'status'      => 'pending',
        ]);

        $args = ['job' => $job, 'agentType' => 'content', 'provider' => 'anthropic', 'model' => 'm', 'systemPrompt' => 'p', 'maxSteps' => 15];

        $a = RunManifest::capture(...$args, toolNames: ['b', 'a']);
        $b = RunManifest::capture(...$args, toolNames: ['a', 'b']);

        $this->assertSame($a['tools']['sha256'], $b['tools']['sha256']);
    }
}
