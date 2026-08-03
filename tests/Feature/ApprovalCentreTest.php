<?php

namespace Tests\Feature;

use App\Governance\AutonomyLevel;
use App\Models\Business;
use App\Models\Campaign;
use App\Models\ContentCalendar;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApprovalCentreTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::factory()->create([
            'settings'       => ['onboarding_completed' => true],
            'autonomy_level' => AutonomyLevel::ApprovalRequired->value,
        ]);
        $this->user = User::factory()->create(['business_id' => $this->business->id]);
    }

    private function entry(array $attrs = []): ContentCalendar
    {
        return ContentCalendar::create(array_merge([
            'business_id'       => $this->business->id,
            'title'             => 'Routine post',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => 'We are open on Saturday mornings this month.',
            'status'            => 'draft',
            'moderation_status' => 'pending',
        ], $attrs));
    }

    public function test_page_renders(): void
    {
        $this->actingAs($this->user)->get('/dashboard/approvals')->assertSuccessful()->assertSee('Approvals');
    }

    public function test_queue_lists_pending_content_with_risk_and_reason(): void
    {
        $this->entry();

        $this->actingAs($this->user)
            ->getJson('/dashboard/api/approvals')
            ->assertSuccessful()
            ->assertJsonPath('items.0.type', 'content')
            ->assertJsonPath('items.0.risk', 'low')
            ->assertJsonPath('items.0.client', $this->business->name)
            ->assertJsonStructure(['items' => [['reason', 'risk_rank', 'expired', 'age_hours']], 'counts', 'expiry_hours']);
    }

    public function test_queue_includes_campaign_concepts_awaiting_review(): void
    {
        Campaign::create([
            'business_id' => $this->business->id,
            'name'        => 'Spring push',
            'type'        => 'social',
            'status'      => 'review',
            'concept'     => ['objective' => 'Book 20 consultations', 'channels' => ['instagram']],
        ]);

        $body = $this->actingAs($this->user)->getJson('/dashboard/api/approvals')->assertSuccessful()->json();

        $this->assertContains('campaign', array_column($body['items'], 'type'));
    }

    public function test_queue_is_sorted_highest_risk_first(): void
    {
        $this->entry(['title' => 'Routine']);
        $this->entry(['title' => 'Claim', 'draft_content' => 'Clinically proven to cure back pain.']);

        $items = $this->actingAs($this->user)->getJson('/dashboard/api/approvals')->json('items');

        $this->assertSame('Claim', $items[0]['title']);
        $this->assertSame('high', $items[0]['risk']);
    }

    public function test_queue_does_not_leak_another_clients_items(): void
    {
        $other = Business::factory()->create();
        ContentCalendar::create([
            'business_id'       => $other->id,
            'title'             => 'OTHER-CLIENT-ITEM',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => 'Not yours',
            'status'            => 'draft',
            'moderation_status' => 'pending',
        ]);

        $body = $this->actingAs($this->user)->getJson('/dashboard/api/approvals')->getContent();

        $this->assertStringNotContainsString('OTHER-CLIENT-ITEM', $body);
    }

    // ── Bulk approval ─────────────────────────────────────────────

    public function test_bulk_approve_accepts_low_risk_content(): void
    {
        $a = $this->entry(['title' => 'A']);
        $b = $this->entry(['title' => 'B']);

        $this->actingAs($this->user)
            ->postJson('/dashboard/api/approvals/bulk-approve', ['ids' => [$a->id, $b->id]])
            ->assertSuccessful()
            ->assertJsonPath('approved', 2);

        $this->assertSame('approved', $a->fresh()->moderation_status);
        $this->assertSame('scheduled', $a->fresh()->status);
    }

    public function test_bulk_approve_refuses_high_risk_items(): void
    {
        $risky = $this->entry([
            'title'         => 'Regulated',
            'draft_content' => 'Guaranteed to cure your condition.',
        ]);

        $response = $this->actingAs($this->user)
            ->postJson('/dashboard/api/approvals/bulk-approve', ['ids' => [$risky->id]])
            ->assertSuccessful();

        $this->assertSame(0, $response->json('approved'));
        $this->assertCount(1, $response->json('refused'));
        $this->assertSame('pending', $risky->fresh()->moderation_status);
    }

    public function test_bulk_approve_records_who_approved(): void
    {
        $entry = $this->entry();

        $this->actingAs($this->user)
            ->postJson('/dashboard/api/approvals/bulk-approve', ['ids' => [$entry->id]])
            ->assertSuccessful();

        $this->assertSame($this->user->email, $entry->fresh()->metadata['approved_by']['user']);
        $this->assertDatabaseHas('system_events', ['event_type' => 'approval.bulk']);
    }

    public function test_bulk_approve_cannot_touch_another_clients_item(): void
    {
        $other = Business::factory()->create();
        $foreign = ContentCalendar::create([
            'business_id'       => $other->id,
            'title'             => 'Theirs',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => 'Not yours',
            'status'            => 'draft',
            'moderation_status' => 'pending',
        ]);

        $this->actingAs($this->user)
            ->postJson('/dashboard/api/approvals/bulk-approve', ['ids' => [$foreign->id]])
            ->assertSuccessful()
            ->assertJsonPath('approved', 0);

        $this->assertSame('pending', $foreign->fresh()->moderation_status);
    }

    // ── Expiry ────────────────────────────────────────────────────

    public function test_expired_items_are_flagged(): void
    {
        $old = $this->entry(['title' => 'Stale']);
        $old->forceFill(['created_at' => now()->subDays(5)])->saveQuietly();

        $items = $this->actingAs($this->user)->getJson('/dashboard/api/approvals')->json('items');

        $this->assertTrue($items[0]['expired']);
    }

    public function test_bulk_approve_refuses_expired_items(): void
    {
        // Regression: "select all bulk-eligible" happily approved a 5-day-old
        // "this week only" promo, which is precisely what expiry is for.
        $stale = $this->entry(['title' => 'Stale promo', 'draft_content' => 'Half price — this week only!']);
        $stale->forceFill(['created_at' => now()->subDays(5)])->saveQuietly();

        $response = $this->actingAs($this->user)
            ->postJson('/dashboard/api/approvals/bulk-approve', ['ids' => [$stale->id]])
            ->assertSuccessful();

        $this->assertSame(0, $response->json('approved'));
        $this->assertStringContainsString('Expired', $response->json('refused.0.reason'));
        $this->assertSame('pending', $stale->fresh()->moderation_status);
    }

    public function test_dismiss_expired_returns_items_to_draft_not_published(): void
    {
        $old = $this->entry(['title' => 'Stale']);
        $old->forceFill(['created_at' => now()->subDays(5)])->saveQuietly();

        $this->actingAs($this->user)
            ->postJson('/dashboard/api/approvals/dismiss-expired')
            ->assertSuccessful()
            ->assertJsonPath('dismissed', 1);

        $fresh = $old->fresh();
        $this->assertSame('rejected', $fresh->moderation_status);
        $this->assertSame('draft', $fresh->status);
    }

    public function test_dismiss_expired_leaves_fresh_items_alone(): void
    {
        $fresh = $this->entry();

        $this->actingAs($this->user)
            ->postJson('/dashboard/api/approvals/dismiss-expired')
            ->assertSuccessful()
            ->assertJsonPath('dismissed', 0);

        $this->assertSame('pending', $fresh->fresh()->moderation_status);
    }
}
