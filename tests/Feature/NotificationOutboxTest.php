<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\SystemEvent;
use App\Models\TelegramOutboxMessage;
use App\Services\ApiCredentialService;
use App\Services\Supervisor\SupervisorService;
use App\Services\Telegram\TelegramOutboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Transactional notification outbox (adversarial audit roadmap, Gate 3).
 *
 * Two defects covered here:
 *
 * 1. dispatchPending() had no atomic claim. The dispatcher runs every
 *    minute; a run slower than a minute overlaps the next, both see the same
 *    pending rows, and the owner receives the same message twice.
 *
 * 2. SupervisorService::sendPendingAlerts() — the ONLY generic
 *    error-to-owner bridge — sent directly and set "delivered" on anything
 *    that did not throw. TelegramBotService::sendMessage() returns
 *    ['ok' => false] for an API rejection rather than throwing, so a refused
 *    alert was marked notified=true permanently and a transient outage lost
 *    it outright.
 */
class NotificationOutboxTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private int $chatId = 909090;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->business = Business::factory()->create();
        $this->business->update([
            'settings' => array_merge($this->business->settings ?? [], [
                'telegram_allowed_chat_ids' => [$this->chatId],
            ]),
        ]);
        $this->business->refresh();

        app(ApiCredentialService::class)->store('telegram', 'TELEGRAM_BOT_TOKEN', 'test-token', $this->business->id);
    }

    private function enqueueOne(string $key = 'k1'): void
    {
        app(TelegramOutboxService::class)->enqueue(
            businessId:     $this->business->id,
            chatId:         $this->chatId,
            kind:           'text',
            payload:        ['text' => 'hello'],
            idempotencyKey: $key,
        );
    }

    // ── Atomic claim ────────────────────────────────────────────────

    /**
     * Invoke the private claim() the way two racing workers would: both
     * holding their own copy of the SAME still-pending row, as they would
     * after both completing the SELECT before either UPDATEs.
     *
     * Calling dispatchPending() twice sequentially does NOT reproduce this —
     * the first call finishes and marks the row 'sent', so the second simply
     * finds nothing. Verified: a sequential test passes even with the claim
     * removed, i.e. it proves nothing. This tests the mutual-exclusion
     * primitive directly instead.
     */
    private function claimAs(TelegramOutboxMessage $row): bool
    {
        $m = new \ReflectionMethod(TelegramOutboxService::class, 'claim');
        $m->setAccessible(true);

        return $m->invoke(app(TelegramOutboxService::class), $row);
    }

    public function test_only_one_of_two_racing_workers_can_claim_the_same_message(): void
    {
        $this->enqueueOne();

        // Two workers, each with their own model instance of the same row —
        // both loaded while it was still 'pending'.
        $workerA = TelegramOutboxMessage::withoutGlobalScopes()->where('idempotency_key', 'k1')->first();
        $workerB = TelegramOutboxMessage::withoutGlobalScopes()->where('idempotency_key', 'k1')->first();

        $this->assertTrue($this->claimAs($workerA), 'first worker must win the claim');
        $this->assertFalse($this->claimAs($workerB), 'second worker must be refused — otherwise both deliver');
    }

    public function test_a_freshly_claimed_row_is_skipped_by_the_dispatcher(): void
    {
        $this->enqueueOne();
        $row = TelegramOutboxMessage::withoutGlobalScopes()->where('idempotency_key', 'k1')->first();

        // A worker is mid-delivery holding a fresh lease.
        $row->update(['status' => 'claimed', 'claimed_at' => now()]);

        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200)]);
        app(TelegramOutboxService::class)->dispatchPending();

        Http::assertNothingSent();
        $this->assertSame('claimed', $row->fresh()->status);
    }

    public function test_a_normal_dispatch_still_delivers_exactly_once(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200)]);

        $this->enqueueOne();

        $outbox = app(TelegramOutboxService::class);
        $outbox->dispatchPending();
        $outbox->dispatchPending();

        $this->assertSame('sent', TelegramOutboxMessage::withoutGlobalScopes()->where('idempotency_key', 'k1')->first()->status);
        Http::assertSentCount(1);
    }

    public function test_a_stale_claim_from_a_dead_worker_is_reclaimed(): void
    {
        $this->enqueueOne();
        $row = TelegramOutboxMessage::withoutGlobalScopes()->where('idempotency_key', 'k1')->first();

        // Claimed long ago — the worker that held it never finished.
        $row->update(['status' => 'claimed', 'claimed_at' => now()->subMinutes(30)]);

        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200)]);
        app(TelegramOutboxService::class)->dispatchPending();

        $this->assertSame('sent', $row->fresh()->status, 'a stranded message must not be stuck forever');
    }

    public function test_a_failed_attempt_releases_the_claim_for_the_next_retry(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Bad Request'], 400)]);

        $this->enqueueOne();
        app(TelegramOutboxService::class)->dispatchPending();

        $row = TelegramOutboxMessage::withoutGlobalScopes()->where('idempotency_key', 'k1')->first();
        $this->assertSame('pending', $row->status, 'claim must be released, not left to expire with the lease');
        $this->assertNull($row->claimed_at);
        $this->assertSame(1, $row->attempts);
    }

    // ── Supervisor alerts go through the outbox ─────────────────────

    public function test_a_critical_system_event_is_enqueued_rather_than_sent_directly(): void
    {
        SystemEvent::create([
            'event_type'  => 'queue.failed',
            'message'     => 'A job failed',
            'severity'    => 'critical',
            'business_id' => $this->business->id,
            'notified'    => false,
            'occurred_at' => now()->subMinutes(5),
        ]);

        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200)]);

        app(SupervisorService::class)->tick();

        $this->assertDatabaseHas('telegram_outbox', [
            'business_id' => $this->business->id,
            'chat_id'     => $this->chatId,
            'kind'        => 'text',
        ]);
    }

    public function test_a_rejected_alert_is_retried_rather_than_counted_as_delivered(): void
    {
        // The core regression: Telegram REJECTS the send (ok:false, no
        // exception). Previously that was recorded as delivered and lost.
        SystemEvent::create([
            'event_type'  => 'queue.failed',
            'message'     => 'A job failed',
            'severity'    => 'critical',
            'business_id' => $this->business->id,
            'notified'    => false,
            'occurred_at' => now()->subMinutes(5),
        ]);

        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'chat not found'], 400)]);

        // The supervisor ENQUEUES; the every-minute telegram:dispatch-outbox
        // command DELIVERS. Modelling both here mirrors production rather
        // than assuming one call does both.
        app(SupervisorService::class)->tick();
        app(TelegramOutboxService::class)->dispatchPending();

        $row = TelegramOutboxMessage::withoutGlobalScopes()
            ->where('business_id', $this->business->id)->first();

        $this->assertNotNull($row, 'the alert must exist durably');
        $this->assertNotSame('sent', $row->status, 'a rejected send must never be recorded as delivered');
        $this->assertGreaterThanOrEqual(1, $row->attempts);
        $this->assertStringContainsString('chat not found', (string) $row->last_error);

        // And it is still queued for another attempt, not silently dropped.
        $this->assertSame('pending', $row->status);
    }

    public function test_delivery_latency_is_measurable(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200)]);

        $this->enqueueOne();
        app(TelegramOutboxService::class)->dispatchPending();

        $row = TelegramOutboxMessage::withoutGlobalScopes()->where('idempotency_key', 'k1')->first();
        $this->assertNotNull($row->deliveryLatencySeconds());
    }
}
