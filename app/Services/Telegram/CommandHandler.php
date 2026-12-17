<?php

namespace App\Services\Telegram;

use App\Agents\AgentOrchestrator;
use App\Models\AgentJob;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CommandHandler
{
    public function __construct(
        private readonly AgentOrchestrator $orchestrator,
    ) {}

    private function bot(): TelegramBotService
    {
        return app(TelegramBotService::class);
    }

    public function handle(string $text, array $message, int $chatId, int $userId, ?string $businessId = null): void
    {
        // Extract command and args — strip @BotName suffix
        $parts   = explode(' ', trim($text), 2);
        $command = strtolower(explode('@', $parts[0])[0]);
        $args    = $parts[1] ?? '';

        match ($command) {
            '/start'     => $this->handleStart($chatId),
            '/help'      => $this->handleHelp($chatId),
            '/status'    => $this->handleStatus($chatId),
            '/jobs'      => $this->handleJobs($chatId),
            '/campaign'  => $this->handleCampaign($args, $chatId, $userId),
            '/content'   => $this->handleContent($args, $chatId, $userId),
            '/media'     => $this->handleMedia($args, $chatId, $userId),
            '/hire'      => $this->handleHire($args, $chatId, $userId),
            '/growth'    => $this->handleGrowth($args, $chatId, $userId),
            '/knowledge' => $this->handleKnowledge($args, $chatId, $userId),
            '/agent'     => $this->handleAgent($args, $chatId, $userId),
            '/cancel'    => $this->handleCancel($args, $chatId),
            '/logs'      => $this->handleLogs($chatId),
            '/profile'   => $this->handleProfile($chatId, $businessId),
            default      => $this->bot()->sendMessage($chatId, "❓ Unknown command. Use /help to see available commands."),
        };
    }

    private function handleStart(int $chatId): void
    {
        $this->bot()->sendMessage($chatId, <<<MSG
🤖 *Autonomous Business Operations Platform*

I automate your business operations. I can handle:

📣 *Marketing* — campaigns, email, ads, A/B tests
✍️ *Content* — blog posts, social media, ad copy
🎬 *Media* — video/image processing, OCR
👥 *Hiring* — CV screening, outreach, pipeline
📊 *Growth* — experiments, analytics, reports
🧠 *Knowledge* — store and retrieve business intelligence

Use /help to see all commands, or just type a natural language instruction.
MSG
        );
    }

    private function handleHelp(int $chatId): void
    {
        $commands = config('agents.telegram.commands', []);
        $lines    = ["*Available Commands:*\n"];
        foreach ($commands as $cmd => $desc) {
            $lines[] = "`{$cmd}` — {$desc}";
        }
        $lines[] = "\nOr just type a task in plain English — I'll route it automatically.";
        $this->bot()->sendMessage($chatId, implode("\n", $lines));
    }

    private function handleStatus(int $chatId): void
    {
        $pendingCount  = AgentJob::where('status', 'pending')->count();
        $runningCount  = AgentJob::where('status', 'running')->count();
        $failedCount   = AgentJob::where('status', 'failed')
            ->where('created_at', '>=', now()->subDay())
            ->count();
        $completedToday = AgentJob::where('status', 'completed')
            ->whereDate('completed_at', today())
            ->count();

        $horizonStatus = $this->getHorizonStatus();

        $this->bot()->sendMessage($chatId, <<<MSG
📊 *System Status*

*Queue Health:* {$horizonStatus}
⏳ Pending jobs: {$pendingCount}
▶️ Running jobs: {$runningCount}
✅ Completed today: {$completedToday}
❌ Failed (24h): {$failedCount}

*Infrastructure:*
🔴 Redis: {$this->pingRedis()}
🟢 Postgres: {$this->pingPostgres()}

Use /jobs to see active job details.
MSG
        );
    }

    private function handleJobs(int $chatId): void
    {
        $jobs = AgentJob::whereIn('status', ['pending', 'running'])
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get();

        if ($jobs->isEmpty()) {
            $this->bot()->sendMessage($chatId, '✅ No active jobs.');
            return;
        }

        $lines = ["*Active Jobs:*\n"];
        foreach ($jobs as $job) {
            $icon = $job->status === 'running' ? '▶️' : '⏳';
            $lines[] = "{$icon} `{$job->id}` — {$job->agent_type}: {$job->short_description}";
            $lines[] = "   Started: {$job->created_at->diffForHumans()}";
        }

        $buttons = $jobs->map(fn($j) => [
            ['text' => "Cancel {$j->id}", 'callback_data' => "cancel_job:{$j->id}"],
        ])->toArray();

        $this->bot()->sendMessage($chatId, implode("\n", $lines), $this->bot()->inlineKeyboard($buttons));
    }

    private function handleCampaign(string $args, int $chatId, int $userId): void
    {
        if (empty($args)) {
            $this->bot()->sendMessage($chatId, <<<MSG
📣 *Campaign Manager*

Usage: `/campaign <instruction>`

Examples:
• `/campaign Create email campaign for product launch next Monday`
• `/campaign Analyse performance of last 30 days campaigns`
• `/campaign Generate A/B test subject lines for newsletter`
MSG
            );
            return;
        }

        $this->dispatchToAgent('marketing', $args, $chatId, $userId);
    }

    private function handleContent(string $args, int $chatId, int $userId): void
    {
        if (empty($args)) {
            $this->bot()->sendMessage($chatId, <<<MSG
✍️ *Content Generator*

Usage: `/content <instruction>`

Examples:
• `/content Write LinkedIn post about our Q3 results`
• `/content Generate 5 Twitter thread ideas about AI`
• `/content Create product description for new SaaS feature`
MSG
            );
            return;
        }

        $this->dispatchToAgent('content', $args, $chatId, $userId);
    }

    private function handleMedia(string $args, int $chatId, int $userId): void
    {
        if (empty($args)) {
            $this->bot()->sendMessage($chatId, <<<MSG
🎬 *Media Processor*

Usage: `/media <instruction>` then attach a file

Examples:
• `/media Transcode to web-optimised MP4` (then send video)
• `/media Extract text from PDF` (then send document)
• `/media Resize to 1200x630 for social` (then send image)
MSG
            );
            return;
        }

        $this->dispatchToAgent('media', $args, $chatId, $userId);
    }

    private function handleHire(string $args, int $chatId, int $userId): void
    {
        if (empty($args)) {
            $this->bot()->sendMessage($chatId, <<<MSG
👥 *Hiring Pipeline*

Usage: `/hire <instruction>`

Examples:
• `/hire Score attached CV for Senior Backend Engineer role`
• `/hire Draft outreach email for top 5 candidates`
• `/hire Show pipeline summary for all open roles`
• `/hire Create job description for Product Manager`
MSG
            );
            return;
        }

        $this->dispatchToAgent('hiring', $args, $chatId, $userId);
    }

    private function handleGrowth(string $args, int $chatId, int $userId): void
    {
        if (empty($args)) {
            $this->bot()->sendMessage($chatId, <<<MSG
📊 *Growth Engine*

Usage: `/growth <instruction>`

Examples:
• `/growth Create experiment: onboarding flow A/B test`
• `/growth Analyse conversion funnel last 30 days`
• `/growth What experiments are currently running?`
• `/growth Weekly growth report`
MSG
            );
            return;
        }

        $this->dispatchToAgent('growth', $args, $chatId, $userId);
    }

    private function handleKnowledge(string $args, int $chatId, int $userId): void
    {
        if (empty($args)) {
            $this->bot()->sendMessage($chatId, <<<MSG
🧠 *Knowledge Base*

Usage: `/knowledge <query or instruction>`

Examples:
• `/knowledge What is our brand voice guidelines?`
• `/knowledge Store: Our ICP is B2B SaaS companies 50-500 employees`
• `/knowledge Find all documents about pricing strategy`
MSG
            );
            return;
        }

        $this->dispatchToAgent('knowledge', $args, $chatId, $userId);
    }

    private function handleAgent(string $args, int $chatId, int $userId): void
    {
        if (empty($args)) {
            $this->bot()->sendMessage($chatId, 'Usage: `/agent <free-form task description>`');
            return;
        }

        $this->orchestrator->dispatchFromTelegram(
            instruction: $args,
            chatId:      $chatId,
            userId:      $userId,
            messageId:   null,
        );
    }

    private function handleCancel(string $args, int $chatId): void
    {
        $jobId = trim($args);
        if (empty($jobId)) {
            $this->bot()->sendMessage($chatId, 'Usage: `/cancel <job_id>`');
            return;
        }
        $this->cancelJob($jobId, $chatId);
    }

    public function cancelJob(string $jobId, int $chatId): void
    {
        $job = AgentJob::find($jobId);
        if (! $job) {
            $this->bot()->sendMessage($chatId, "❌ Job `{$jobId}` not found.");
            return;
        }

        if ($job->status === 'completed') {
            $this->bot()->sendMessage($chatId, "✅ Job `{$jobId}` already completed.");
            return;
        }

        $job->update(['status' => 'cancelled']);
        $this->bot()->sendMessage($chatId, "🛑 Job `{$jobId}` cancelled.");
    }

    public function confirmAndRun(string $payload, int $chatId, int $userId): void
    {
        $this->orchestrator->dispatchFromTelegram(
            instruction: base64_decode($payload),
            chatId:      $chatId,
            userId:      $userId,
            messageId:   null,
        );
    }

    public function viewResult(string $jobId, int $chatId): void
    {
        $job = AgentJob::find($jobId);
        if (! $job || empty($job->result)) {
            $this->bot()->sendMessage($chatId, "Result not found for job `{$jobId}`.");
            return;
        }

        $this->bot()->sendMessage($chatId, substr($job->result, 0, 4000));
    }

    private function handleLogs(int $chatId): void
    {
        $recentErrors = AgentJob::where('status', 'failed')
            ->orderBy('updated_at', 'desc')
            ->limit(5)
            ->get(['id', 'agent_type', 'error_message', 'updated_at']);

        if ($recentErrors->isEmpty()) {
            $this->bot()->sendMessage($chatId, '✅ No recent errors.');
            return;
        }

        $lines = ["🔴 *Recent Errors:*\n"];
        foreach ($recentErrors as $job) {
            $lines[] = "`{$job->id}` [{$job->agent_type}] {$job->updated_at->diffForHumans()}";
            $lines[] = "   " . Str::limit($job->error_message, 100);
        }

        $this->bot()->sendMessage($chatId, implode("\n", $lines));
    }

    private function dispatchToAgent(string $agentType, string $instruction, int $chatId, int $userId): void
    {
        $this->bot()->sendTypingIndicator($chatId);
        $this->bot()->sendMessage($chatId, "⚡ Dispatching to {$agentType} agent...");

        $this->orchestrator->dispatch(
            agentType:   $agentType,
            instruction: $instruction,
            chatId:      $chatId,
            userId:      $userId,
        );
    }

    private function getHorizonStatus(): string
    {
        try {
            $status = app(\Laravel\Horizon\Contracts\MasterSupervisorRepository::class)->all();
            return empty($status) ? '🔴 Offline' : '🟢 Running';
        } catch (\Throwable) {
            return '⚠️ Unknown';
        }
    }

    private function pingRedis(): string
    {
        try {
            \Illuminate\Support\Facades\Redis::ping();
            return '🟢 Connected';
        } catch (\Throwable) {
            return '🔴 Disconnected';
        }
    }

    private function pingPostgres(): string
    {
        try {
            \Illuminate\Support\Facades\DB::select('SELECT 1');
            return '🟢 Connected';
        } catch (\Throwable) {
            return '🔴 Disconnected';
        }
    }

    // ── Business Awareness — /profile command ───────────────────────────
    private function handleProfile(int $chatId, ?string $businessId = null): void
    {
        $business = $this->resolveBusinessForChat($chatId, $businessId);
        if (! $business) {
            $this->bot()->sendMessage($chatId, '⚠️ No business associated with this chat.');
            return;
        }

        $profileSvc = app(\App\Services\BusinessProfileService::class);
        $profile    = $profileSvc->for($business);
        $open       = \App\Models\BusinessQuestion::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->whereNull('answered_at')
            ->orderByDesc('priority')
            ->limit(5)
            ->get(['dimension', 'question']);

        $bar     = $this->confidenceBar($profile->overall_confidence);
        $scores  = (array) $profile->confidence_by_dimension;
        $dimList = [];
        foreach (\App\Models\BusinessProfile::DIMENSION_WEIGHTS as $dim => $w) {
            $score      = (int) ($scores[$dim] ?? 0);
            $emoji      = $score >= 80 ? '🟢' : ($score >= 50 ? '🟡' : '🔴');
            $dimList[]  = "{$emoji} `" . str_pad($dim, 20) . "` {$score}%";
        }

        $text = "*Business Awareness — {$business->name}*\n\n"
              . "Overall: {$bar} *{$profile->overall_confidence}%*\n\n"
              . "*By dimension:*\n" . implode("\n", $dimList);

        if ($open->isNotEmpty()) {
            $text .= "\n\n*Next questions ({$open->count()} open):*\n";
            foreach ($open as $i => $q) {
                $n = $i + 1;
                $text .= "{$n}. _({$q->dimension})_ {$q->question}\n";
            }
            $text .= "\nReply to any question I send (text, photo, voice) — I'll keep asking until we hit 90%.";
        } else {
            if ($profile->overall_confidence >= 90) {
                $text .= "\n\n✅ *Profile complete enough for autonomous content generation.*";
            } else {
                $text .= "\n\n_Generating next questions… check back in 30 seconds._";
                \App\Jobs\AssessBusinessProfileJob::dispatch($business->id);
            }
        }

        $this->bot()->sendMessage($chatId, $text, [], 'Markdown');

        // If there are open questions and none have been asked yet, kick off
        // the asker so the owner can start answering right away.
        if ($open->isNotEmpty()) {
            \App\Jobs\AskNextBusinessQuestionJob::dispatch($business->id);
        }
    }

    /**
     * Confidence bar like [█████░░░░░] for visual progress.
     */
    private function confidenceBar(int $pct): string
    {
        $filled = (int) round($pct / 10);
        return '`[' . str_repeat('█', $filled) . str_repeat('░', 10 - $filled) . ']`';
    }

    /**
     * Resolve which Business a Telegram chat belongs to. When the caller knows the business (the
     * bot that received the message is bound to one) that business wins; scanning
     * businesses.settings.telegram_allowed_chat_ids is only the fallback, and with one operator id
     * listed under several clients it would pick whichever comes first.
     */
    private function resolveBusinessForChat(int $chatId, ?string $businessId = null): ?\App\Models\Business
    {
        if ($businessId) {
            return \App\Models\Business::find($businessId);
        }

        return \App\Models\Business::all()->first(function ($b) use ($chatId) {
            $allowed = (array) ($b->settings['telegram_allowed_chat_ids'] ?? []);
            return in_array($chatId, array_map('intval', $allowed), true);
        });
    }

    /**
     * Detect if an incoming Telegram message is a reply to an open business
     * question and, if so, ingest it. Called from TelegramBotService before
     * the normal command-routing path so question answers don't fall through
     * to "unknown command".
     *
     * Returns true if the message was consumed as an answer.
     */
    public function tryIngestQuestionAnswer(array $message, int $chatId, ?string $businessId = null): bool
    {
        $business = $this->resolveBusinessForChat($chatId, $businessId);
        if (! $business) return false;

        $replyTo  = $message['reply_to_message']['message_id'] ?? null;
        $text     = trim((string) ($message['text'] ?? $message['caption'] ?? ''));

        // Find the matching open question — by reply_to_message link if
        // available, else by "most recently asked, still open" heuristic.
        $q = null;
        if ($replyTo) {
            $q = \App\Models\BusinessQuestion::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->where('telegram_message_id', (int) $replyTo)
                ->whereNull('answered_at')
                ->first();
        }
        if (! $q) {
            $q = \App\Models\BusinessQuestion::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->whereNotNull('asked_at')
                ->whereNull('answered_at')
                ->where('asked_at', '>=', now()->subHours(2))
                ->orderByDesc('asked_at')
                ->first();
        }
        if (! $q) return false;

        // Download + ingest any attached media. Each becomes a BusinessMediaAsset
        // (Claude Vision description, tags, enhanced + cutout versions) via
        // IngestBusinessMediaJob.
        //
        // CRITICAL: use the TENANT-bound bot (the file was sent to the business's
        // own bot — getFile with the global/default token 404s). Resolve it from
        // the business + its stored token, same as AskNextBusinessQuestionJob.
        $attachments = [];
        try {
            $bot = app(TelegramBotService::class)->forBusiness($business, app(\App\Services\ApiCredentialService::class));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[BusinessProfile] no tenant bot for media ingest: ' . $e->getMessage());
            $bot = $this->bot();
        }

        $downloadAndQueue = function (string $fileId, string $ext, string $mediaType) use ($bot, $q, $text) {
            $key = $bot->downloadTelegramMedia($fileId, $ext);
            if (! $key) return null;
            \App\Jobs\IngestBusinessMediaJob::dispatch(
                businessId:       $q->business_id,
                storageKey:       $key,
                mediaType:        $mediaType,
                ownerCaption:     $text ?: null,
                linkedQuestionId: $q->id,
                source:           'telegram',
            );
            return ['type' => $mediaType, 'storage_key' => $key];
        };

        if (! empty($message['photo'])) {
            if ($a = $downloadAndQueue(end($message['photo'])['file_id'], 'jpg', 'image')) $attachments[] = $a;
        }
        if (! empty($message['video'])) {
            if ($a = $downloadAndQueue($message['video']['file_id'], 'mp4', 'video')) $attachments[] = $a;
        }
        if (! empty($message['voice'])) {
            if ($a = $downloadAndQueue($message['voice']['file_id'], 'ogg', 'audio')) $attachments[] = $a;
        }

        $hasMedia = ! empty($attachments);
        if ($text === '' && ! $hasMedia) return false;

        $profileSvc = app(\App\Services\BusinessProfileService::class);

        // Media with no text. The photos are ALWAYS ingested + understood (they
        // fill premises/visual dimensions via Vision). They only count as the
        // ANSWER to the current question if that question actually asked for a
        // photo/logo/upload of this kind — otherwise we acknowledge them and
        // keep the current question open (with a skip option), instead of
        // wrongly marking an unrelated question answered.
        if ($hasMedia && $text === '') {
            if ($this->questionWantsMedia($q)) {
                $profileSvc->applyAnswer($q, '[provided ' . count($attachments) . ' file(s)]', $attachments);
                $bot->sendMessage($chatId, '✓ Got your ' . count($attachments) . ' file(s) — exactly what I needed. Studying them now.');
            } else {
                $bot->sendMessage(
                    $chatId,
                    "✓ Got your " . count($attachments) . " photo(s) — analysing them now; they fill in your premises & visual setup.\n\n"
                    . "Back to my question:\n*{$q->question}*\n\n_Reply with an answer, or say *skip* if it doesn't apply yet._",
                    [],
                    'Markdown'
                );
            }
            return true;
        }

        // Text present → understand the INTENT instead of blindly treating it as
        // an answer. Could be: answering, skipping, asking us back, or unclear.
        $decision = $this->classifyOnboardingReply($q, $text);
        $intent   = $decision['intent'] ?? 'answer';

        if ($intent === 'answer') {
            $profileSvc->applyAnswer($q, $decision['extracted_answer'] ?: $text, $attachments);
            $bot->sendMessage($chatId, $decision['reply'] ?: '✓ Noted.');
        } elseif ($intent === 'skip') {
            // Owner can't/won't answer (pre-launch, no staff, not applicable).
            // Mark it addressed so the assessor stops re-asking, and move on.
            $profileSvc->applyAnswer($q, 'N/A — owner skipped (not applicable right now)', $attachments);
            $bot->sendMessage($chatId, $decision['reply'] ?: "No problem — skipping that one. Next question coming up.");
        } else {
            // asking_us / unclear → answer them, keep THIS question open.
            $suffix = $hasMedia ? "\n\n_(Your file was saved and analysed too.)_" : '';
            $bot->sendMessage($chatId, ($decision['reply'] ?: 'Happy to clarify — tell me a bit more?') . $suffix);
        }
        return true;
    }

    /** Does the current question ask the owner to send a photo/logo/video? */
    private function questionWantsMedia(\App\Models\BusinessQuestion $q): bool
    {
        return (bool) preg_match('/\b(photo|pic|picture|snap|image|logo|screenshot|upload|send (me )?(a|the|your)?\s*(photo|pic|image|logo))\b/i', $q->question);
    }

    /**
     * Decide whether an onboarding reply answers our question or is the owner
     * talking back (asking, clarifying, picking which to do first). Returns a
     * natural conversational reply either way. Uses the cheap AI tier.
     *
     * @return array{intent: string, extracted_answer: string|null, reply: string}
     */
    private function classifyOnboardingReply(\App\Models\BusinessQuestion $q, string $text): array
    {
        try {
            $ai = app(\App\Services\AI\AiTierService::class)->forBusiness($q->business_id);
            $business = \App\Models\Business::find($q->business_id);
            $system = <<<SYS
You are a warm, sharp marketing strategist onboarding a business owner over
Telegram chat — talk like a smart human colleague, never like a form or a bot.

We asked the owner this question:
"{$q->question}"
(Why we asked: {$q->why_we_ask})

Classify their reply:
- "answer"     → they actually answered our question (even partially).
- "skip"       → they can't or don't want to answer THIS question right now
                 (e.g. "skip", "not yet", "no one yet", "we're pre-launch",
                 "N/A", "don't have that", "no staff yet", "later"). Honour it.
- "asking_us"  → they're asking US something back, pushing back, or unsure
                 which question to tackle first.
- "unclear"    → can't tell / off-topic / greeting.

Rules for your `reply` (always conversational, 1-3 sentences, warm, concise):
- If answer: give a brief genuine acknowledgement that shows you understood
  the substance (reference what they said). Do NOT say "ok got it" generically.
- If skip: warmly confirm we're skipping it and moving on — no pressure.
- If asking_us: actually ANSWER their question helpfully, THEN gently restate
  what we still need from them. Never ignore their question.
- If unclear: kindly steer back, restating our question in plainer words.
- Never send more than one question of our own at a time.

Also extract `durable_lesson`: if the owner expressed a lasting PREFERENCE,
CORRECTION, or instruction about how the system should behave or about their
business that we should remember forever (e.g. "we're regulated by PMC not CQC",
"always keep captions under 100 words", "never use stock-photo clichés"), write
it as one imperative sentence. If there's nothing durable to remember, return null.

Business: {$business?->name}.
Return via the structured tool.
SYS;

            $schema = [
                'name'   => 'onboarding_reply_decision',
                'schema' => [
                    'type'                 => 'object',
                    'additionalProperties' => false,
                    'properties'           => [
                        'intent'           => ['type' => 'string', 'enum' => ['answer', 'skip', 'asking_us', 'unclear']],
                        'extracted_answer' => ['type' => ['string', 'null']],
                        'reply'            => ['type' => 'string'],
                        'durable_lesson'   => ['type' => ['string', 'null']],
                    ],
                    'required'             => ['intent', 'extracted_answer', 'reply', 'durable_lesson'],
                ],
            ];

            $resp = $ai->chat(
                tier:         'cheap',
                messages:     [['role' => 'user', 'content' => "Owner's reply:\n\"\"\"\n{$text}\n\"\"\"" ]],
                systemPrompt: $system,
                maxTokens:    500,
                temperature:  null,
                jsonSchema:   $schema,
            );

            // Capture any durable preference/correction into the ReasoningBank.
            if (! empty($resp['durable_lesson'])) {
                try {
                    app(\App\Services\LessonService::class)->record(
                        businessId: $q->business_id,
                        signalType: 'owner_feedback',
                        title:      Str::limit($resp['durable_lesson'], 60),
                        lesson:     $resp['durable_lesson'],
                        tags:       ['onboarding', $q->dimension],
                    );
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('[Onboarding] lesson capture failed: ' . $e->getMessage());
                }
            }

            return [
                'intent'           => $resp['intent']           ?? 'answer',
                'extracted_answer' => $resp['extracted_answer'] ?? null,
                'reply'            => $resp['reply']             ?? '',
            ];
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[Onboarding] classify failed, treating as answer: ' . $e->getMessage());
            // Fail safe: treat as a plain answer so we never lose the owner's input.
            return ['intent' => 'answer', 'extracted_answer' => $text, 'reply' => '✓ Noted.'];
        }
    }
}
