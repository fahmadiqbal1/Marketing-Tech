<?php

namespace Tests\Feature;

use App\Governance\AutonomyLevel;
use App\Governance\AutonomyPromoter;
use App\Governance\ClientReadinessService;
use App\Governance\DecisionJournal;
use App\Models\AgentJob;
use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\DecisionRecord;
use App\Models\Scopes\BusinessScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Earned autonomy — the promotion counterpart to DriftDetector's revocation.
 */
class AutonomyPromotionTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private AutonomyPromoter $promoter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = $this->makePublishReady(Business::factory()->create([
            'autonomy_level' => AutonomyLevel::ApprovalRequired->value,
            'settings'       => ['onboarding_completed' => true, 'objectives' => ['x'], 'max_ai_usd_per_month' => 50],
        ]));

        \App\Models\SocialAccount::create([
            'business_id'        => $this->business->id,
            'platform'           => 'instagram',
            'handle'             => 'promo-' . $this->business->id,
            'access_token'       => 'tok',
            'is_connected'       => true,
            'connection_healthy' => true,
        ]);

        app(ClientReadinessService::class)->forget($this->business);
        $this->promoter = app(AutonomyPromoter::class);
    }

    private function reviewed(int $count, string $status): void
    {
        for ($i = 0; $i < $count; $i++) {
            $entry = ContentCalendar::create([
                'business_id'       => $this->business->id,
                'title'             => "Item {$status} {$i}",
                'platform'          => 'instagram',
                'content_type'      => 'post',
                'draft_content'     => 'Body.',
                'status'            => 'draft',
                'moderation_status' => 'pending',
            ]);
            $entry->forceFill(['moderation_status' => $status, 'updated_at' => now()->subDays(3)])->saveQuietly();
        }
    }

    public function test_a_reliable_client_becomes_eligible(): void
    {
        $this->reviewed(20, 'approved');

        $assessment = $this->promoter->assess($this->business->fresh());

        $this->assertTrue($assessment['eligible'], implode(' | ', $assessment['blockers']));
        $this->assertSame(AutonomyLevel::GuardedAuto->value, $assessment['to']);
    }

    public function test_too_little_history_is_not_reliability(): void
    {
        $this->reviewed(4, 'approved');

        $assessment = $this->promoter->assess($this->business->fresh());

        $this->assertFalse($assessment['eligible']);
        $this->assertStringContainsString('Enough reviewed work', implode(' ', $assessment['blockers']));
    }

    public function test_frequent_rejections_block_promotion(): void
    {
        $this->reviewed(14, 'approved');
        $this->reviewed(6, 'rejected');

        $this->assertFalse($this->promoter->assess($this->business->fresh())['eligible']);
    }

    public function test_agent_failures_block_promotion(): void
    {
        $this->reviewed(20, 'approved');

        for ($i = 0; $i < 5; $i++) {
            AgentJob::create([
                'business_id' => $this->business->id,
                'agent_type'  => 'content',
                'agent_class' => \App\Agents\ContentAgent::class,
                'instruction' => "J{$i}",
                'status'      => $i < 2 ? 'failed' : 'completed',
            ]);
        }

        $this->assertFalse($this->promoter->assess($this->business->fresh())['eligible']);
    }

    public function test_a_recent_automatic_downgrade_blocks_promotion(): void
    {
        $this->reviewed(20, 'approved');

        app(DecisionJournal::class)->recordAutonomyChange(
            business:  $this->business,
            from:      AutonomyLevel::GuardedAuto,
            to:        AutonomyLevel::ApprovalRequired,
            decidedBy: DecisionRecord::BY_SYSTEM,
            rationale: 'drift',
        );

        // Time alone must not restore autonomy after a drift downgrade.
        $this->assertFalse($this->promoter->assess($this->business->fresh())['eligible']);
    }

    public function test_readiness_ceiling_blocks_promotion(): void
    {
        $bare = Business::factory()->create(['autonomy_level' => AutonomyLevel::ApprovalRequired->value]);
        app(ClientReadinessService::class)->forget($bare);

        $this->assertFalse($this->promoter->assess($bare)['eligible']);
    }

    public function test_promotion_is_applied_and_journalled(): void
    {
        $this->reviewed(20, 'approved');

        $result = $this->promoter->promote($this->business->fresh(), 'ops@agency.test');

        $this->assertTrue($result['promoted']);
        $this->assertSame(AutonomyLevel::GuardedAuto, $this->business->fresh()->autonomyLevel());
        $this->assertDatabaseHas('system_events', ['event_type' => 'governance.autonomy_promoted']);

        $record = DecisionRecord::withoutGlobalScope(BusinessScope::class)
            ->forSubject(DecisionRecord::SUBJECT_AUTONOMY, $this->business->id)->firstOrFail();
        $this->assertSame('ops@agency.test', $record->decided_by_ref);
    }

    public function test_an_ineligible_client_is_refused(): void
    {
        $result = $this->promoter->promote($this->business, 'ops@agency.test');

        $this->assertFalse($result['promoted']);
        $this->assertSame(AutonomyLevel::ApprovalRequired, $this->business->fresh()->autonomyLevel());
    }

    public function test_guarded_auto_is_the_ceiling(): void
    {
        $this->business->forceFill(['autonomy_level' => AutonomyLevel::GuardedAuto->value])->save();

        $assessment = $this->promoter->assess($this->business->fresh());

        $this->assertNull($assessment['to']);
        $this->assertFalse($assessment['eligible']);
    }
}
