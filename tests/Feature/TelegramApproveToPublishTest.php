<?php

namespace Tests\Feature;

use App\Jobs\DispatchScheduledPosts;
use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\ExecutionReceipt;
use App\Models\SocialAccount;
use App\Services\ApiCredentialService;
use App\Services\IterationEngineService;
use App\Services\Social\SocialPublisher;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The single most important acceptance test in this suite: the full owner
 * journey the whole platform exists to deliver — approve a draft in
 * Telegram, and it actually goes out.
 *
 * Before the 2026-08-19 fix, TelegramBotService::handleCalendarCallback()'s
 * 'approve' branch set only moderation_status; ContentCalendar::
 * scopeScheduledNow() also requires status='scheduled', so an "approved"
 * entry never became schedulable while the bot told the owner "it will
 * publish at the scheduled time." No existing test caught this —
 * SocialCalendarTest covers scopeScheduledNow() in isolation,
 * PublishIdempotencyTest covers SocialPublisher in isolation,
 * TelegramWebhookTest mocks TelegramBotService entirely — none of them
 * chained approve -> schedulable -> dispatch -> publish -> notified.
 *
 * Goes through the REAL TelegramBotService::handleUpdate() (the one public
 * entry point) with a genuine callback_query payload shaped exactly like
 * what Telegram sends for an inline-button tap — not a mock of the bot
 * service — so this exercises the actual approval logic. Only the outbound
 * HTTP calls to api.telegram.org are faked.
 */
class TelegramApproveToPublishTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private int $chatId = 555111222;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = $this->makePublishReady(Business::factory()->create());

        $this->business->update([
            'settings' => array_merge($this->business->settings ?? [], [
                'telegram_allowed_chat_ids' => [$this->chatId],
            ]),
        ]);
        $this->business->refresh();

        app(ApiCredentialService::class)->store('telegram', 'TELEGRAM_BOT_TOKEN', 'test-bot-token', $this->business->id);

        SocialAccount::create([
            'business_id'  => $this->business->id,
            'platform'     => 'instagram',
            'handle'       => 'client',
            'access_token' => 'token',
            'is_connected' => true,
        ]);

        config([
            'services.social.auto_post_enabled' => true,
            'services.social.dry_run'           => true,
        ]);

        // Every outbound Telegram API call (answerCallbackQuery, editMessage,
        // sendMessage, ...) — never hits the network.
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200)]);
    }

    private function tenantBot(): TelegramBotService
    {
        return app(TelegramBotService::class)->forBusiness($this->business, app(ApiCredentialService::class));
    }

    private function approveCallbackUpdate(string $entryId, string $action = 'approve'): array
    {
        return [
            'update_id' => random_int(1, PHP_INT_MAX),
            'callback_query' => [
                'id'      => 'cbq-' . $entryId,
                'from'    => ['id' => $this->chatId],
                'message' => [
                    'chat'       => ['id' => $this->chatId],
                    'message_id' => 1,
                ],
                'data' => "cal:{$action}:{$entryId}",
            ],
        ];
    }

    public function test_approving_a_planner_created_draft_makes_it_actually_publish(): void
    {
        // Mirrors exactly what PlanWeeklyCalendarJob creates (status='draft'
        // — moderation_status is unconditionally 'pending' here, and
        // 'scheduled' is reserved for "moderation is settled", per
        // ADR-0002/Gate 2; approve() is what performs that transition).
        $entry = ContentCalendar::create([
            'business_id'       => $this->business->id,
            'title'             => 'Weekly post',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => 'Hello from the weekly planner',
            'status'            => 'draft',
            'moderation_status' => 'pending',
            'scheduled_at'      => now()->subMinute(), // due
        ]);

        // Not schedulable yet — awaiting approval.
        $this->assertCount(0, ContentCalendar::scheduledNow()->get());

        $this->tenantBot()->handleUpdate($this->approveCallbackUpdate($entry->id));

        $entry->refresh();
        $this->assertSame('approved', $entry->moderation_status);
        $this->assertSame('scheduled', $entry->status, 'Approved must imply schedulable — this is the core bug that was fixed.');

        // Now it's actually schedulable.
        $this->assertCount(1, ContentCalendar::scheduledNow()->get());

        (new DispatchScheduledPosts())->handle(app(SocialPublisher::class), app(IterationEngineService::class));

        $entry->refresh();
        $this->assertSame('simulated', $entry->status);
        $this->assertNotNull($entry->published_at);
        $this->assertSame(1, ExecutionReceipt::where('subject_id', $entry->id)->count());

        // Owner-notifiable: a business-scoped system event exists for the
        // supervisor's alert sweep to pick up. This run has no real social
        // account connected, so SocialPublisher simulates (dry run) rather
        // than posting live — the event type must say so honestly rather
        // than reading "published" for something that never went out. [G6-3]
        $this->assertDatabaseHas('system_events', [
            'business_id' => $this->business->id,
            'event_type'  => 'social.simulated',
        ]);
    }

    public function test_approving_a_content_agent_created_draft_still_publishes(): void
    {
        // ContentAgent-created drafts start life at status='draft' with
        // moderation_status explicitly 'pending' (2026-08-19 fix) and no
        // scheduled_at set — the OTHER creation shape besides
        // PlanWeeklyCalendarJob's, and the one that was doubly broken (also
        // hit the UUID-vs-integer lookup bug on the free-text path).
        $entry = ContentCalendar::create([
            'business_id'       => $this->business->id,
            'title'             => 'Agent-drafted post',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => 'Hello from ContentAgent',
            'status'            => 'draft',
            'moderation_status' => 'pending',
        ]);

        $this->tenantBot()->handleUpdate($this->approveCallbackUpdate($entry->id));

        $entry->refresh();
        $this->assertSame('scheduled', $entry->status);
        // CalendarApprovalService::approve() must supply a scheduled_at for
        // this creation path (it never sets one) or scopeScheduledNow() can
        // never match, even though status now reads 'scheduled'.
        $this->assertNotNull($entry->scheduled_at);
        $this->assertTrue($entry->scheduled_at->lte(now()->addSecond()));

        $this->assertCount(1, ContentCalendar::scheduledNow()->get());
    }

    public function test_rejecting_in_telegram_never_becomes_schedulable(): void
    {
        $entry = ContentCalendar::create([
            'business_id'       => $this->business->id,
            'title'             => 'Weekly post',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => 'Hello',
            'status'            => 'scheduled',
            'moderation_status' => 'pending',
            'scheduled_at'      => now()->subMinute(),
        ]);

        $this->tenantBot()->handleUpdate($this->approveCallbackUpdate($entry->id, 'reject'));

        $entry->refresh();
        $this->assertSame('rejected', $entry->moderation_status);
        $this->assertSame('draft', $entry->status);
        $this->assertCount(0, ContentCalendar::scheduledNow()->get());
    }

    public function test_a_chat_not_on_the_allowlist_cannot_approve(): void
    {
        $entry = ContentCalendar::create([
            'business_id'       => $this->business->id,
            'title'             => 'Weekly post',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => 'Hello',
            'status'            => 'scheduled',
            'moderation_status' => 'pending',
            'scheduled_at'      => now()->subMinute(),
        ]);

        $intruderChatId = 999888777;
        $update = $this->approveCallbackUpdate($entry->id);
        $update['callback_query']['from']['id']       = $intruderChatId;
        $update['callback_query']['message']['chat']['id'] = $intruderChatId;

        $this->tenantBot()->handleUpdate($update);

        $entry->refresh();
        $this->assertSame('pending', $entry->moderation_status, 'An unauthorised chat must not be able to approve content.');
    }
}
