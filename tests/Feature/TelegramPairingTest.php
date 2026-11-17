<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use App\Services\ApiCredentialService;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Gate 1, G1-4: the pairing-code flow that replaces the interim
 * bootstrap-to-first-sender fix. An empty telegram_allowed_chat_ids now
 * fails closed — /pair CODE (generated from the authenticated dashboard) is
 * the only way an unauthorised chat ever becomes authorised.
 *
 * Goes through the REAL TelegramBotService::handleUpdate() with genuine
 * message-shaped payloads (matching TelegramApproveToPublishTest's
 * convention), not a mock — only the outbound api.telegram.org calls are
 * faked.
 */
class TelegramPairingTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private int $chatId = 777888999;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::factory()->create();
        // Deliberately no telegram_allowed_chat_ids — the scenario this
        // whole flow exists for.

        app(ApiCredentialService::class)->store('telegram', 'TELEGRAM_BOT_TOKEN', 'test-bot-token', $this->business->id);

        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200)]);
    }

    private function tenantBot(): TelegramBotService
    {
        return app(TelegramBotService::class)->forBusiness($this->business, app(ApiCredentialService::class));
    }

    private function textUpdate(string $text): array
    {
        return [
            'update_id' => random_int(1, PHP_INT_MAX),
            'message' => [
                'message_id' => random_int(1, PHP_INT_MAX),
                'chat' => ['id' => $this->chatId],
                'from' => ['id' => $this->chatId],
                'text' => $text,
            ],
        ];
    }

    public function test_correct_pairing_code_grants_access_and_consumes_the_code(): void
    {
        $pairing = TelegramBotService::generatePairingCode($this->business);

        $this->tenantBot()->handleUpdate($this->textUpdate('/pair '.$pairing['code']));

        $this->assertContains($this->chatId, $this->business->fresh()->settings['telegram_allowed_chat_ids'] ?? []);
        $this->assertContains($this->chatId, $this->business->fresh()->settings['telegram_allowed_user_ids'] ?? []);
        $this->assertArrayNotHasKey('telegram_pairing_code', $this->business->fresh()->settings ?? []);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/sendMessage')
            && str_contains($request['text'] ?? '', 'now linked'));
    }

    public function test_wrong_pairing_code_does_not_grant_access(): void
    {
        TelegramBotService::generatePairingCode($this->business);

        $this->tenantBot()->handleUpdate($this->textUpdate('/pair WRONGCODE'));

        $this->assertEmpty($this->business->fresh()->settings['telegram_allowed_chat_ids'] ?? []);
    }

    public function test_pairing_code_stops_working_after_it_expires(): void
    {
        $pairing = TelegramBotService::generatePairingCode($this->business);

        $settings = $this->business->settings;
        $settings['telegram_pairing_code_expires_at'] = now()->subMinute()->toIso8601String();
        $this->business->update(['settings' => $settings]);

        $this->tenantBot()->handleUpdate($this->textUpdate('/pair '.$pairing['code']));

        $this->assertEmpty($this->business->fresh()->settings['telegram_allowed_chat_ids'] ?? []);
    }

    public function test_pairing_fails_when_no_code_has_been_generated(): void
    {
        $this->tenantBot()->handleUpdate($this->textUpdate('/pair SOMECODE'));

        $this->assertEmpty($this->business->fresh()->settings['telegram_allowed_chat_ids'] ?? []);
    }

    public function test_pairing_code_is_single_use(): void
    {
        $pairing = TelegramBotService::generatePairingCode($this->business);

        $this->tenantBot()->handleUpdate($this->textUpdate('/pair '.$pairing['code']));
        $this->assertContains($this->chatId, $this->business->fresh()->settings['telegram_allowed_chat_ids'] ?? []);

        // A second, different chat trying the SAME (now-consumed) code must fail.
        $otherChatId = $this->chatId + 1;
        $update = $this->textUpdate('/pair '.$pairing['code']);
        $update['message']['chat']['id'] = $otherChatId;
        $update['message']['from']['id'] = $otherChatId;

        $this->tenantBot()->handleUpdate($update);

        $this->assertNotContains($otherChatId, $this->business->fresh()->settings['telegram_allowed_chat_ids'] ?? []);
    }

    public function test_repeated_wrong_codes_lock_out_further_attempts(): void
    {
        $pairing = TelegramBotService::generatePairingCode($this->business);

        for ($i = 0; $i < 5; $i++) {
            $this->tenantBot()->handleUpdate($this->textUpdate('/pair WRONG'.$i));
        }

        // Even the CORRECT code is now refused until a fresh one is generated.
        $this->tenantBot()->handleUpdate($this->textUpdate('/pair '.$pairing['code']));

        $this->assertEmpty($this->business->fresh()->settings['telegram_allowed_chat_ids'] ?? []);
    }

    public function test_non_pair_messages_from_an_unauthorised_chat_are_still_denied(): void
    {
        // The /pair bypass must be narrowly scoped — everything else from an
        // unauthorised chat is denied exactly as before this feature existed.
        $this->tenantBot()->handleUpdate($this->textUpdate('/status'));

        Http::assertSent(fn ($request) => str_contains($request->url(), '/sendMessage')
            && str_contains($request['text'] ?? '', 'Access denied'));
    }

    public function test_an_unpaired_member_cannot_operate_an_authorised_group(): void
    {
        $groupId = -100123456;
        $ownerId = 777;
        $settings = $this->business->settings ?? [];
        $settings['telegram_allowed_chat_ids'] = [$groupId];
        $settings['telegram_allowed_user_ids'] = [$ownerId];
        $this->business->update(['settings' => $settings]);

        $update = $this->textUpdate('/status');
        $update['message']['chat']['id'] = $groupId;
        $update['message']['from']['id'] = 999; // member, not the paired owner

        app(TelegramBotService::class)
            ->forBusiness($this->business->fresh(), app(ApiCredentialService::class))
            ->handleUpdate($update);

        Http::assertSent(fn ($request) => str_contains($request['text'] ?? '', 'Access denied'));
    }

    public function test_dashboard_requires_a_saved_bot_token_before_generating_a_code(): void
    {
        $business = Business::factory()->create();
        $user = User::factory()->create(['business_id' => $business->id]);

        $this->actingAs($user)
            ->postJson('/dashboard/api/telegram-bot/pairing-code')
            ->assertStatus(422);
    }

    public function test_dashboard_generates_a_usable_pairing_code(): void
    {
        $user = User::factory()->create(['business_id' => $this->business->id]);

        $body = $this->actingAs($user)
            ->postJson('/dashboard/api/telegram-bot/pairing-code')
            ->assertSuccessful()
            ->json();

        $this->assertNotEmpty($body['code']);
        $this->assertNotEmpty($body['expires_at']);

        $this->tenantBot()->handleUpdate($this->textUpdate('/pair '.$body['code']));
        $this->assertContains($this->chatId, $this->business->fresh()->settings['telegram_allowed_chat_ids'] ?? []);
    }
}
