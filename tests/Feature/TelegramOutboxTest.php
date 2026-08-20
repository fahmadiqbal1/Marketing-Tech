<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\SystemEvent;
use App\Models\TelegramOutboxMessage;
use App\Services\ApiCredentialService;
use App\Services\Telegram\TelegramOutboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Gate 3, G3-4 (ADR-0004): a Telegram send that fails must be retryable, not
 * "logged and the caller moves on as if it succeeded".
 */
class TelegramOutboxTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private int $chatId = 555111333;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::factory()->create();
        app(ApiCredentialService::class)->store('telegram', 'TELEGRAM_BOT_TOKEN', 'test-bot-token', $this->business->id);
    }

    private function outbox(): TelegramOutboxService
    {
        return app(TelegramOutboxService::class);
    }

    public function test_enqueue_is_idempotent_for_the_same_key(): void
    {
        $this->outbox()->enqueue($this->business->id, $this->chatId, 'text', ['text' => 'hello'], 'dup-key');
        $this->outbox()->enqueue($this->business->id, $this->chatId, 'text', ['text' => 'hello'], 'dup-key');

        $this->assertSame(1, TelegramOutboxMessage::withoutGlobalScopes()->where('idempotency_key', 'dup-key')->count());
    }

    public function test_successful_delivery_marks_the_message_sent(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200)]);

        $this->outbox()->enqueue($this->business->id, $this->chatId, 'text', ['text' => 'hello'], 'k1');
        $this->outbox()->dispatchPending();

        $row = TelegramOutboxMessage::withoutGlobalScopes()->where('idempotency_key', 'k1')->first();
        $this->assertSame('sent', $row->status);
        $this->assertNotNull($row->sent_at);
    }

    public function test_failed_delivery_schedules_a_backed_off_retry(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Forbidden'], 403)]);

        $this->outbox()->enqueue($this->business->id, $this->chatId, 'text', ['text' => 'hello'], 'k2');
        $this->outbox()->dispatchPending();

        $row = TelegramOutboxMessage::withoutGlobalScopes()->where('idempotency_key', 'k2')->first();
        $this->assertSame('pending', $row->status, 'still retryable — not given up on the first failure');
        $this->assertSame(1, $row->attempts);
        $this->assertNotNull($row->next_attempt_at);
        $this->assertTrue($row->next_attempt_at->isFuture());
    }

    public function test_a_retry_before_its_backoff_window_is_not_attempted_again(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Forbidden'], 403)]);

        $this->outbox()->enqueue($this->business->id, $this->chatId, 'text', ['text' => 'hello'], 'k3');
        $this->outbox()->dispatchPending();

        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200)]);
        $this->outbox()->dispatchPending(); // backoff hasn't elapsed yet

        $row = TelegramOutboxMessage::withoutGlobalScopes()->where('idempotency_key', 'k3')->first();
        $this->assertSame('pending', $row->status);
        $this->assertSame(1, $row->attempts, 'must not have been attempted again before next_attempt_at');
    }

    public function test_exhausting_max_attempts_marks_abandoned_and_alerts(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Forbidden'], 403)]);

        // 'id' is deliberately not fillable — HasUuids is the sole ID
        // authority for this model, matching every other UUID model in this
        // codebase — so the created row's own ->id is captured rather than a
        // separately-generated uuid the create() call would silently ignore.
        $message = TelegramOutboxMessage::create([
            'business_id' => $this->business->id, 'chat_id' => $this->chatId,
            'kind' => 'text', 'payload' => ['text' => 'hello'], 'status' => 'pending',
            'attempts' => 4, 'max_attempts' => 5, 'idempotency_key' => 'k4',
        ]);

        $this->outbox()->dispatchPending();

        $row = TelegramOutboxMessage::withoutGlobalScopes()->find($message->id);
        $this->assertSame('failed', $row->status);
        $this->assertSame(5, $row->attempts);
        $this->assertDatabaseHas('system_events', [
            'event_type' => 'telegram_outbox.exhausted',
            'business_id' => $this->business->id,
        ]);
    }

    public function test_approval_card_kind_regenerates_from_live_entry_state(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200)]);

        $entry = ContentCalendar::create([
            'business_id' => $this->business->id, 'title' => 'Test post', 'platform' => 'instagram',
            'content_type' => 'post', 'draft_content' => 'Original caption', 'status' => 'draft',
            'moderation_status' => 'pending',
        ]);

        $this->outbox()->enqueue($this->business->id, $this->chatId, 'approval_card', ['entry_id' => $entry->id], 'card-1');

        // Entry changes between enqueue and delivery — the retry must reflect
        // the CURRENT state, not a stale snapshot from enqueue time.
        $entry->update(['draft_content' => 'Edited caption']);

        $this->outbox()->dispatchPending();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/sendMessage')
            && str_contains($request['text'] ?? '', 'Edited caption'));
    }

    public function test_approval_card_for_a_deleted_entry_fails_gracefully(): void
    {
        $this->outbox()->enqueue($this->business->id, $this->chatId, 'approval_card', ['entry_id' => (string) \Illuminate\Support\Str::uuid()], 'card-missing');

        $this->outbox()->dispatchPending();

        $row = TelegramOutboxMessage::withoutGlobalScopes()->where('idempotency_key', 'card-missing')->first();
        $this->assertSame('pending', $row->status);
        $this->assertStringContainsString('no longer exists', $row->last_error);
    }

    public function test_send_calendar_approval_card_job_falls_back_to_the_outbox_on_failure(): void
    {
        $this->business->update(['settings' => array_merge($this->business->settings ?? [], [
            'telegram_allowed_chat_ids' => [$this->chatId],
        ])]);

        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Forbidden'], 403)]);

        // ContentCalendar's saved hook dispatches SendCalendarApprovalCardJob
        // when moderation_status enters 'pending' — under the sync queue
        // driver (phpunit.xml) that runs the job's handle() immediately.
        // Before this fix, it called sendCalendarApprovalCard() and never
        // looked at the result — a failed send just vanished with nothing
        // to show for it.
        $entry = ContentCalendar::create([
            'business_id' => $this->business->id, 'title' => 'Test post', 'platform' => 'instagram',
            'content_type' => 'post', 'draft_content' => 'Draft body', 'status' => 'draft',
            'moderation_status' => 'pending',
        ]);

        $this->assertDatabaseHas('telegram_outbox', [
            'business_id' => $this->business->id,
            'chat_id'     => $this->chatId,
            'kind'        => 'approval_card',
            'status'      => 'pending',
        ]);

        $row = TelegramOutboxMessage::withoutGlobalScopes()->where('business_id', $this->business->id)->first();
        $this->assertSame($entry->id, $row->payload['entry_id']);
    }
}
