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
        $this->webhookUri = '/api/webhook/telegram/'.$this->business->slug;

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
            'message' => [
                'message_id' => 1,
                'from' => ['id' => 111222333, 'first_name' => 'TestUser', 'is_bot' => false],
                'chat' => ['id' => 111222333, 'type' => 'private'],
                'date' => time(),
                'text' => 'Hello bot',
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

    public function test_webhook_returns_500_when_bot_service_throws_so_telegram_retries(): void
    {
        // A failed durable inbox attempt must be retried by Telegram; returning
        // 200 here would acknowledge and permanently lose the owner's command.
        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('handleUpdate')->once()->andThrow(new \RuntimeException('Downstream failure'));
        });

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $this->secret])
            ->postJson($this->webhookUri, $this->telegramPayload())
            ->assertStatus(500)
            ->assertJson(['ok' => false]);
    }

    public function test_successful_update_is_processed_only_once(): void
    {
        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->once()->andReturnSelf();
            $mock->shouldReceive('handleUpdate')->once();
        });

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => $this->secret];
        $payload = $this->telegramPayload();

        $this->withHeaders($headers)->postJson($this->webhookUri, $payload)->assertOk();
        $this->withHeaders($headers)->postJson($this->webhookUri, $payload)
            ->assertOk()
            ->assertJson(['duplicate' => true]);

        $this->assertDatabaseCount('telegram_updates', 1);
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
