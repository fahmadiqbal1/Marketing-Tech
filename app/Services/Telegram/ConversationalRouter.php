<?php

namespace App\Services\Telegram;

use App\Services\AI\AnthropicService;
use Illuminate\Support\Facades\Log;

/**
 * Classifies free-form messages from a Telegram user into a structured intent.
 *
 * Two layers:
 *  1. Fast deterministic match — "help", "status", obvious commands.
 *  2. LLM fallback (Anthropic JSON mode) — for ambiguous phrasing,
 *     multilingual, and creation-oriented intents.
 *
 * Returns a normalized intent payload that TelegramBotService dispatches.
 * If confidence is low, returns an 'unclear' intent and the bot asks back.
 *
 * Supported intents:
 *   help              — list capabilities
 *   status            — show current jobs/workflows for this business
 *   list_pending      — show calendar entries awaiting approval
 *   approve           — approve a calendar entry (args.calendar_id or args.reference)
 *   reject            — reject a calendar entry
 *   cancel_job        — cancel a running agent job (args.job_id)
 *   schedule_post     — create a calendar entry for a future post (args.platform, args.when_iso, args.brief)
 *   create_content    — generic content creation; falls through to AgentOrchestrator
 *   unclear           — ask the user to rephrase
 */
class ConversationalRouter
{
    public function __construct(private readonly AnthropicService $anthropic) {}

    public function classify(string $text, array $context = []): array
    {
        $text = trim($text);

        // ── Layer 1: deterministic fast-path ──────────────────────────────
        $lower = mb_strtolower($text);

        if ($lower === 'help' || $lower === '?' || $lower === 'h' || $lower === '/help' || $lower === 'menu') {
            return $this->wrap('help', [], 1.0, 'deterministic');
        }
        if (in_array($lower, ['status', 'jobs', '/status', '/jobs', 'what\'s running', 'whats running'], true)) {
            return $this->wrap('status', [], 1.0, 'deterministic');
        }
        if (in_array($lower, ['pending', 'inbox', '/inbox', 'pending approvals', 'what needs approval'], true)) {
            return $this->wrap('list_pending', [], 1.0, 'deterministic');
        }

        // ── Layer 2: LLM classifier ───────────────────────────────────────
        try {
            return $this->llmClassify($text, $context);
        } catch (\Throwable $e) {
            Log::warning('[ConversationalRouter] LLM classify failed; falling back to create_content', [
                'text'  => mb_substr($text, 0, 100),
                'error' => $e->getMessage(),
            ]);
            // Safe fallback: treat as content request, let the agent layer handle it.
            return $this->wrap('create_content', ['instruction' => $text], 0.4, 'fallback');
        }
    }

    private function llmClassify(string $text, array $context): array
    {
        $businessName = $context['business_name'] ?? 'this business';
        // Bind to the tenant so AnthropicService uses their saved key (webhook
        // has no auth context — without this we'd fall back to env defaults).
        if (! empty($context['business_id'])) {
            $this->anthropic->forBusiness($context['business_id']);
        }

        $system = <<<SYS
You classify Telegram messages from the owner of {$businessName}'s marketing system into a structured intent.

Available intents:
- help              : owner wants to know what the bot can do
- status            : "what's running" / "show me jobs" — current agent jobs/workflows
- list_pending      : show drafts/calendar entries awaiting approval
- approve           : approve a specific draft. args.reference = the post ID, calendar ID,
                      or natural reference like "the instagram one" / "post 5"
- reject            : reject a specific draft (same args shape)
- cancel_job        : cancel a running job. args.reference = the job ID or recent reference
- schedule_post     : "post about X on Friday at 9am". args: platform (one of: linkedin,
                      facebook, instagram, twitter, tiktok, youtube, or 'all'), when_iso (best
                      effort ISO 8601 in UTC; null if unclear), brief (the topic)
- create_content    : generic "draft me a post" / "write something about X" — falls through
                      to the AI agents
- onboarding        : owner wants to set up / complete their business profile, asks "what
                      info do you need", "let's finish onboarding", "what do you still need
                      from me", or is answering profile-setup questions
- chat              : a genuine question or conversation — about their business, marketing
                      strategy, what the system knows/can do, how something works, advice,
                      etc. ANYTHING that deserves a real intelligent answer rather than an
                      action. Prefer this over 'unclear' whenever the message is a sensible
                      question or statement.
- unclear           : truly unintelligible / empty / random — use this RARELY

The owner may write in English, Urdu, Roman Urdu, or a mix.

You may be given the recent conversation for context. Use it to resolve short or
referential messages ("yes", "do it", "the second one", "the instagram one",
"go ahead") against what was just discussed — classify the FOLLOW-UP as the
action it confirms, and reflect your certainty in `confidence`. If a short reply
has no clear referent in the conversation, prefer 'chat' and a low confidence.

Return ONLY a JSON object: {"intent": "...", "args": {...}, "confidence": 0.0-1.0}
SYS;

        $recent      = trim((string) ($context['recent'] ?? ''));
        $convoBlock  = $recent !== '' ? "Recent conversation (oldest first):\n{$recent}\n\n" : '';
        $userContent = $convoBlock
            . "Latest message to classify:\n\"{$text}\"\n\n"
            . "Classify the latest message, resolving any references against the recent conversation.";

        $resp = $this->anthropic->chat(
            messages: [
                ['role' => 'user', 'content' => $userContent],
            ],
            model: 'claude-haiku-4-5-20251001',
            systemPrompt: $system,
            maxTokens: 200,
            temperature: 0.0,
            jsonSchema: [
                'name' => 'intent_classification',
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'intent' => [
                            'type' => 'string',
                            'enum' => ['help', 'status', 'list_pending', 'approve', 'reject',
                                       'cancel_job', 'schedule_post', 'create_content',
                                       'onboarding', 'chat', 'unclear'],
                        ],
                        'args' => ['type' => 'object'],
                        'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                    ],
                    'required' => ['intent', 'confidence'],
                    'additionalProperties' => false,
                ],
            ],
        );

        $intent     = $resp['intent']     ?? 'create_content';
        $args       = $resp['args']       ?? [];
        $confidence = (float) ($resp['confidence'] ?? 0.5);

        // For create_content, always include the original text as instruction.
        if ($intent === 'create_content' && empty($args['instruction'])) {
            $args['instruction'] = $text;
        }

        return $this->wrap($intent, $args, $confidence, 'llm');
    }

    private function wrap(string $intent, array $args, float $confidence, string $source): array
    {
        return [
            'intent'     => $intent,
            'args'       => $args,
            'confidence' => $confidence,
            'source'     => $source,
        ];
    }
}
