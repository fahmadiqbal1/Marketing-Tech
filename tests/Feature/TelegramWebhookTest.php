<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Services\ApiCredentialService;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * TelegramWebhookTest — tenant-keyed webhook (/api/webhook/telegram/{slug}).
 *
 * The webhook resolves the business by slug, verifies the per-business
 * TELEGRAM_WEBHOOK_SECRET (stored via ApiCredentialService) against the
 * X-Telegram-Bot-Api-Secret-Token header, then dispatches to the tenant bot.
 * TelegramBotService is mocked (forBusiness → self) so we don't resolve the
 * full agent dependency tree.
 */
class TelegramWebhookTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'test-webhook-secret-token';
    private Business $business;
    private string $webhookUri;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::factory()->create(['is_active' => true]);
        $this->webhookUri = '/api/webhook/telegram/' . $this->business->slug;

        // Per-business secret the controller will compare against.
        app(ApiCredentialService::class)->store('telegram', 'TELEGRAM_WEBHOOK_SECRET', $this->secret, $this->business->id);

        // Default stub; individual tests override expectations.
        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('handleUpdate')->zeroOrMoreTimes();
        });
    }

    private function telegramPayload(array $overrides = []): array
    {
        return array_merge([
            'update_id' => 123456789,
            'message'   => [
                'message_id' => 1,
                'from'       => ['id' => 111222333, 'first_name' => 'TestUser', 'is_bot' => false],
                'chat'       => ['id' => 111222333, 'type' => 'private'],
                'date'       => time(),
                'text'       => 'Hello bot',
            ],
        ], $overrides);
    }

    public function test_webhook_rejects_request_without_secret_header(): void
    {
        $this->postJson($this->webhookUri, $this->telegramPayload())
            ->assertStatus(401)
            ->assertJson(['ok' => false]);
    }

    public function test_webhook_rejects_request_with_wrong_secret(): void
    {
        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'completely-wrong-secret'])
            ->postJson($this->webhookUri, $this->telegramPayload())
            ->assertStatus(401)
            ->assertJson(['ok' => false]);
    }

    public function test_webhook_accepts_request_with_correct_secret(): void
    {
        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('handleUpdate')->once();
        });

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $this->secret])
            ->postJson($this->webhookUri, $this->telegramPayload())
            ->assertStatus(200)
            ->assertJson(['ok' => true]);
    }

    public function test_a_redelivered_update_is_handled_only_once(): void
    {
        // Telegram redelivers an update when the webhook is slow to answer (the handler runs
        // synchronously and can call an LLM), which would double-dispatch the same command.
        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('handleUpdate')->once();
        });

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => $this->secret];

        $this->withHeaders($headers)->postJson($this->webhookUri, $this->telegramPayload())
            ->assertOk()->assertJson(['ok' => true]);
        $this->withHeaders($headers)->postJson($this->webhookUri, $this->telegramPayload())
            ->assertOk()->assertJson(['ok' => true]);
    }

    public function test_distinct_updates_are_each_handled(): void
    {
        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('handleUpdate')->twice();
        });

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => $this->secret];

        $this->withHeaders($headers)->postJson($this->webhookUri, $this->telegramPayload(['update_id' => 1001]))->assertOk();
        $this->withHeaders($headers)->postJson($this->webhookUri, $this->telegramPayload(['update_id' => 1002]))->assertOk();
    }

    public function test_the_same_update_id_on_another_business_is_not_suppressed(): void
    {
        $other = Business::factory()->create(['is_active' => true]);
        app(ApiCredentialService::class)->store('telegram', 'TELEGRAM_WEBHOOK_SECRET', $this->secret, $other->id);

        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('handleUpdate')->twice();
        });

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => $this->secret];

        $this->withHeaders($headers)->postJson($this->webhookUri, $this->telegramPayload())->assertOk();
        $this->withHeaders($headers)->postJson('/api/webhook/telegram/' . $other->slug, $this->telegramPayload())->assertOk();
    }

    public function test_a_replaced_bot_does_not_inherit_the_old_bots_update_ids(): void
    {
        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('handleUpdate')->twice();
        });

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => $this->secret];
        $creds   = app(ApiCredentialService::class);

        $creds->store('telegram', 'TELEGRAM_BOT_TOKEN', '111111:first-bot', $this->business->id);
        $this->withHeaders($headers)->postJson($this->webhookUri, $this->telegramPayload())->assertOk();

        // A different bot restarts its own update_id sequence; update 123456789 is new for it.
        $creds->store('telegram', 'TELEGRAM_BOT_TOKEN', '222222:second-bot', $this->business->id);
        $this->withHeaders($headers)->postJson($this->webhookUri, $this->telegramPayload())->assertOk();
    }

    public function test_a_failed_update_can_be_retried_on_redelivery(): void
    {
        $calls = 0;
        $this->mock(TelegramBotService::class, function ($mock) use (&$calls) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('handleUpdate')->twice()->andReturnUsing(function () use (&$calls) {
                if (++$calls === 1) {
                    throw new \RuntimeException('worker died');
                }
            });
        });

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => $this->secret];

        $this->withHeaders($headers)->postJson($this->webhookUri, $this->telegramPayload())->assertOk();
        $this->withHeaders($headers)->postJson($this->webhookUri, $this->telegramPayload())->assertOk();
    }

    public function test_a_redelivery_while_the_first_attempt_is_still_running_is_asked_to_retry(): void
    {
        // A 200 here would tell Telegram the update is delivered; if the first worker then died,
        // the command would be lost. A 503 keeps Telegram retrying until it is actually handled.
        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('handleUpdate')->never();
        });

        $fingerprint = substr(sha1((string) app(ApiCredentialService::class)->retrieve('TELEGRAM_BOT_TOKEN', $this->business->id)), 0, 12);
        $held = \Illuminate\Support\Facades\Cache::lock("telegram:update:{$this->business->id}:{$fingerprint}:123456789:lock", 60);
        $this->assertTrue($held->get());

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $this->secret])
            ->postJson($this->webhookUri, $this->telegramPayload())
            ->assertStatus(503);

        $held->release();
    }

    public function test_an_update_that_finished_between_the_check_and_the_lock_is_not_dispatched_again(): void
    {
        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('handleUpdate')->never();
        });

        // Attempt A finishes right after this request's fast-path check misses: the moment that
        // check reports "not done", write the marker (what A does before releasing its lock).
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Cache\Events\CacheMissed::class, function ($event) {
            if (str_ends_with($event->key, ':done')) {
                \Illuminate\Support\Facades\Cache::put($event->key, 1, 60);
            }
        });

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $this->secret])
            ->postJson($this->webhookUri, $this->telegramPayload())
            ->assertOk();
    }

    public function test_the_attempt_that_lost_its_lease_cannot_free_a_newer_attempts_lock(): void
    {
        $cache = \Illuminate\Support\Facades\Cache::getFacadeRoot();
        $old = $cache->lock('telegram:update:test:lock', 60);
        $this->assertTrue($old->get());

        // The lease lapses and a redelivery takes the lock over.
        $cache->lock('telegram:update:test:lock')->forceRelease();
        $new = $cache->lock('telegram:update:test:lock', 60);
        $this->assertTrue($new->get());

        $old->release();   // stale attempt finishing late

        $this->assertFalse($cache->lock('telegram:update:test:lock', 60)->get(), "the newer attempt's lock must survive");
        $new->release();
    }

    public function test_webhook_returns_ok_true_for_payload_missing_update_id(): void
    {
        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('handleUpdate')->never();
        });

        $payload = $this->telegramPayload();
        unset($payload['update_id']);

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $this->secret])
            ->postJson($this->webhookUri, $payload)
            ->assertStatus(200)
            ->assertJson(['ok' => true]);
    }

    public function test_webhook_returns_200_even_when_bot_service_throws(): void
    {
        // The controller catches all Throwable and still returns 200 so Telegram
        // doesn't retry on application errors.
        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('handleUpdate')->once()->andThrow(new \RuntimeException('Downstream failure'));
        });

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $this->secret])
            ->postJson($this->webhookUri, $this->telegramPayload())
            ->assertStatus(200)
            ->assertJson(['ok' => true]);
    }

    public function test_webhook_unknown_business_slug_returns_ok_without_dispatch(): void
    {
        // Unknown slug → controller returns 200 ok:true (logs) so Telegram stops retrying.
        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $this->secret])
            ->postJson('/api/webhook/telegram/no-such-business', $this->telegramPayload())
            ->assertStatus(200)
            ->assertJson(['ok' => true]);
    }
}
