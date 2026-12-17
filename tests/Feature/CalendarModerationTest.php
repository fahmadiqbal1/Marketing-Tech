<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\User;
use App\Services\Content\CalendarModerationService;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Approving/rejecting a calendar entry must act on the entry as it is now:
 * an approval has to make a draft schedulable (the Telegram button used to set
 * only moderation_status, so approved drafts never published), and a stale card
 * must not drag an entry that was already sent back into the queue.
 */
class CalendarModerationTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::factory()->create(['settings' => ['onboarding_completed' => true]]);
        $this->user     = User::factory()->create(['business_id' => $this->business->id]);
    }

    private function entry(array $attrs = []): ContentCalendar
    {
        return ContentCalendar::create(array_merge([
            'business_id'       => $this->business->id,
            'title'             => 'Saturday clinic',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => 'We are open on Saturday mornings this month.',
            'status'            => 'draft',
            'moderation_status' => 'pending',
            'scheduled_at'      => now()->subMinute(),
        ], $attrs));
    }

    // ── dashboard ────────────────────────────────────────────────────────

    public function test_approving_a_draft_makes_it_schedulable(): void
    {
        $entry = $this->entry();

        $this->actingAs($this->user)->postJson("/dashboard/api/content-calendar/{$entry->id}/approve")
            ->assertOk()->assertJsonPath('approved', true);

        $this->assertSame('scheduled', $entry->fresh()->status);
        $this->assertTrue(ContentCalendar::scheduledNow()->whereKey($entry->id)->exists());
        $this->assertSame($this->user->email, $entry->fresh()->metadata['approved_by']['user']);
    }

    public function test_an_entry_already_published_cannot_be_pulled_back_into_the_queue(): void
    {
        $entry = $this->entry(['status' => 'published', 'moderation_status' => 'approved']);

        $this->actingAs($this->user)->postJson("/dashboard/api/content-calendar/{$entry->id}/approve")
            ->assertStatus(422)->assertJsonPath('approved', false);

        $this->assertSame('published', $entry->fresh()->status);
    }

    public function test_an_entry_already_published_cannot_be_rejected(): void
    {
        $entry = $this->entry(['status' => 'published', 'moderation_status' => 'approved']);

        $this->actingAs($this->user)->postJson("/dashboard/api/content-calendar/{$entry->id}/reject", ['reason' => 'no'])
            ->assertStatus(422);

        $fresh = $entry->fresh();
        $this->assertSame('published', $fresh->status);
        $this->assertSame('approved', $fresh->moderation_status);
    }

    public function test_a_draft_still_being_written_cannot_be_approved(): void
    {
        $entry = $this->entry(['draft_content' => '', 'metadata' => ['pending_enrichment' => true]]);

        $this->actingAs($this->user)->postJson("/dashboard/api/content-calendar/{$entry->id}/approve")
            ->assertStatus(422);

        $this->assertSame('pending', $entry->fresh()->moderation_status);
    }

    public function test_approving_twice_is_harmless(): void
    {
        $entry = $this->entry();
        $svc   = app(CalendarModerationService::class);

        $this->assertSame(CalendarModerationService::APPROVED, $svc->approve($entry, 'test', 'a@b.c')['outcome']);
        $this->assertSame(CalendarModerationService::ALREADY_APPROVED, $svc->approve($entry, 'test', 'a@b.c')['outcome']);
    }

    public function test_rejecting_returns_the_entry_to_draft_and_keeps_the_reason(): void
    {
        $entry = $this->entry(['status' => 'scheduled']);

        $this->actingAs($this->user)->postJson("/dashboard/api/content-calendar/{$entry->id}/reject", ['reason' => 'off brand'])
            ->assertOk();

        $fresh = $entry->fresh();
        $this->assertSame('rejected', $fresh->moderation_status);
        $this->assertSame('draft', $fresh->status);
        $this->assertSame('off brand', $fresh->moderation_notes);
    }

    public function test_a_stale_copy_does_not_overwrite_metadata_written_in_the_meantime(): void
    {
        $entry = $this->entry(['metadata' => ['pending_enrichment' => false]]);
        $stale = ContentCalendar::find($entry->id);

        // The enrichment job stamps a policy decision after our copy was loaded.
        ContentCalendar::find($entry->id)->update(['metadata' => ['policy' => ['risk' => 'high']]]);

        app(CalendarModerationService::class)->approve($stale, 'test', 'a@b.c');

        $meta = $entry->fresh()->metadata;
        $this->assertSame('high', $meta['policy']['risk'], 'the concurrent policy stamp must survive');
        $this->assertSame('a@b.c', $meta['approved_by']['user']);
    }

    public function test_another_tenants_entry_is_not_reachable(): void
    {
        $other = Business::factory()->create();
        $theirs = ContentCalendar::create([
            'business_id' => $other->id, 'title' => 'x', 'platform' => 'instagram', 'content_type' => 'post',
            'draft_content' => 'text', 'status' => 'draft', 'moderation_status' => 'pending',
        ]);

        $this->actingAs($this->user)->postJson("/dashboard/api/content-calendar/{$theirs->id}/approve")->assertNotFound();
        $this->assertSame('pending', $theirs->fresh()->moderation_status);
    }

    public function test_an_entry_rejected_after_a_snapshot_is_not_silently_re_approved(): void
    {
        $entry = $this->entry();
        $svc   = app(CalendarModerationService::class);

        // Bulk list / Telegram card was built while it was pending; then someone rejected it.
        $svc->reject($entry, 'dashboard', 'a@b.c', 'off brand');

        $result = $svc->approve($entry, 'approval_centre_bulk', 'a@b.c', ['pending']);

        $this->assertSame(CalendarModerationService::REFUSED, $result['outcome']);
        $this->assertSame('rejected', $entry->fresh()->moderation_status);
        // The dashboard (no snapshot) may still deliberately override a rejection.
        $this->assertSame(CalendarModerationService::APPROVED, $svc->approve($entry, 'dashboard', 'a@b.c')['outcome']);
    }

    public function test_a_stale_telegram_card_cannot_undo_a_rejection(): void
    {
        $entry = $this->entry();
        app(CalendarModerationService::class)->reject($entry, 'dashboard', 'a@b.c');

        $this->assertStringContainsString('Not approved', $this->tap('approve', $entry));
        $this->assertSame('rejected', $entry->fresh()->moderation_status);
    }

    public function test_a_non_string_reject_reason_is_a_validation_error_not_a_500(): void
    {
        $entry = $this->entry();

        $this->actingAs($this->user)
            ->postJson("/dashboard/api/content-calendar/{$entry->id}/reject", ['reason' => ['x']])
            ->assertStatus(422);

        $this->assertSame('pending', $entry->fresh()->moderation_status);
    }

    // ── publish in flight ────────────────────────────────────────────────

    public function test_a_post_that_is_being_sent_cannot_be_rejected_or_approved(): void
    {
        $entry = $this->entry(['status' => 'scheduled', 'moderation_status' => 'approved']);
        $svc   = app(CalendarModerationService::class);

        $held = CalendarModerationService::publishLock($entry->id);
        $this->assertTrue($held->get());

        $reject = $svc->reject($entry, 'dashboard', 'a@b.c', 'too late');
        $this->assertSame(CalendarModerationService::REFUSED, $reject['outcome']);
        $this->assertStringContainsString('being published', $reject['reason']);
        $this->assertSame('approved', $entry->fresh()->moderation_status);

        $this->actingAs($this->user)->postJson("/dashboard/api/content-calendar/{$entry->id}/reject")->assertStatus(422);

        $held->release();
        $this->assertSame(CalendarModerationService::REJECTED, $svc->reject($entry, 'dashboard', 'a@b.c')['outcome']);
    }

    public function test_the_publisher_does_not_send_an_entry_rejected_after_it_was_selected(): void
    {
        $entry    = $this->entry(['status' => 'scheduled', 'moderation_status' => 'approved']);
        $selected = ContentCalendar::find($entry->id);     // what the scheduler loaded

        app(CalendarModerationService::class)->reject($entry, 'dashboard', 'a@b.c');

        $outcome = app(\App\Services\Social\SocialPublisher::class)->publishEntry($selected);

        $this->assertSame(\App\Services\Social\SocialPublisher::OUTCOME_NOT_PUBLISHABLE, $outcome['outcome']);
        $this->assertSame('draft', $entry->fresh()->status);
    }

    public function test_the_publisher_does_not_send_an_entry_deleted_after_it_was_selected(): void
    {
        $entry    = $this->entry(['status' => 'scheduled', 'moderation_status' => 'approved']);
        $selected = ContentCalendar::find($entry->id);

        $entry->delete();

        $outcome = app(\App\Services\Social\SocialPublisher::class)->publishEntry($selected);

        $this->assertSame(\App\Services\Social\SocialPublisher::OUTCOME_NOT_PUBLISHABLE, $outcome['outcome']);
    }

    public function test_dashboard_publish_refuses_an_entry_deleted_after_it_was_loaded(): void
    {
        $entry = $this->entry(['status' => 'scheduled', 'moderation_status' => 'approved']);

        // The controller loads the entry, then a delete lands before it takes the lock.
        $controller = app(\App\Http\Controllers\DashboardController::class);
        $loaded     = ContentCalendar::find($entry->id);
        $entry->delete();

        $m = new \ReflectionMethod($controller, 'publishCalendarEntryLocked');
        $m->setAccessible(true);
        $response = $m->invoke($controller, $loaded, $entry->id);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertNotSame('published', ContentCalendar::withTrashed()->find($entry->id)->status);
    }

    public function test_the_moderation_lock_is_released_after_a_decision(): void
    {
        $entry = $this->entry();
        app(CalendarModerationService::class)->approve($entry, 'dashboard', 'a@b.c');

        $probe = CalendarModerationService::publishLock($entry->id);
        $this->assertTrue($probe->get(), 'a finished decision must not leave the publish lock held');
        $probe->release();
    }

    public function test_a_second_publisher_cannot_start_an_entry_already_in_flight(): void
    {
        $entry = $this->entry(['status' => 'scheduled', 'moderation_status' => 'approved']);
        $held  = CalendarModerationService::publishLock($entry->id);
        $this->assertTrue($held->get());

        $outcome = app(\App\Services\Social\SocialPublisher::class)->publishEntry($entry);

        $this->assertSame(\App\Services\Social\SocialPublisher::OUTCOME_DUPLICATE, $outcome['outcome']);
        $held->release();
    }

    public function test_dashboard_publish_refuses_a_rejected_entry_and_one_in_flight(): void
    {
        $rejected = $this->entry(['status' => 'draft', 'moderation_status' => 'rejected']);
        $this->actingAs($this->user)->postJson("/dashboard/api/content-calendar/{$rejected->id}/publish")->assertStatus(422);

        $inFlight = $this->entry(['status' => 'scheduled', 'moderation_status' => 'approved']);
        $held = CalendarModerationService::publishLock($inFlight->id);
        $this->assertTrue($held->get());
        $this->actingAs($this->user)->postJson("/dashboard/api/content-calendar/{$inFlight->id}/publish")->assertStatus(409);
        $held->release();
    }

    // ── Telegram button ──────────────────────────────────────────────────

    /** Press a card button as an allowed user and return the text the card was edited to. */
    private function tap(string $action, ContentCalendar $entry): string
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);

        $bot = app(TelegramBotService::class)->withBot('123456:test-token', [555], $this->business->id);
        $bot->handleUpdate([
            'update_id'      => 1,
            'callback_query' => [
                'id'      => 'cb1',
                'from'    => ['id' => 555],
                'message' => ['message_id' => 9, 'chat' => ['id' => 555]],
                'data'    => "cal:{$action}:{$entry->id}",
            ],
        ]);

        return Http::recorded()
            ->map(fn ($pair) => $pair[0]->data()['text'] ?? '')
            ->filter()->last() ?? '';
    }

    public function test_telegram_approve_schedules_a_draft_so_it_will_actually_publish(): void
    {
        $entry = $this->entry();

        $text = $this->tap('approve', $entry);

        $this->assertStringContainsString('Approved', $text);
        $this->assertSame('scheduled', $entry->fresh()->status);
        $this->assertTrue(ContentCalendar::scheduledNow()->whereKey($entry->id)->exists());
        $this->assertSame('telegram:555', $entry->fresh()->metadata['approved_by']['user']);
    }

    public function test_telegram_approve_without_a_schedule_says_it_will_not_publish_yet(): void
    {
        $entry = $this->entry(['scheduled_at' => null]);

        $this->assertStringContainsString('no scheduled time', $this->tap('approve', $entry));
    }

    public function test_a_stale_telegram_card_cannot_re_approve_a_published_entry(): void
    {
        $entry = $this->entry(['status' => 'published', 'moderation_status' => 'approved']);

        $text = $this->tap('approve', $entry);

        $this->assertStringContainsString('Not approved', $text);
        $this->assertSame('published', $entry->fresh()->status);
    }

    public function test_a_stale_telegram_card_cannot_reject_a_published_entry(): void
    {
        $entry = $this->entry(['status' => 'published', 'moderation_status' => 'approved']);

        $this->assertStringContainsString('Not rejected', $this->tap('reject', $entry));
        $this->assertSame('approved', $entry->fresh()->moderation_status);
    }
}
