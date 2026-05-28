<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Short-term conversational memory for the Telegram bot. Records each turn
 * (owner + bot) and returns the recent window so LLM calls have context —
 * the bot stops "forgetting" what was just said.
 *
 * Deliberately lightweight: a flat table, rolling window by recency. Long-term
 * facts still live in BusinessProfile; durable preferences in the ReasoningBank.
 * This is the working-memory layer between them.
 */
class ConversationMemory
{
    /** How many recent turns to feed back into prompts. */
    public const WINDOW = 12;

    public function remember(?string $businessId, int $chatId, string $role, string $content): void
    {
        $content = trim($content);
        if ($content === '') return;
        try {
            DB::table('conversation_messages')->insert([
                'id'          => (string) Str::uuid(),
                'business_id' => $businessId,
                'chat_id'     => $chatId,
                'role'        => in_array($role, ['user', 'assistant'], true) ? $role : 'user',
                'content'     => Str::limit($content, 4000, ''),
                'created_at'  => now(),
            ]);
        } catch (\Throwable $e) {
            Log::info('[ConversationMemory] remember skipped: ' . $e->getMessage());
        }
    }

    /**
     * Recent turns as an OpenAI/Anthropic-style messages array (oldest first),
     * ready to prepend before the current user message.
     *
     * @return array<int, array{role: string, content: string}>
     */
    public function recentMessages(int $chatId, int $limit = self::WINDOW): array
    {
        try {
            $rows = DB::table('conversation_messages')
                ->where('chat_id', $chatId)
                ->orderByDesc('created_at')
                ->limit($limit)
                ->get(['role', 'content']);
            return $rows->reverse()->map(fn ($r) => [
                'role'    => $r->role === 'assistant' ? 'assistant' : 'user',
                'content' => $r->content,
            ])->values()->all();
        } catch (\Throwable $e) {
            Log::info('[ConversationMemory] recall skipped: ' . $e->getMessage());
            return [];
        }
    }

    /** Plain-text transcript of recent turns — for prompts that take a string. */
    public function recentTranscript(int $chatId, int $limit = self::WINDOW): string
    {
        $msgs = $this->recentMessages($chatId, $limit);
        return collect($msgs)
            ->map(fn ($m) => ($m['role'] === 'assistant' ? 'Assistant' : 'Owner') . ': ' . $m['content'])
            ->implode("\n");
    }
}
