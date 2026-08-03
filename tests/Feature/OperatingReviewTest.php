<?php

namespace Tests\Feature;

use App\Jobs\GenerateWeeklyReviews;
use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\OperatingReview;
use App\Models\Scopes\BusinessScope;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Reporting\OperatingReviewService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperatingReviewTest extends TestCase
{
    use RefreshDatabase;

    private OperatingReviewService $service;
    private CarbonImmutable $start;
    private CarbonImmutable $end;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(OperatingReviewService::class);
        [$this->start, $this->end] = $this->service->lastCompleteWeek();
    }

    private function client(string $name = 'Client'): Business
    {
        return $this->makePublishReady(Business::factory()->create([
            'name'     => $name,
            'settings' => ['onboarding_completed' => true],
        ]));
    }

    private function published(Business $b, string $title, ?CarbonImmutable $at = null): ContentCalendar
    {
        $entry = ContentCalendar::create([
            'business_id'       => $b->id,
            'title'             => $title,
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => 'Body copy.',
            'status'            => 'published',
            'moderation_status' => 'approved',
            'published_at'      => $at ?? $this->start->addDay(),
        ]);

        return $entry;
    }

    // ── Measurement ───────────────────────────────────────────────

    public function test_review_counts_what_shipped_in_the_period(): void
    {
        $client = $this->client('Aviva');
        $this->published($client, 'One');
        $this->published($client, 'Two');
        // Outside the window — must not be counted.
        $this->published($client, 'Old', $this->start->subWeeks(3));

        $review = $this->service->generateForBusiness($client, $this->start, $this->end);

        $this->assertSame(2, $review->data['shipped']['published']);
        $this->assertStringContainsString('Aviva published 2 post(s)', $review->headline);
    }

    public function test_review_reports_what_is_awaiting_a_decision(): void
    {
        $client = $this->client();

        ContentCalendar::create([
            'business_id'       => $client->id,
            'title'             => 'Waiting',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => 'Body',
            'status'            => 'draft',
            'moderation_status' => 'pending',
        ]);

        $review = $this->service->generateForBusiness($client, $this->start, $this->end);

        $this->assertSame(1, $review->data['awaiting_decision']['content']);
        $this->assertContains(
            'Clear 1 item(s) in the approval queue.',
            array_column($review->recommendations, 'action'),
        );
    }

    public function test_review_flags_expiring_credentials_as_a_risk(): void
    {
        $client = $this->client();

        // makePublishReady() covers profile + login; this test needs a connected
        // account whose token is about to expire.
        SocialAccount::create([
            'business_id'      => $client->id,
            'platform'         => 'instagram',
            'handle'           => 'expiring-' . $client->id,
            'access_token'     => 'tok',
            'is_connected'     => true,
            'token_expires_at' => now()->addDays(2),
        ]);

        $review = $this->service->generateForBusiness($client, $this->start, $this->end);

        $this->assertNotEmpty($review->data['risks']['expiring_credentials']);
        $this->assertStringContainsString(
            'Reconnect instagram',
            implode(' ', array_column($review->recommendations, 'action')),
        );
    }

    public function test_a_client_that_shipped_nothing_gets_a_direct_headline_and_action(): void
    {
        $review = $this->service->generateForBusiness($this->client('Quiet Co'), $this->start, $this->end);

        $this->assertSame('Quiet Co published nothing this week.', $review->headline);
        $this->assertContains('Find out why nothing shipped.', array_column($review->recommendations, 'action'));
    }

    public function test_review_records_the_governance_position(): void
    {
        $review = $this->service->generateForBusiness($this->client(), $this->start, $this->end);

        $this->assertArrayHasKey('autonomy_effective', $review->data['governance']);
        $this->assertArrayHasKey('readiness_score', $review->data['governance']);
    }

    // ── Idempotency ───────────────────────────────────────────────

    public function test_regenerating_a_week_updates_rather_than_duplicates(): void
    {
        $client = $this->client();

        $this->service->generateForBusiness($client, $this->start, $this->end);
        $this->published($client, 'Late arrival');
        $second = $this->service->generateForBusiness($client, $this->start, $this->end);

        $this->assertSame(1, OperatingReview::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $client->id)->count());
        $this->assertSame(1, $second->data['shipped']['published']);
    }

    public function test_a_signed_off_review_is_never_overwritten(): void
    {
        $client = $this->client();
        $review = $this->service->generateForBusiness($client, $this->start, $this->end);

        $review->update(['status' => OperatingReview::STATUS_FINAL, 'operator_notes' => 'Client called; happy.']);

        $this->published($client, 'New post');
        $again = $this->service->generateForBusiness($client, $this->start, $this->end);

        $this->assertSame(OperatingReview::STATUS_FINAL, $again->status);
        $this->assertSame('Client called; happy.', $again->operator_notes);
        $this->assertSame(0, $again->data['shipped']['published'], 'signed-off data must be frozen');
    }

    // ── Portfolio roll-up ─────────────────────────────────────────

    public function test_portfolio_rollup_sums_the_client_reviews(): void
    {
        $a = $this->client('Alpha');
        $b = $this->client('Beta');
        $this->published($a, 'A1');
        $this->published($a, 'A2');
        $this->published($b, 'B1');

        $this->service->generateForBusiness($a, $this->start, $this->end);
        $this->service->generateForBusiness($b, $this->start, $this->end);

        $portfolio = $this->service->generatePortfolio($this->start, $this->end);

        $this->assertTrue($portfolio->isPortfolio());
        $this->assertSame(2, $portfolio->data['clients']);
        $this->assertSame(3, $portfolio->data['published']);
    }

    public function test_portfolio_rollup_names_clients_that_shipped_nothing(): void
    {
        $busy  = $this->client('Busy');
        $quiet = $this->client('Silent');
        $this->published($busy, 'Something');

        $this->service->generateForBusiness($busy, $this->start, $this->end);
        $this->service->generateForBusiness($quiet, $this->start, $this->end);

        $portfolio = $this->service->generatePortfolio($this->start, $this->end);

        $this->assertSame(['Silent'], $portfolio->data['quiet_clients']);
        $this->assertStringContainsString('1 client(s) shipped nothing', $portfolio->headline);
    }

    // ── Job ───────────────────────────────────────────────────────

    public function test_job_generates_a_review_per_active_client_plus_the_rollup(): void
    {
        $this->client('One');
        $this->client('Two');
        Business::factory()->create(['name' => 'Suspended', 'is_active' => false]);

        (new GenerateWeeklyReviews)->handle($this->service);

        $all = OperatingReview::withoutGlobalScope(BusinessScope::class)->get();

        $this->assertCount(3, $all, '2 active clients + 1 portfolio roll-up');
        $this->assertSame(1, $all->whereNull('business_id')->count());
        $this->assertDatabaseHas('system_events', ['event_type' => 'reporting.weekly_reviews']);
    }

    // ── HTTP surface ──────────────────────────────────────────────

    public function test_page_renders(): void
    {
        $client = $this->client();
        $user   = User::where('business_id', $client->id)->first();

        $this->actingAs($user)->get('/dashboard/reviews')->assertSuccessful()->assertSee('Weekly review');
    }

    public function test_client_cannot_see_the_portfolio_rollup(): void
    {
        $client = $this->client();
        $user   = User::where('business_id', $client->id)->first();

        $this->service->generateForBusiness($client, $this->start, $this->end);
        $this->service->generatePortfolio($this->start, $this->end);

        $body = $this->actingAs($user)->getJson('/dashboard/api/reviews')->assertSuccessful()->json();

        $this->assertCount(1, $body['reviews']);
        $this->assertFalse($body['reviews'][0]['is_portfolio']);
        $this->assertFalse($body['can_generate']);
    }

    public function test_client_cannot_sign_off_a_review(): void
    {
        $client = $this->client();
        $user   = User::where('business_id', $client->id)->first();
        $review = $this->service->generateForBusiness($client, $this->start, $this->end);

        $this->actingAs($user)
            ->postJson("/dashboard/api/reviews/{$review->id}/annotate", ['status' => 'final'])
            ->assertForbidden();

        $this->assertSame(OperatingReview::STATUS_DRAFT, $review->fresh()->status);
    }

    public function test_client_can_add_notes_to_its_own_review(): void
    {
        $client = $this->client();
        $user   = User::where('business_id', $client->id)->first();
        $review = $this->service->generateForBusiness($client, $this->start, $this->end);

        $this->actingAs($user)
            ->postJson("/dashboard/api/reviews/{$review->id}/annotate", ['operator_notes' => 'Busy month ahead.'])
            ->assertSuccessful();

        $this->assertSame('Busy month ahead.', $review->fresh()->operator_notes);
    }

    public function test_operator_can_sign_off_and_it_is_audited(): void
    {
        $hq       = Business::factory()->create(['settings' => ['onboarding_completed' => true]]);
        $operator = User::factory()->create(['business_id' => $hq->id, 'role' => 'superadmin']);

        $review = $this->service->generateForBusiness($this->client(), $this->start, $this->end);

        $this->actingAs($operator)
            ->postJson("/dashboard/api/reviews/{$review->id}/annotate", ['status' => 'final'])
            ->assertSuccessful();

        $this->assertSame(OperatingReview::STATUS_FINAL, $review->fresh()->status);
        $this->assertDatabaseHas('system_events', ['event_type' => 'reporting.review_signed_off']);
    }
}
