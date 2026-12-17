<?php

namespace Tests\Feature;

use App\Services\Telegram\TelegramBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Who may drive a business's bot. An empty allowlist must mean "nobody", not
 * "everybody": the bot can approve and publish content, so a freshly saved bot
 * with no ids configured must not obey whoever finds its username.
 */
class TelegramAllowlistTest extends TestCase
{
    use RefreshDatabase;

    private function update(int $userId): array
    {
        return [
            'update_id' => 1,
            'message'   => [
                'message_id' => 1,
                'from'       => ['id' => $userId, 'is_bot' => false],
                'chat'       => ['id' => $userId, 'type' => 'private'],
                'date'       => time(),
                'text'       => '/status',
            ],
        ];
    }

    /** Texts sent back to Telegram while handling an update. */
    private function repliesTo(TelegramBotService $bot, array $update): array
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);

        $bot->handleUpdate($update);

        return Http::recorded()
            ->map(fn ($pair) => $pair[0]->data()['text'] ?? '')
            ->filter()
            ->values()
            ->all();
    }

    public function test_an_empty_allowlist_admits_nobody(): void
    {
        $bot = app(TelegramBotService::class)->withBot('123456:test-token', [], 'biz-1');

        $replies = $this->repliesTo($bot, $this->update(555));

        $this->assertCount(1, $replies);
        $this->assertStringContainsString('Access denied', $replies[0]);
    }

    public function test_a_user_outside_the_allowlist_is_refused(): void
    {
        $bot = app(TelegramBotService::class)->withBot('123456:test-token', [111], 'biz-1');

        $replies = $this->repliesTo($bot, $this->update(555));

        $this->assertCount(1, $replies);
        $this->assertStringContainsString('Access denied', $replies[0]);
    }

    /**
     * An agency operator is typically in every client's allowlist. A message to client B's bot
     * must act on client B, not on whichever client happens to be listed first.
     */
    public function test_a_shared_telegram_id_resolves_to_the_business_whose_bot_received_the_message(): void
    {
        $operatorTelegramId = 777000111;
        $first  = \App\Models\Business::factory()->create(['settings' => ['telegram_allowed_chat_ids' => [$operatorTelegramId]]]);
        $second = \App\Models\Business::factory()->create(['settings' => ['telegram_allowed_chat_ids' => [$operatorTelegramId]]]);

        $resolve = function (object $service, ?string $businessId) use ($operatorTelegramId) {
            $m = new \ReflectionMethod($service, 'resolveBusinessForChat');
            $m->setAccessible(true);

            return $businessId === null
                ? $m->invoke($service, $operatorTelegramId)
                : $m->invoke($service, $operatorTelegramId, $businessId);
        };

        $bot = app(TelegramBotService::class)->withBot('123456:test-token', [$operatorTelegramId], $second->id);
        $this->assertSame($second->id, $resolve($bot, null)->id);

        $handler = app(\App\Services\Telegram\CommandHandler::class);
        $this->assertSame($second->id, $resolve($handler, $second->id)->id);
        $this->assertSame($first->id, $resolve($handler, $first->id)->id);
    }

    public function test_a_listed_user_is_not_refused(): void
    {
        // Checked at the authorisation decision itself: letting a listed user through runs the
        // real command pipeline, which is not what this test is about.
        $bot = app(TelegramBotService::class)->withBot('123456:test-token', [555], 'biz-1');

        $m = new \ReflectionMethod($bot, 'isAuthorised');
        $m->setAccessible(true);

        $this->assertTrue($m->invoke($bot, 555));
        $this->assertFalse($m->invoke($bot, 556));
    }
}
