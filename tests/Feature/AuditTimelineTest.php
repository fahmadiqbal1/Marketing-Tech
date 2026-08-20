<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\DecisionRecord;
use App\Models\SystemEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Gate 6, G6-5: DecisionJournal (decision_journal table) was write-only —
 * nothing ever queried it back out, so an operator had no way to see what
 * autonomous decisions had actually been made. GET /dashboard/api/audit-timeline
 * merges it with SystemEvent into one chronological feed.
 *
 * Also the regression test for a real tenant-isolation bug found while
 * building this: SystemEvent/AiRequest/ContentItem had no BusinessScope at
 * all, so the dashboard's "recent events"/System Events/Content/AI-cost
 * widgets were showing every tenant's data to any logged-in business user.
 */
class AuditTimelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_merges_system_events_and_decisions_into_one_sorted_feed(): void
    {
        $business = Business::factory()->create();
        $user     = User::factory()->create(['business_id' => $business->id]);

        SystemEvent::create([
            'event_type'  => 'social.published',
            'message'     => 'Older event',
            'severity'    => 'info',
            'business_id' => $business->id,
            'occurred_at' => now()->subHour(),
        ]);

        DecisionRecord::create([
            'business_id'  => $business->id,
            'subject_type' => DecisionRecord::SUBJECT_CONTENT,
            'goal'         => 'Approve draft',
            'decision'     => 'Approved',
            'decided_by'   => DecisionRecord::BY_OPERATOR,
            'occurred_at'  => now(),
        ]);

        $response = $this->actingAs($user)->getJson('/dashboard/api/audit-timeline');

        $response->assertSuccessful();
        $kinds = collect($response->json('data'))->pluck('kind');
        $this->assertTrue($kinds->contains('event'));
        $this->assertTrue($kinds->contains('decision'));
        // Most recent first — the decision was created after the event.
        $this->assertSame('decision', $response->json('data.0.kind'));
    }

    public function test_a_second_tenants_events_and_decisions_never_leak_into_the_first_tenants_timeline(): void
    {
        $businessA = Business::factory()->create();
        $userA     = User::factory()->create(['business_id' => $businessA->id]);
        $businessB = Business::factory()->create();

        SystemEvent::emit(
            type:       'social.published',
            message:    'Belongs to business A',
            businessId: $businessA->id,
        );
        SystemEvent::emit(
            type:       'social.published',
            message:    'Belongs to business B — must never appear for A',
            businessId: $businessB->id,
        );
        DecisionRecord::create([
            'business_id'  => $businessB->id,
            'subject_type' => DecisionRecord::SUBJECT_AUTONOMY,
            'goal'         => 'Belongs to business B',
            'decision'     => 'Approved',
            'decided_by'   => DecisionRecord::BY_OPERATOR,
            'occurred_at'  => now(),
        ]);

        $response = $this->actingAs($userA)->getJson('/dashboard/api/audit-timeline');

        $response->assertSuccessful();
        $summaries = collect($response->json('data'))->pluck('summary')->merge(
            collect($response->json('data'))->pluck('title')
        );
        $this->assertFalse($summaries->contains(fn ($s) => str_contains((string) $s, 'business B')));
    }

    public function test_kind_filter_returns_only_decisions(): void
    {
        $business = Business::factory()->create();
        $user     = User::factory()->create(['business_id' => $business->id]);

        SystemEvent::emit(type: 'social.published', message: 'An event', businessId: $business->id);
        DecisionRecord::create([
            'business_id'  => $business->id,
            'subject_type' => DecisionRecord::SUBJECT_CONTENT,
            'goal'         => 'A decision',
            'decision'     => 'Approved',
            'decided_by'   => DecisionRecord::BY_AGENT,
            'occurred_at'  => now(),
        ]);

        $response = $this->actingAs($user)->getJson('/dashboard/api/audit-timeline?kind=decision');

        $response->assertSuccessful();
        $kinds = collect($response->json('data'))->pluck('kind')->unique();
        $this->assertSame(['decision'], $kinds->values()->all());
    }

    public function test_severity_filter_narrows_to_matching_events_only(): void
    {
        $business = Business::factory()->create();
        $user     = User::factory()->create(['business_id' => $business->id]);

        SystemEvent::emit(type: 'x.info', message: 'info event', severity: 'info', businessId: $business->id);
        SystemEvent::emit(type: 'x.error', message: 'error event', severity: 'error', businessId: $business->id);
        DecisionRecord::create([
            'business_id'  => $business->id,
            'subject_type' => DecisionRecord::SUBJECT_CONTENT,
            'goal'         => 'A decision',
            'decision'     => 'Approved',
            'decided_by'   => DecisionRecord::BY_AGENT,
            'occurred_at'  => now(),
        ]);

        $response = $this->actingAs($user)->getJson('/dashboard/api/audit-timeline?severity=error');

        $response->assertSuccessful();
        $data = collect($response->json('data'));
        $this->assertTrue($data->every(fn ($e) => $e['kind'] === 'event' && $e['severity'] === 'error'));
    }
}
