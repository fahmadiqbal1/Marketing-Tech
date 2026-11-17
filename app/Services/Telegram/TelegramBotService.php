<?php

namespace App\Services\Telegram;

use App\Agents\AgentOrchestrator;
use App\Agents\StrategicAgent;
use App\Jobs\AskNextBusinessQuestionJob;
use App\Jobs\AssessBusinessProfileJob;
use App\Jobs\IngestUrlJob;
use App\Jobs\ProcessCampaignRequest;
use App\Jobs\ProcessHiringRequest;
use App\Models\AgentJob;
use App\Models\Business;
use App\Models\BusinessQuestion;
use App\Models\ContentCalendar;
use App\Models\PatientEnquiry;
use App\Models\SystemEvent;
use App\Services\AI\AiTierService;
use App\Services\AI\OpenAIService;
use App\Services\ApiCredentialService;
use App\Services\BusinessProfileService;
use App\Services\Campaign\CampaignApprovalService;
use App\Services\Content\CalendarApprovalService;
use App\Services\ConversationMemory;
use App\Services\Geo\GeocodingService;
use App\Services\Hiring\HiringApprovalService;
use App\Services\LessonService;
use Carbon\Carbon;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class TelegramBotService
{
    private string $token;

    private string $apiBase;

    private array $allowedUsers;

    private array $allowedGroupUsers;

    private ?string $businessId = null;

    /** Working media disk, resolved once (MinIO → default). Avoids throwing on every upload. */
    private ?Filesystem $mediaDiskCache = null;

    public function __construct(
        private readonly AgentOrchestrator $orchestrator,
        private readonly CommandHandler $commandHandler,
        private readonly OpenAIService $openai,
        private readonly CampaignApprovalService $approvalService,
        private readonly HiringApprovalService $hiringApproval,
        private readonly ConversationalRouter $router,
    ) {
        // Defaults from global config — used when no business context is provided.
        // Tenant-aware callers should use withBot() / forBusiness() to bind a tenant.
        $this->token = config('agents.telegram.token') ?? '';
        $this->apiBase = "https://api.telegram.org/bot{$this->token}";
        $this->allowedUsers = config('agents.telegram.allowed_users', []);
        $this->allowedGroupUsers = config('agents.telegram.allowed_group_users', []);
    }

    /**
     * Return a clone of this service bound to a specific bot token / allowed users.
     * Use when handling a webhook for a specific business, or when sending from
     * a queue job that has a business context.
     */
    public function withBot(
        string $token,
        array $allowedUsers = [],
        ?string $businessId = null,
        array $allowedGroupUsers = [],
    ): self {
        $clone = clone $this;
        $clone->token = $token;
        $clone->apiBase = "https://api.telegram.org/bot{$token}";
        $clone->allowedUsers = $allowedUsers;
        $clone->allowedGroupUsers = $allowedGroupUsers;
        $clone->businessId = $businessId;

        return $clone;
    }

    /**
     * Convenience: build a tenant-bound instance from a Business model.
     * Looks up the bot token + allowed chat ids stored in the business settings + api_credentials.
     */
    public function forBusiness(Business $business, ApiCredentialService $credentials): self
    {
        $token = $credentials->retrieve('TELEGRAM_BOT_TOKEN', $business->id);
        if (empty($token)) {
            throw new \RuntimeException("Business {$business->slug} has no Telegram bot token configured.");
        }
        $allowed = (array) ($business->settings['telegram_allowed_chat_ids'] ?? []);
        $allowedGroupUsers = (array) ($business->settings['telegram_allowed_user_ids'] ?? []);

        return $this->withBot($token, $allowed, $business->id, $allowedGroupUsers);
    }

    /**
     * Currently bound business id (null when using global defaults).
     */
    public function getBusinessId(): ?string
    {
        return $this->businessId;
    }

    /**
     * Same as getBusinessId(), but refuses to hand back null. Use at every
     * point that dispatches client-visible work (a job, a DB write) so a
     * caller can never silently drop tenant identity — mirrors
     * ExecutionEnvelope::requireTenant()'s contract.
     */
    public function requireBusinessId(): string
    {
        if ($this->businessId === null) {
            throw new \DomainException(
                'TelegramBotService is not bound to a business — call forBusiness()/withBot() before '
                .'dispatching any client-visible work. The global-default instance has no tenant to carry.'
            );
        }

        return $this->businessId;
    }

    /**
     * The currently bound Business, resolved by primary key — not by scanning
     * every business's telegram_allowed_chat_ids again. By the time any code
     * inside this class runs, tenant identity was already established once,
     * at the webhook boundary (forBusiness()); re-deriving it via a full-table
     * chat-id scan downstream was exactly the redundant-resolution pattern
     * ADR-0001 (tenant execution envelope) calls out — carry identity, don't
     * re-resolve it.
     */
    public function getBusiness(): ?Business
    {
        return $this->businessId ? Business::find($this->businessId) : null;
    }

    /**
     * Whether this service currently has a usable bot token.
     */
    public function hasToken(): bool
    {
        return ! empty($this->token);
    }

    /**
     * Route a Telegram update to the appropriate handler.
     */
    public function handleUpdate(array $update): void
    {
        $message = $update['message'] ?? $update['edited_message'] ?? null;
        $callback = $update['callback_query'] ?? null;

        if ($callback) {
            $this->handleCallbackQuery($callback);

            return;
        }

        if (! $message) {
            return;
        }

        $chatId = $message['chat']['id'];
        $userId = $message['from']['id'];
        $text = $message['text'] ?? '';

        // /pair is the ONLY message an unauthorised chat may ever send — it's
        // how a chat becomes authorised in the first place (see
        // handlePairingAttempt()). Every other message from an unauthorised
        // chat still hits the allowlist gate below exactly as before.
        if (preg_match('/^\/pair(?:@\w+)?\b/i', trim($text))) {
            $this->handlePairingAttempt($chatId, $userId, trim($text));

            return;
        }

        // Enforce allowlist
        if (! $this->isAuthorised($chatId, $userId)) {
            $this->sendMessage($chatId, '⛔ Access denied. This chat is not authorised. If you\'re the owner, generate a pairing code from your dashboard (Settings → Telegram Bot) and send: /pair YOUR-CODE');
            Log::warning('Unauthorised Telegram access attempt', ['chat_id' => $chatId, 'user_id' => $userId]);

            return;
        }

        // Conversational memory — record the owner's turn (text or caption) so
        // the bot remembers context across messages.
        $inbound = trim((string) ($message['text'] ?? $message['caption'] ?? ''));
        if ($inbound !== '') {
            app(ConversationMemory::class)
                ->remember($this->businessId, $chatId, 'user', $inbound);
        }

        // Voice note → transcribe → hiring or campaign pipeline
        if (! empty($message['voice'])) {
            $transcript = $this->transcribeVoice($message['voice'], $chatId);
            if ($transcript) {
                if ($this->isHiringIntent($transcript)) {
                    $this->dispatchHiringRequest($chatId, $transcript);
                } else {
                    $this->dispatchCampaignRequest($chatId, $transcript, null, 'none');
                }
            }

            return;
        }

        // Audio document (mp3/ogg via document)
        if (! empty($message['document']) && str_starts_with($message['document']['mime_type'] ?? '', 'audio/')) {
            $transcript = $this->transcribeVoice($message['document'], $chatId);
            if ($transcript) {
                if ($this->isHiringIntent($transcript)) {
                    $this->dispatchHiringRequest($chatId, $transcript);
                } else {
                    $this->dispatchCampaignRequest($chatId, $transcript, null, 'none');
                }
            }

            return;
        }

        // Business Awareness FIRST — if the business is mid-onboarding (has an
        // open question recently asked, or this is a reply to a question), any
        // photo/video/text is profile data, NOT a campaign. Equipment photos,
        // setup videos, etc. get ingested + comprehended here. Must run BEFORE
        // the campaign photo/video handlers below or they'd hijack the media.
        if ($this->commandHandler->tryIngestQuestionAnswer($message, $chatId)) {
            return;
        }

        // Photo with caption → campaign pipeline
        if (! empty($message['photo'])) {
            $caption = $message['caption'] ?? 'Create a campaign from this image';
            $fileId = end($message['photo'])['file_id'];
            $mediaKey = $this->downloadTelegramMedia($fileId, 'jpg');
            $this->dispatchCampaignRequest($chatId, $caption, $mediaKey, 'image');

            return;
        }

        // Video with caption → campaign pipeline
        if (! empty($message['video'])) {
            $caption = $message['caption'] ?? 'Create a campaign from this video';
            $mediaKey = $this->downloadTelegramMedia($message['video']['file_id'], 'mp4');
            $this->dispatchCampaignRequest($chatId, $caption, $mediaKey, 'video');

            return;
        }

        // Document / photo upload (legacy non-campaign handler)
        if (! empty($message['document'])) {
            $this->handleFileUpload($message, $chatId, $userId);

            return;
        }

        if (empty($text)) {
            return;
        }

        // URL(s) shared → ingest + comprehend into the knowledge base / lessons.
        // Catches both "/learn <url>" and any bare URL pasted in chat. Runs
        // before campaign routing so links aren't treated as campaign briefs.
        if ($this->routeSharedUrls($text, $chatId)) {
            return;
        }

        // Route commands vs free-form messages
        if (str_starts_with($text, '/')) {
            $this->commandHandler->handle($text, $message, $chatId, $userId, $this);
        } else {
            // Free-form text → check if it looks like a campaign request, else fall through to agent
            $this->handleFreeText($text, $message, $chatId, $userId);
        }
    }

    /**
     * Detect URLs in a message and dispatch IngestUrlJob for each. Returns true
     * if the message was consumed as a learn-this-link request. Triggered by
     * "/learn <url> [why]" or by any message that is primarily URL(s).
     */
    private function routeSharedUrls(string $text, int $chatId): bool
    {
        $isLearnCmd = (bool) preg_match('#^/learn\b#i', $text);
        $body = $isLearnCmd ? trim(preg_replace('#^/learn\b#i', '', $text)) : $text;

        preg_match_all('#https?://[^\s]+#i', $body, $m);
        $urls = $m[0] ?? [];
        if (empty($urls)) {
            return false;
        }

        // Only auto-consume bare links if the message is mostly the link(s)
        // (avoid hijacking a campaign brief that happens to include a URL).
        $nonUrl = trim(preg_replace('#https?://[^\s]+#i', '', $body));
        if (! $isLearnCmd && mb_strlen($nonUrl) > 80) {
            return false;
        }

        $business = $this->getBusiness();
        if (! $business) {
            return false;
        }

        $purpose = $isLearnCmd && $nonUrl !== '' ? $nonUrl : null;
        foreach (array_slice($urls, 0, 5) as $url) {
            IngestUrlJob::dispatch($business->id, rtrim($url, '.,);'), $chatId, $purpose);
        }
        $n = min(count($urls), 5);
        $this->sendMessage($chatId, "🔎 Got {$n} link(s) — reading and learning from them now. I'll report what I find shortly.");

        return true;
    }

    /**
     * Handle inline keyboard callback queries.
     */
    private function handleCallbackQuery(array $callback): void
    {
        $chatId = $callback['message']['chat']['id'];
        $userId = $callback['from']['id'];
        $data = $callback['data'] ?? '';
        $messageId = $callback['message']['message_id'];

        // Answer the callback IMMEDIATELY so the Telegram client stops spinning
        // even if downstream logic later errors out. We can edit the message
        // after — but a hanging spinner means the user gets zero feedback.
        $this->answerCallbackQuery($callback['id']);

        Log::info('[TelegramBot] callback_query received', [
            'business_id' => $this->businessId,
            'user_id' => $userId,
            'data' => $data,
        ]);

        if (! $this->isAuthorised($chatId, $userId)) {
            $this->sendMessage($chatId, "⛔ This chat is not in this business's allowed list.");

            return;
        }

        // Calendar entry approvals: cal:action:uuid
        if (str_starts_with($data, 'cal:')) {
            [, $action, $entryId] = array_pad(explode(':', $data, 3), 3, '');
            $this->handleCalendarCallback($action, $entryId, $chatId, $messageId);

            return;
        }

        // Hiring approval callbacks: jobpost:action:uuid
        if (str_starts_with($data, 'jobpost:')) {
            [$_p, $action, $jobPostId] = array_pad(explode(':', $data, 3), 3, '');
            match ($action) {
                'approve' => $this->hiringApproval->approve($jobPostId, $chatId, $messageId),
                'regen' => $this->hiringApproval->regenerate($jobPostId, $chatId, $messageId),
                'edit' => $this->hiringApproval->requestEdit($jobPostId, $chatId, $messageId),
                'cancel' => $this->editMessage($chatId, $messageId, '❌ Job post cancelled.'),
                default => $this->sendMessage($chatId, 'Unknown hiring action.'),
            };

            return;
        }

        // Campaign approval callbacks use campaign:action:uuid format
        if (str_starts_with($data, 'campaign:')) {
            $parts = explode(':', $data, 3);
            $action = $parts[1] ?? '';
            $campaignId = $parts[2] ?? '';

            match ($action) {
                'approve' => $this->approvalService->approve($campaignId, $chatId, $messageId, $this->requireBusinessId()),
                'regen' => $this->approvalService->regenerate($campaignId, $chatId, $messageId, $this->requireBusinessId()),
                'edit' => $this->approvalService->requestEdit($campaignId, $chatId, $messageId, $this->requireBusinessId()),
                'cancel' => $this->editMessage($chatId, $messageId, '❌ Campaign cancelled.'),
                default => $this->sendMessage($chatId, 'Unknown campaign action.'),
            };

            return;
        }

        // Parse action:payload format (legacy callbacks)
        [$action, $payload] = array_pad(explode(':', $data, 2), 2, '');

        match ($action) {
            'cancel_job' => $this->commandHandler->cancelJob($payload, $chatId),
            'confirm_run' => $this->commandHandler->confirmAndRun($payload, $chatId, $userId),
            'view_result' => $this->commandHandler->viewResult($payload, $chatId),
            default => $this->sendMessage($chatId, 'Unknown action.'),
        };
    }

    /**
     * Handle uploaded files via Telegram.
     */
    private function handleFileUpload(array $message, int $chatId, int $userId): void
    {
        if (! $this->businessId) {
            $this->sendMessage($chatId, "⚠️ This chat isn't linked to a business yet — an operator needs to connect it first.");

            return;
        }

        $this->sendTypingIndicator($chatId);

        // Pick the file: document, video, or largest photo variant
        $file = $message['document'] ?? null;
        $kind = 'document';
        if (! $file && ! empty($message['video'])) {
            $file = $message['video'];
            $kind = 'video';
        }
        if (! $file && ! empty($message['photo'])) {
            $file = end($message['photo']);
            $kind = 'photo';
        }
        if (! $file) {
            return;
        }

        $fileId = $file['file_id'];
        $fileName = $file['file_name'] ?? "telegram_{$kind}_".substr($fileId, -10);
        $mimeType = $file['mime_type'] ?? ($kind === 'photo' ? 'image/jpeg' : ($kind === 'video' ? 'video/mp4' : 'application/octet-stream'));
        $caption = $message['caption'] ?? null;
        $sizeKb = isset($file['file_size']) ? round($file['file_size'] / 1024, 1) : null;

        // Download from Telegram and hand to the media pipeline (creates a MediaAsset
        // row under the current business, runs ClamAV + thumbnailing + OCR as configured).
        $job = $this->orchestrator->handleFileUpload(
            chatId: $chatId,
            userId: $userId,
            fileId: $fileId,
            fileName: $fileName,
            mimeType: $mimeType,
            caption: $caption,
            businessId: $this->businessId,
        );

        $sizeNote = $sizeKb !== null ? " ({$sizeKb} KB)" : '';
        $captionNote = $caption ? "\n_Caption:_ ".Str::limit($caption, 200) : '';

        $this->sendMessage(
            $chatId,
            "📥 *Got your {$kind}*{$sizeNote}.\n"
            ."Processing now (virus scan + thumbnail + storage). Job #{$job->id}.{$captionNote}\n\n"
            ."_To attach this to a draft, just send me the post idea — I'll use the latest media you've uploaded._",
            parseMode: 'Markdown',
        );
    }

    /**
     * Free-form text → hiring pipeline or agent orchestrator.
     */
    private function handleFreeText(string $text, array $message, int $chatId, int $userId): void
    {
        $this->sendTypingIndicator($chatId);

        // Strategic evaluation (non-disruptive: disabled when flag is off)
        $text = $this->applyStrategicLayer($text, $chatId, ['domain' => 'general']);
        if ($text === null) {
            return;
        }

        // Classify intent via ConversationalRouter (fast deterministic + LLM fallback).
        // Pass recent conversation so the router can resolve follow-ups like "yes,
        // do it" / "the second one" against what was just discussed.
        $context = [
            'business_id' => $this->businessId,
            'business_name' => $this->businessId
                ? optional(Business::find($this->businessId))->name
                : null,
            'recent' => app(ConversationMemory::class)->recentTranscript($chatId, 6),
        ];
        $intent = $this->router->classify($text, $context);

        Log::info('[TelegramBot] intent classified', [
            'business_id' => $this->businessId,
            'intent' => $intent['intent'],
            'confidence' => $intent['confidence'],
            'source' => $intent['source'],
        ]);

        // Low-confidence guard: never fire a concrete ACTION on a shaky read — a
        // misread "approve"/"create" is the costly mistake (wrong post goes live,
        // wrong draft approved). Drop into the conversational handler instead; it
        // has the full history and will confirm or clarify naturally.
        $actionIntents = ['approve', 'reject', 'cancel_job', 'schedule_post', 'create_content'];
        if (in_array($intent['intent'], $actionIntents, true) && (float) $intent['confidence'] < 0.55) {
            Log::info('[TelegramBot] low-confidence action — routing to conversational clarify', [
                'intent' => $intent['intent'],
                'confidence' => $intent['confidence'],
            ]);
            $this->handleConversational($text, $chatId);

            return;
        }

        switch ($intent['intent']) {
            case 'help':
                $this->sendHelpMessage($chatId);

                return;

            case 'status':
                $this->sendStatusReport($chatId);

                return;

            case 'list_pending':
                $this->sendPendingApprovals($chatId);

                return;

            case 'approve':
            case 'reject':
                $ref = $intent['args']['reference'] ?? $intent['args']['calendar_id'] ?? null;
                $this->handleApproveRejectByReference($intent['intent'], $ref, $chatId);

                return;

            case 'cancel_job':
                $ref = $intent['args']['reference'] ?? $intent['args']['job_id'] ?? null;
                $this->handleCancelByReference($ref, $chatId);

                return;

            case 'schedule_post':
            case 'create_content':
                // Fall through to the agent orchestrator with the original (or extracted) instruction.
                $instruction = $intent['args']['instruction'] ?? $text;

                if ($this->isHiringIntent($instruction)) {
                    $this->dispatchHiringRequest($chatId, $instruction);

                    return;
                }
                if (! $this->businessId) {
                    $this->sendMessage($chatId, "⚠️ This chat isn't linked to a business yet — an operator needs to connect it first.");

                    return;
                }
                $this->orchestrator->dispatchFromTelegram(
                    instruction: $instruction,
                    chatId: $chatId,
                    userId: $userId,
                    messageId: $message['message_id'],
                    businessId: $this->businessId,
                );

                return;

            case 'onboarding':
                $this->handleOnboardingRequest($chatId);

                return;

            case 'chat':
            case 'unclear':
            default:
                // Intelligent conversational reply — full context, real answer.
                // No more canned "I didn't catch that" menu.
                $this->handleConversational($text, $chatId);

                return;
        }
    }

    /**
     * Owner wants to set up / continue their business profile. Summarise where
     * we are and fire the next question (resumes the onboarding Q&A loop).
     */
    private function handleOnboardingRequest(int $chatId): void
    {
        if (! $this->businessId) {
            $this->handleConversational('help me get started', $chatId);

            return;
        }
        $profileSvc = app(BusinessProfileService::class);
        $profile = $profileSvc->for($this->businessId);
        $open = BusinessQuestion::withoutGlobalScopes()
            ->where('business_id', $this->businessId)
            ->whereNull('answered_at')->count();

        // Keep scoring + the question queue fresh in the background.
        AssessBusinessProfileJob::dispatch($this->businessId);

        // Already done — nothing to ask.
        if (($profile->overall_confidence ?? 0) >= 90) {
            $this->sendMessage(
                $chatId,
                "You're already at *{$profile->overall_confidence}%* — your profile is in great shape. "
                ."Just tell me anything you'd like to refine (services, hours, tone) and I'll update it.",
                parseMode: 'Markdown',
            );

            return;
        }

        if ($open > 0) {
            // The owner explicitly asked — surface the next question NOW, in this
            // request, forcing past the one-at-a-time guard so it never goes silent.
            $this->sendMessage(
                $chatId,
                "We're at *{$profile->overall_confidence}%* — here's the next question 👇\n"
                ."_Reply with text, a photo, or a voice note — whatever's easiest._",
                parseMode: 'Markdown',
            );
            try {
                AskNextBusinessQuestionJob::dispatchSync($this->businessId, true);
            } catch (\Throwable $e) {
                Log::warning('[Onboarding] sync ask failed: '.$e->getMessage());
                $this->sendMessage($chatId, "Give me a moment — I'll send the next question shortly.");
            }

            return;
        }

        // No questions queued yet — let the assessment generate them, then ask.
        $this->sendMessage(
            $chatId,
            "We're at *{$profile->overall_confidence}%* — let me work out what's still missing. "
            .'The next question will arrive in a few seconds.',
            parseMode: 'Markdown',
        );
        AskNextBusinessQuestionJob::dispatch($this->businessId, true)->delay(now()->addSeconds(8));
    }

    /**
     * Genuinely intelligent free-form reply. Gives the model the business
     * context, onboarding state, and what the platform can do, so it answers
     * like a sharp marketing partner instead of a fixed-command bot.
     */
    private function handleConversational(string $text, int $chatId): void
    {
        try {
            $businessName = $this->businessId
                ? (optional(Business::find($this->businessId))->name ?? 'your business')
                : 'your business';

            $stateBlock = '';
            $lessonsBlock = '';
            if ($this->businessId) {
                $profile = app(BusinessProfileService::class)->for($this->businessId);
                $open = BusinessQuestion::withoutGlobalScopes()
                    ->where('business_id', $this->businessId)->whereNull('answered_at')
                    ->orderByDesc('priority')->limit(3)->pluck('question')->all();
                $stateBlock = "Profile confidence: {$profile->overall_confidence}%."
                    .(empty($open) ? '' : ' Open onboarding questions: '.implode(' | ', $open));
                $lessonsBlock = app(LessonService::class)
                    ->recallBlock($this->businessId, $text, 4);
            }

            $system = <<<SYS
You are the AI marketing partner for {$businessName}, chatting with the owner on
Telegram. Be warm, sharp, and genuinely helpful — like a smart colleague, never
a rigid command bot. Answer their actual question or statement directly.

What you (the platform) can actually do, so you can guide them naturally:
- Build their business profile through conversation (onboarding) to learn the
  business deeply.
- Draft + schedule social posts (LinkedIn, Facebook, Instagram, TikTok, X,
  YouTube) with AI-generated copy, hashtags, images, and short video.
- Send approval cards here in Telegram before anything goes live.
- Learn from results, your corrections, and links you share.

You can ALSO take these actions directly via the provided tools — prefer DOING the
thing over merely describing it:
- continue_onboarding — when they want to set up / finish their profile or ask
  what info you still need.
- draft_post — when they ask you to create / write / draft / schedule a post.
- approve_draft — when they approve a specific draft by number.
- show_pending / show_status — when they ask what's waiting or what's running.
- log_enquiry — when the owner tells you about a patient enquiry that came in
  ("had someone from Susan Road asking about dental"). Capture the location and
  service so it shows on the Catchment Map. Always provide `location`.
Only use a tool when the message clearly calls for that action. If they're just
asking a question or chatting, answer directly with NO tool.

Current state: {$stateBlock}
{$lessonsBlock}

After any tool runs, confirm in one short, natural sentence. Keep replies concise
(2-5 sentences), plain text, no JSON.
SYS;

            // Prepend recent conversation so the bot remembers what was said. The
            // current message is already recorded, so it's the last 'user' turn.
            // Normalise so Anthropic never sees two same-role turns in a row.
            $history = app(ConversationMemory::class)->recentMessages($chatId);
            $messages = $this->normalizeTurns(! empty($history) ? $history : [['role' => 'user', 'content' => $text]]);

            $ai = app(AiTierService::class)->forBusiness($this->businessId);
            $tools = $this->conversationTools();
            $finalText = '';

            // Bounded tool loop: let the model call an action, see the result, then
            // produce a natural confirmation. Capped at 3 iterations.
            for ($i = 0; $i < 3; $i++) {
                $reply = $ai->chat(
                    tier: 'standard',
                    messages: $messages,
                    systemPrompt: $system,
                    maxTokens: 700,
                    temperature: null,
                    tools: $tools,
                );
                $isAnthropic = isset($reply['content']) && is_array($reply['content']);
                $toolCalls = $this->extractToolCallsFromReply($reply);
                $textPart = $this->extractTextFromReply($reply);

                if (empty($toolCalls) || ! $isAnthropic) {
                    $finalText = $textPart;
                    break;
                }

                // Echo the assistant's tool_use turn, then feed back tool results.
                $messages[] = ['role' => 'assistant', 'content' => $reply['content']];
                $resultBlocks = [];
                foreach ($toolCalls as $tc) {
                    $status = $this->runConversationTool($tc['name'], $tc['arguments'], $chatId);
                    $resultBlocks[] = [
                        'type' => 'tool_result',
                        'tool_use_id' => $tc['id'],
                        'content' => $status,
                    ];
                }
                $messages[] = ['role' => 'user', 'content' => $resultBlocks];
                $finalText = $textPart; // fallback if the loop ends without more text
            }

            $msg = trim($finalText);
            if ($msg === '') {
                $msg = "Done. Anything else you'd like me to take care of?";
            }
            $this->sendMessage($chatId, $msg, parseMode: 'Markdown');
            app(ConversationMemory::class)
                ->remember($this->businessId, $chatId, 'assistant', $msg);
        } catch (\Throwable $e) {
            $err = $e->getMessage();
            Log::warning('[TelegramBot] conversational reply failed: '.$err);

            // Surface real causes rather than a generic fallback — the owner
            // can't fix what they can't see.
            $isAuthIssue = str_contains($err, 'x-api-key')
                || str_contains($err, 'invalid_api_key')
                || str_contains(strtolower($err), '401')
                || str_contains($err, 'not configured');
            $isRateLimit = str_contains(strtolower($err), 'rate limit') || str_contains($err, '429') || str_contains($err, '529');

            $msg = match (true) {
                $isAuthIssue => "⚠️ My AI key for this business isn't valid. Please open the dashboard → Settings → API Credentials and add a working Anthropic key. (Or OpenAI if that's the tier you've chosen.)",
                $isRateLimit => "⚠️ The AI service is rate-limited right now. Give it a moment and try again — your message wasn't lost.",
                default => "⚠️ I hit a snag answering that. The team's been notified — please try again in a moment, or rephrase your request.",
            };
            $this->sendMessage($chatId, $msg, parseMode: 'Markdown');
        }
    }

    /**
     * Tool definitions (OpenAI function format) the conversational handler can
     * call. AiTierService converts to Anthropic input_schema for the Claude path.
     */
    private function conversationTools(): array
    {
        $fn = fn (string $name, string $desc, array $props = [], array $required = []) => [
            'type' => 'function',
            'function' => [
                'name' => $name,
                'description' => $desc,
                'parameters' => [
                    'type' => 'object',
                    'properties' => (object) $props,
                    'required' => $required,
                ],
            ],
        ];

        return [
            $fn('continue_onboarding', 'Resume the business-profile onboarding questions when the owner wants to set up or finish their profile, or asks what information you still need from them.'),
            $fn('draft_post', 'Start drafting a social post/campaign for the owner to approve. Use when they ask you to create, write, draft, make, or schedule a post.', [
                'platform' => ['type' => 'string', 'enum' => ['linkedin', 'facebook', 'instagram', 'twitter', 'tiktok', 'youtube', 'all'], 'description' => 'Target platform, or "all" for multi-platform.'],
                'topic' => ['type' => 'string', 'description' => 'What the post should be about.'],
            ], ['platform', 'topic']),
            $fn('approve_draft', 'Approve a specific pending draft the owner refers to by number.', [
                'reference' => ['type' => 'string', 'description' => 'The draft number / ID, e.g. "42".'],
            ], ['reference']),
            $fn('show_pending', 'List the drafts currently awaiting the owner\'s approval.'),
            $fn('show_status', 'Show the agent jobs currently running for this business.'),
            $fn('log_enquiry', 'Log a patient enquiry into the Catchment table (used when an enquiry comes through the chat). Provide whatever the owner told you; missing fields are fine.', [
                'location' => ['type' => 'string', 'description' => 'Where they are (e.g. "Madina Town", "Susan Road").'],
                'interest' => ['type' => 'string', 'description' => 'Which service they asked about (dental, lab, ultrasound, hydrafacial, gp, etc.).'],
                'name' => ['type' => 'string', 'description' => 'Optional name.'],
                'phone' => ['type' => 'string', 'description' => 'Optional phone.'],
                'notes' => ['type' => 'string', 'description' => 'Optional short notes.'],
            ], ['location']),
        ];
    }

    /** Extract tool calls from either an Anthropic or OpenAI shaped response. */
    private function extractToolCallsFromReply(array $reply): array
    {
        if (isset($reply['content']) && is_array($reply['content'])) {
            $calls = [];
            foreach ($reply['content'] as $block) {
                if (($block['type'] ?? '') === 'tool_use') {
                    $calls[] = [
                        'id' => $block['id'] ?? (string) Str::uuid(),
                        'name' => $block['name'] ?? '',
                        'arguments' => $block['input'] ?? [],
                    ];
                }
            }

            return $calls;
        }

        $tcs = $reply['choices'][0]['message']['tool_calls'] ?? [];

        return array_map(fn ($tc) => [
            'id' => $tc['id'] ?? (string) Str::uuid(),
            'name' => $tc['function']['name'] ?? '',
            'arguments' => json_decode($tc['function']['arguments'] ?? '[]', true) ?: [],
        ], $tcs);
    }

    /** Extract plain text from either an Anthropic or OpenAI shaped response. */
    private function extractTextFromReply(array $reply): string
    {
        if (isset($reply['content']) && is_array($reply['content'])) {
            $t = '';
            foreach ($reply['content'] as $block) {
                if (($block['type'] ?? '') === 'text') {
                    $t .= $block['text'] ?? '';
                }
            }

            return trim($t);
        }

        return trim((string) ($reply['choices'][0]['message']['content'] ?? ''));
    }

    /**
     * Collapse consecutive same-role turns and ensure the sequence starts with a
     * user turn — Anthropic rejects two messages of the same role in a row.
     */
    private function normalizeTurns(array $messages): array
    {
        $out = [];
        foreach ($messages as $m) {
            $role = ($m['role'] ?? 'user') === 'assistant' ? 'assistant' : 'user';
            $content = $m['content'] ?? '';
            if (empty($out) && $role === 'assistant') {
                continue; // must start with user
            }
            $lastIdx = count($out) - 1;
            if ($lastIdx >= 0 && $out[$lastIdx]['role'] === $role
                && is_string($content) && is_string($out[$lastIdx]['content'])) {
                $out[$lastIdx]['content'] .= "\n".$content;

                continue;
            }
            $out[] = ['role' => $role, 'content' => $content];
        }
        if (empty($out)) {
            $out[] = ['role' => 'user', 'content' => ''];
        }

        return $out;
    }

    /**
     * Execute a conversational tool and return a short status string fed back to
     * the model. Display/confirm tools send their own message; create/onboarding
     * tools are silent (the queued jobs report progress later).
     */
    private function runConversationTool(string $name, array $args, int $chatId): string
    {
        try {
            switch ($name) {
                case 'continue_onboarding':
                    if (! $this->businessId) {
                        return 'No business is linked to this chat, so onboarding cannot be started here.';
                    }
                    AssessBusinessProfileJob::dispatch($this->businessId);
                    // Force past the one-at-a-time guard and send the next question
                    // now, in-request, so an explicit ask is never met with silence.
                    AskNextBusinessQuestionJob::dispatchSync($this->businessId, true);

                    return 'The next profile question has been sent to this chat.';

                case 'draft_post':
                    $platform = strtolower(trim((string) ($args['platform'] ?? 'instagram')));
                    $topic = trim((string) ($args['topic'] ?? ''));
                    if ($topic === '') {
                        return 'No topic was provided, so nothing was drafted.';
                    }
                    $allowed = ['linkedin', 'facebook', 'instagram', 'twitter', 'tiktok', 'youtube', 'all'];
                    if (! in_array($platform, $allowed, true)) {
                        $platform = 'instagram';
                    }
                    $instruction = $platform === 'all'
                        ? "Draft a social post about: {$topic}"
                        : "Draft a {$platform} post about: {$topic}";
                    ProcessCampaignRequest::dispatch(
                        $this->requireBusinessId(), $chatId, $instruction, null, 'none'
                    )->onQueue('agents');
                    $label = $platform === 'all' ? 'multi-platform' : $platform;

                    return "Started drafting a {$label} post about \"{$topic}\". It will come back here as an approval card.";

                case 'approve_draft':
                    $this->handleApproveRejectByReference('approve', (string) ($args['reference'] ?? ''), $chatId);

                    return 'Approval handled (a confirmation was sent to the user).';

                case 'show_pending':
                    $this->sendPendingApprovals($chatId);

                    return 'Listed the drafts awaiting approval.';

                case 'show_status':
                    $this->sendStatusReport($chatId);

                    return 'Showed the currently running jobs.';

                case 'log_enquiry':
                    if (! $this->businessId) {
                        return 'No business is linked to this chat, so the enquiry cannot be logged.';
                    }
                    $location = trim((string) ($args['location'] ?? ''));
                    if ($location === '') {
                        return 'A location (neighbourhood / area) is required to log the enquiry.';
                    }
                    try {
                        $enquiry = new PatientEnquiry;
                        $enquiry->business_id = $this->businessId;
                        $enquiry->source = 'telegram';
                        $enquiry->source_ref = (string) $chatId;
                        $enquiry->raw_location = $location;
                        $enquiry->name = $args['name'] ?? null;
                        $enquiry->phone = $args['phone'] ?? null;
                        $enquiry->interest = $args['interest'] ?? null;
                        $enquiry->notes = $args['notes'] ?? null;
                        $enquiry->status = 'new';
                        $enquiry->save();
                        // Best-effort sync geocode — never block if it fails.
                        try {
                            $geo = app(GeocodingService::class);
                            $hit = $geo->geocode($location, $enquiry->city, $enquiry->country);
                            if ($hit) {
                                $enquiry->lat = $hit['lat'];
                                $enquiry->lng = $hit['lng'];
                                $enquiry->normalized_location = $hit['display_name'];
                                $enquiry->neighborhood = $hit['neighborhood'] ?? null;
                                $enquiry->city = $hit['city'] ?? $enquiry->city;
                                $enquiry->geocode_provider = $hit['provider'];
                                $enquiry->geocode_precision = $hit['precision'];
                                $enquiry->geocoded_at = now();
                                $enquiry->save();
                            }
                        } catch (\Throwable) {
                        }

                        return 'Logged enquiry (id: '.substr((string) $enquiry->id, 0, 8).') from '.$location.'.';
                    } catch (\Throwable $e) {
                        return 'Could not log enquiry: '.Str::limit($e->getMessage(), 120);
                    }

                default:
                    return "Unknown tool: {$name}.";
            }
        } catch (\Throwable $e) {
            Log::warning('[TelegramBot] conversation tool failed', ['tool' => $name, 'error' => $e->getMessage()]);

            return 'That action hit an error: '.Str::limit($e->getMessage(), 120);
        }
    }

    // ── Conversational action handlers ─────────────────────────────────────

    private function sendHelpMessage(int $chatId): void
    {
        $this->sendMessage($chatId,
            "*What I can do*\n\n"
            ."📝 *Create content* — \"Draft an Instagram post about our new hydrafacial machine\"\n"
            ."📅 *Schedule* — \"Post about hiring nurses on Friday at 9am\"\n"
            ."✅ *Approve / Reject* — \"Approve post 42\" or tap the buttons on drafts\n"
            ."📋 *Pending* — \"What's awaiting approval?\"\n"
            ."📊 *Status* — \"What's running?\" — current jobs\n"
            ."⛔ *Cancel* — \"Cancel job 12\"\n"
            ."🎤 *Voice* — send me a voice note, I'll transcribe and act\n"
            ."🖼 *Photos* — send a photo with a caption, I'll attach it to a post\n\n"
            .'_Drafts always come back here for your approval before going live._',
            parseMode: 'Markdown',
        );
    }

    private function sendStatusReport(int $chatId): void
    {
        $running = AgentJob::query()
            ->when($this->businessId, fn ($q) => $q->where('business_id', $this->businessId))
            ->whereIn('status', ['pending', 'running'])
            ->orderByDesc('created_at')
            ->limit(8)
            ->get(['id', 'agent_type', 'status', 'created_at']);

        if ($running->isEmpty()) {
            $this->sendMessage($chatId, "✅ Nothing running right now. Send me a task and I'll start.");

            return;
        }

        $lines = ["*Currently running*\n"];
        foreach ($running as $j) {
            $emoji = $j->status === 'running' ? '🟢' : '⏳';
            $lines[] = "{$emoji} #{$j->id} · {$j->agent_type} · {$j->status} · {$j->created_at->diffForHumans()}";
        }

        $this->sendMessage($chatId, implode("\n", $lines), parseMode: 'Markdown');
    }

    private function sendPendingApprovals(int $chatId): void
    {
        $pending = ContentCalendar::withoutGlobalScopes()
            ->when($this->businessId, fn ($q) => $q->where('business_id', $this->businessId))
            ->where('moderation_status', 'pending')
            ->orderBy('scheduled_at')
            ->limit(10)
            ->get();

        if ($pending->isEmpty()) {
            $this->sendMessage($chatId, '📭 Nothing waiting for approval.');

            return;
        }

        $this->sendMessage($chatId, '*'.$pending->count().' draft'.($pending->count() > 1 ? 's' : '').' waiting* — tap a button on each card:');

        foreach ($pending as $entry) {
            $this->sendCalendarApprovalCard($entry, $chatId);
        }
    }

    private function handleApproveRejectByReference(string $intent, ?string $reference, int $chatId): void
    {
        if (! $reference) {
            $this->sendMessage($chatId, 'Which one? Say e.g. *Approve a1b2c3d4* (the ref shown on the card) or list */inbox* to see references.', parseMode: 'Markdown');

            return;
        }

        // ContentCalendar uses UUID primary keys — the approval card shows an
        // 8-char hex prefix of the UUID (e.g. `a1b2c3d4`), never an integer.
        // A prior version matched \d+ and did find((int) $id), which could
        // never match a UUID; free-text approve was silently a no-op.
        if (! preg_match('/([0-9a-f]{4,})/i', $reference, $m)) {
            $this->sendMessage($chatId, "I couldn't find a reference in \"{$reference}\". Try the ref shown on the card, e.g. *Approve a1b2c3d4*.", parseMode: 'Markdown');

            return;
        }
        $ref = strtolower($m[1]);

        $entry = ContentCalendar::query()
            ->when($this->businessId, fn ($q) => $q->where('business_id', $this->businessId))
            ->where('id', 'like', "{$ref}%")
            ->first();

        if (! $entry) {
            $this->sendMessage($chatId, "No pending entry found with reference {$ref}.");

            return;
        }

        $service = app(CalendarApprovalService::class);
        $operatorEmail = 'telegram:'.$chatId;

        try {
            $entry = $intent === 'approve'
                ? $service->approve($entry, $operatorEmail, 'telegram_freetext')
                : $service->reject($entry, 'rejected via Telegram (free text)', $operatorEmail, 'telegram_freetext');
        } catch (\DomainException $e) {
            $this->sendMessage($chatId, "⚠️ {$e->getMessage()}");

            return;
        }

        $verb = $intent === 'approve' ? '✅ Approved' : '🚫 Rejected';
        $when = $entry->scheduled_at?->format('D M j · H:i') ?? 'no schedule';
        $this->sendMessage($chatId,
            "{$verb} `".substr($entry->id, 0, 8)."` · *{$entry->platform}* · {$when}.\n"
            .($intent === 'approve' ? '_It will publish at the scheduled time._' : '_It will not be published._'),
            parseMode: 'Markdown',
        );
    }

    private function handleCancelByReference(?string $reference, int $chatId): void
    {
        if (! $reference || ! preg_match('/(\d+)/', $reference, $m)) {
            $this->sendMessage($chatId, 'Which job? Try *Cancel 42* (the job ID).', parseMode: 'Markdown');

            return;
        }
        $id = (int) $m[1];

        $job = AgentJob::query()
            ->when($this->businessId, fn ($q) => $q->where('business_id', $this->businessId))
            ->find($id);

        if (! $job) {
            $this->sendMessage($chatId, "No job found with ID {$id}.");

            return;
        }
        if (! in_array($job->status, ['pending', 'running'], true)) {
            $this->sendMessage($chatId, "Job #{$id} is already {$job->status} — nothing to cancel.");

            return;
        }

        $job->status = 'cancelled';
        $job->save();
        $this->sendMessage($chatId, "⛔ Cancelled job #{$id} ({$job->agent_type}).");
    }

    // ── Calendar approval cards (inline buttons) ──────────────────────────

    /**
     * Send a single approval card for a ContentCalendar entry, with inline
     * Approve / Edit / Reject buttons. Used by SendCalendarApprovalCardJob
     * and by /inbox.
     */
    public function sendCalendarApprovalCard(ContentCalendar $entry, int $chatId): array
    {
        $tz = 'UTC';
        if ($this->businessId) {
            $tz = (string) (optional(Business::find($this->businessId))->settings['timezone'] ?? 'Asia/Karachi');
        }
        $when = $entry->scheduled_at
            ? $entry->scheduled_at->setTimezone($tz)->format('D M j · H:i T')
            : '_(unscheduled)_';

        // Resolve a public URL for the generated media so Telegram can fetch it.
        // Video takes precedence (TikTok/Reels/Shorts have no image), then image
        // (LinkedIn/IG/FB/X), then text-only fallback.
        $resolveMediaUrl = function (?array $meta): ?string {
            if (empty($meta)) {
                return null;
            }
            if (! empty($meta['public_url'])) {
                return $meta['public_url'];
            }
            if (empty($meta['storage_key'])) {
                return null;
            }
            try {
                $disk = Storage::disk(config('filesystems.default'));

                return method_exists($disk, 'temporaryUrl')
                    ? $disk->temporaryUrl($meta['storage_key'], now()->addHour())
                    : $disk->url($meta['storage_key']);
            } catch (\Throwable) {
                return null;
            }
        };

        $videoMeta = $entry->metadata['video'] ?? null;
        $imageMeta = $entry->metadata['image'] ?? null;
        $videoUrl = $resolveMediaUrl($videoMeta);
        $imageUrl = $resolveMediaUrl($imageMeta);
        $caption = Str::limit(strip_tags((string) $entry->draft_content), 800);
        if (empty($caption)) {
            $caption = '_(no draft text)_';
        }

        $hashtags = '';
        if (! empty($entry->hashtags) && is_array($entry->hashtags)) {
            $hashtags = "\n\n".implode(' ', array_map(fn ($h) => '#'.ltrim($h, '#'), $entry->hashtags));
        }

        // Compliance — surface high/medium issues prominently so the owner
        // sees them BEFORE tapping ✅.
        $complianceLine = '';
        $compliance = $entry->metadata['compliance'] ?? null;
        if (is_array($compliance) && ($compliance['severity'] ?? 'none') !== 'none') {
            $sev = $compliance['severity'];
            $emoji = match ($sev) {
                'high' => '🔴', 'medium' => '🟡', 'low' => '🔵', default => ''
            };
            $count = count($compliance['issues'] ?? []);
            $previews = collect($compliance['issues'] ?? [])
                ->take(3)
                ->map(fn ($i) => '• '.($i['why'] ?? ($i['matched'] ?? 'flagged')))
                ->implode("\n");
            $complianceLine = "\n\n{$emoji} *Compliance: {$sev}* ({$count} issue".($count > 1 ? 's' : '').")\n{$previews}";
        }

        $text = "📝 *Draft for approval*\n"
              ."*Platform:* `{$entry->platform}`  ·  *When:* {$when}\n"
              .'*Ref:* `'.substr($entry->id, 0, 8)."`\n\n"
              .$caption.$hashtags.$complianceLine;

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '✅ Approve',  'callback_data' => "cal:approve:{$entry->id}"],
                    ['text' => '✏️ Edit',     'callback_data' => "cal:edit:{$entry->id}"],
                    ['text' => '🚫 Reject',   'callback_data' => "cal:reject:{$entry->id}"],
                ],
            ],
        ];

        // Video first (TikTok/Reels/Shorts), then image (LinkedIn/IG/FB/X),
        // then plain text. Telegram caption limit is 1024 chars on photo/video.
        if ($videoUrl) {
            return $this->apiCall('sendVideo', [
                'chat_id' => $chatId,
                'video' => $videoUrl,
                'caption' => Str::limit($text, 1000),
                'parse_mode' => 'Markdown',
                'reply_markup' => $keyboard,
                'supports_streaming' => true,
            ]);
        }

        if ($imageUrl) {
            return $this->apiCall('sendPhoto', [
                'chat_id' => $chatId,
                'photo' => $imageUrl,
                'caption' => Str::limit($text, 1000),
                'parse_mode' => 'Markdown',
                'reply_markup' => $keyboard,
            ]);
        }

        return $this->sendMessage($chatId, $text, $keyboard, 'Markdown');
    }

    /**
     * Handle inline-button taps on a calendar approval card.
     * Edits the card in place to show the result — no duplicate messages.
     */
    private function handleCalendarCallback(string $action, string $entryId, int $chatId, int $messageId): void
    {
        $entry = ContentCalendar::withoutGlobalScopes()
            ->when($this->businessId, fn ($q) => $q->where('business_id', $this->businessId))
            ->find($entryId);

        if (! $entry) {
            $this->editMessage($chatId, $messageId, '⚠️ This draft no longer exists.');

            return;
        }

        switch ($action) {
            case 'approve':
                try {
                    $entry = app(CalendarApprovalService::class)->approve(
                        $entry, 'telegram:'.$chatId, 'telegram_button',
                    );
                } catch (\DomainException $e) {
                    $this->editMessage($chatId, $messageId, "⚠️ {$e->getMessage()}");

                    return;
                }
                $when = $entry->scheduled_at?->format('D M j · H:i T') ?? 'no schedule';
                $this->editMessage(
                    $chatId, $messageId,
                    "✅ *Approved* — `{$entry->platform}` · {$when}\n_Will publish at the scheduled time._",
                );

                return;

            case 'reject':
                try {
                    app(CalendarApprovalService::class)->reject(
                        $entry, 'rejected via Telegram (button)', 'telegram:'.$chatId, 'telegram_button',
                    );
                } catch (\DomainException $e) {
                    $this->editMessage($chatId, $messageId, "⚠️ {$e->getMessage()}");

                    return;
                }
                $this->editMessage(
                    $chatId, $messageId,
                    "🚫 *Rejected* — `{$entry->platform}`\n_Will not be published._",
                );

                return;

            case 'edit':
                // Tell the owner how to edit. (Inline edit-in-place is Sprint 3 polish.)
                $this->editMessage(
                    $chatId, $messageId,
                    "✏️ *Edit requested for* `{$entry->platform}` · Ref `".substr($entry->id, 0, 8)."`\n\n"
                    ."Reply to me with the new draft text, prefixed with:\n"
                    .'`edit '.substr($entry->id, 0, 8)." ` then your new copy.\n\n"
                    ."_Or open the dashboard's Social tab for richer editing._",
                );

                return;

            default:
                $this->sendMessage($chatId, "Unknown calendar action: {$action}.");
        }
    }

    /**
     * Detect hiring/job-post intent from text without an API call.
     */
    private function isHiringIntent(string $text): bool
    {
        $lower = strtolower($text);
        foreach ([
            'hire ', 'hiring', 'recruit', 'job post', 'job opening', 'vacancy',
            'open position', 'post a job', 'post an ad', 'need to hire',
            'we need a ', 'looking for a ', 'seeking a ',
        ] as $keyword) {
            if (str_contains($lower, $keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Dispatch a ProcessHiringRequest job and send an acknowledgement.
     */
    private function dispatchHiringRequest(int $chatId, string $instruction): void
    {
        $instruction = $this->applyStrategicLayer($instruction, $chatId, ['domain' => 'hiring']);
        if ($instruction === null) {
            return;
        }

        $this->sendTypingIndicator($chatId);
        $this->sendMessage($chatId,
            "📋 *Preparing job post draft...*\n"
            ."I'll have a full description ready for your review shortly.");

        // Tenant identity was already established at the webhook boundary
        // (forBusiness()) — carry it, don't let it drop. Was previously
        // omitted entirely: the resulting JobPosting landed with
        // business_id=null (BusinessScope's auth()-based auto-stamp never
        // fires in this webhook-callback context), invisible to the very
        // tenant's own careers page query, while the bot told the owner
        // "it's now live". Found live via adversarial audit, 2026-08-20.
        ProcessHiringRequest::dispatch($chatId, $instruction, $this->requireBusinessId())->onQueue('agents');
    }

    // ── Telegram API methods ──────────────────────────────────────

    public function sendMessage(
        int $chatId,
        string $text,
        array $replyMarkup = [],
        string $parseMode = 'Markdown',
    ): array {
        $payload = [
            'chat_id' => $chatId,
            'text' => mb_substr($text, 0, 4096),
            'parse_mode' => $parseMode,
        ];

        if ($replyMarkup) {
            $payload['reply_markup'] = json_encode($replyMarkup);
        }

        $response = $this->apiCall('sendMessage', $payload);

        // Telegram's legacy Markdown parser rejects the unbalanced */_/[ tokens
        // that LLMs routinely emit (e.g. **bold**) with a 400 "can't parse
        // entities" — which silently drops the reply and makes the bot look
        // broken. Retry once as plain text so the owner ALWAYS gets the message.
        if ($parseMode !== '' && $this->isParseEntitiesError($response)) {
            unset($payload['parse_mode']);
            $response = $this->apiCall('sendMessage', $payload);
        }

        return $response;
    }

    public function editMessage(int $chatId, int $messageId, string $text, array $replyMarkup = []): array
    {
        $payload = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => mb_substr($text, 0, 4096),
            'parse_mode' => 'Markdown',
        ];

        if ($replyMarkup) {
            $payload['reply_markup'] = json_encode($replyMarkup);
        }

        $response = $this->apiCall('editMessageText', $payload);

        if ($this->isParseEntitiesError($response)) {
            unset($payload['parse_mode']);
            $response = $this->apiCall('editMessageText', $payload);
        }

        return $response;
    }

    /** True when Telegram rejected the message because of a Markdown/HTML parse error. */
    private function isParseEntitiesError(array $response): bool
    {
        if (($response['ok'] ?? false) === true) {
            return false;
        }
        $desc = strtolower((string) ($response['description'] ?? $response['error'] ?? ''));

        return str_contains($desc, "can't parse entities")
            || str_contains($desc, 'can\'t find end')
            || str_contains($desc, 'entities')
            || str_contains($desc, 'parse');
    }

    public function sendDocument(int $chatId, string $filePath, string $caption = ''): array
    {
        return Http::attach('document', file_get_contents($filePath), basename($filePath))
            ->post("{$this->apiBase}/sendDocument", [
                'chat_id' => $chatId,
                'caption' => mb_substr($caption, 0, 1024),
            ])
            ->json();
    }

    public function sendPhoto(int $chatId, string $filePath, string $caption = ''): array
    {
        return Http::attach('photo', file_get_contents($filePath), basename($filePath))
            ->post("{$this->apiBase}/sendPhoto", [
                'chat_id' => $chatId,
                'caption' => mb_substr($caption, 0, 1024),
            ])
            ->json();
    }

    public function getFileInfo(string $fileId): ?array
    {
        $result = $this->apiCall('getFile', ['file_id' => $fileId]);

        return $result['ok'] ? $result['result'] : null;
    }

    public function downloadFile(string $filePath): ?string
    {
        $url = "https://api.telegram.org/file/bot{$this->token}/{$filePath}";
        $response = Http::timeout(60)->get($url);

        if ($response->successful()) {
            return $response->body();
        }

        return null;
    }

    public function sendTypingIndicator(int $chatId): void
    {
        $this->apiCall('sendChatAction', ['chat_id' => $chatId, 'action' => 'typing']);
    }

    public function answerCallbackQuery(string $callbackQueryId, string $text = ''): void
    {
        $this->apiCall('answerCallbackQuery', [
            'callback_query_id' => $callbackQueryId,
            'text' => $text,
        ]);
    }

    public function registerWebhook(string $url, string $secretToken): array
    {
        return $this->apiCall('setWebhook', [
            'url' => $url,
            'secret_token' => $secretToken,
            'allowed_updates' => ['message', 'edited_message', 'callback_query'],
            'max_connections' => 100,
            'drop_pending_updates' => true,
        ]);
    }

    public function getWebhookInfo(): array
    {
        return $this->apiCall('getWebhookInfo', []);
    }

    /**
     * Build an inline keyboard markup.
     */
    public function inlineKeyboard(array $buttons): array
    {
        return ['inline_keyboard' => $buttons];
    }

    // ── Campaign media helpers ────────────────────────────────────

    /**
     * Transcribe a voice/audio message using Whisper.
     * Returns the transcript string, or null on failure.
     */
    private function transcribeVoice(array $voiceOrDoc, int $chatId): ?string
    {
        $fileId = $voiceOrDoc['file_id'];

        $fileInfo = $this->apiCall('getFile', ['file_id' => $fileId]);
        $filePath = $fileInfo['result']['file_path'] ?? null;
        if (! $filePath) {
            $this->sendMessage($chatId, '⚠️ Could not access voice file. Please try again.');

            return null;
        }

        $content = $this->downloadFile($filePath);
        if (! $content) {
            $this->sendMessage($chatId, '⚠️ Could not download voice file. Please try again.');

            return null;
        }

        $tempPath = storage_path('app/temp/'.Str::uuid().'.ogg');
        @mkdir(dirname($tempPath), 0755, true);
        file_put_contents($tempPath, $content);

        try {
            $transcript = $this->openai->transcribe($tempPath);
            @unlink($tempPath);

            if (empty(trim($transcript))) {
                $this->sendMessage($chatId, '⚠️ Could not understand the voice note. Please try again or type your request.');

                return null;
            }

            Log::info('TelegramBotService: voice transcribed', [
                'chat_id' => $chatId,
                'length' => strlen($transcript),
            ]);

            return $transcript;
        } catch (\Throwable $e) {
            @unlink($tempPath);
            Log::error('TelegramBotService: voice transcription failed', ['error' => $e->getMessage()]);
            $this->sendMessage($chatId, '⚠️ Voice transcription failed. Please type your request instead.');

            return null;
        }
    }

    /**
     * Download a Telegram media file and store in MinIO.
     * Returns the MinIO storage key.
     */
    public function downloadTelegramMedia(string $fileId, string $ext): ?string
    {
        $fileInfo = $this->apiCall('getFile', ['file_id' => $fileId]);
        $filePath = $fileInfo['result']['file_path'] ?? null;
        if (! $filePath) {
            return null;
        }

        $content = $this->downloadFile($filePath);
        if (! $content) {
            return null;
        }

        $key = 'uploads/'.Str::uuid().'.'.$ext;
        try {
            $this->mediaDisk()->put($key, $content);

            return $key;
        } catch (\Throwable $e) {
            // Last-ditch fallback to the framework default helper.
            try {
                Storage::put($key, $content);

                return $key;
            } catch (\Throwable $e2) {
                Log::error('TelegramBotService: media upload failed', ['error' => $e2->getMessage()]);

                return null;
            }
        }
    }

    /**
     * Resolve the working media disk once. MinIO needs league/flysystem-aws-s3-v3;
     * when that isn't installed, constructing the 'minio' disk throws — so we fall
     * back to the default disk and cache the result instead of throwing per upload.
     */
    private function mediaDisk(): Filesystem
    {
        if ($this->mediaDiskCache) {
            return $this->mediaDiskCache;
        }
        try {
            $d = Storage::disk('minio');
            $d->getAdapter(); // force adapter construction so a missing S3 package fails here

            return $this->mediaDiskCache = $d;
        } catch (\Throwable) {
            return $this->mediaDiskCache = Storage::disk(config('filesystems.default', 'local'));
        }
    }

    /**
     * Dispatch a ProcessCampaignRequest job and send an acknowledgement message.
     */
    private function dispatchCampaignRequest(
        int $chatId,
        string $instruction,
        ?string $mediaKey,
        string $mediaType,
    ): void {
        $instruction = $this->applyStrategicLayer($instruction, $chatId, ['domain' => 'campaign']);
        if ($instruction === null) {
            return;
        }

        $this->sendTypingIndicator($chatId);
        $this->sendMessage($chatId,
            '🎯 *Analysing your request...*'."\n"
            ."I'll prepare campaign drafts for all platforms shortly.");

        ProcessCampaignRequest::dispatch(
            $this->requireBusinessId(), $chatId, $instruction, $mediaKey, $mediaType
        )
            ->onQueue('agents');
    }

    // ── Strategic layer ──────────────────────────────────────────

    /**
     * Run StrategicAgent evaluation and apply its decision.
     * Returns the (possibly modified) instruction, or null if blocked.
     * Zero-cost when STRATEGIC_LAYER_ENABLED=false.
     */
    private function applyStrategicLayer(string $instruction, int $chatId, array $context = []): ?string
    {
        if (! config('agents.strategic_layer_enabled', false)) {
            return $instruction;
        }

        $decision = StrategicAgent::evaluate($instruction, $context);
        $mode = config('agents.strategic_mode', 'shadow');

        return StrategicAgent::apply(
            decision: $decision,
            instruction: $instruction,
            mode: $mode,
            notifyFn: fn (string $msg) => $this->sendMessage($chatId, $msg),
        );
    }

    // ── Private helpers ───────────────────────────────────────────

    /**
     * $allowedUsers is populated from business.settings.telegram_allowed_chat_ids
     * (see forBusiness()) — despite the property name, it has always held
     * CHAT ids, not user ids; the two call sites below used to pass the
     * Telegram *user* id, which only worked by coincidence in a 1:1 DM
     * (chat.id === from.id) and silently denied real owners in any group
     * chat while a colliding numeric user id elsewhere would be authorised.
     *
     * Also fixes a real fail-open: empty($this->allowedUsers) used to mean
     * "no allowlist configured yet, so let anyone through" — permanently,
     * for as long as the owner never touched that dashboard field. An
     * interim fix (2026-08-19) bootstrapped the first sender as the sole
     * allowed chat — better than open, but still a race: whoever messages
     * a leaked or guessed bot token first wins. Replaced (same day, Gate 1
     * G1-4) with the pairing-code flow: an empty allowlist now fails
     * closed, and the ONLY way in is generating a code from the
     * authenticated dashboard and sending /pair CODE (see
     * handlePairingAttempt()), which handleUpdate() lets through before
     * this gate runs.
     */
    private function isAuthorised(int $chatId, int $userId): bool
    {
        if (! in_array($chatId, $this->allowedUsers, true)) {
            return false;
        }

        // In a direct message Telegram assigns chat.id === from.id. In a
        // group, authorising the room alone would let every member operate
        // the business. Group commands therefore require both the paired
        // chat and the individually paired sender.
        return $chatId === $userId || in_array($userId, $this->allowedGroupUsers, true);
    }

    /**
     * Charset excludes 0/O/1/I/L — a non-technical owner reads this off a
     * screen and types it on a phone keyboard; ambiguous characters are a
     * real support-ticket generator, not a theoretical concern.
     */
    private const PAIRING_CODE_CHARSET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private const PAIRING_CODE_LENGTH = 8;

    private const PAIRING_CODE_TTL_MIN = 10;

    private const PAIRING_MAX_ATTEMPTS = 5;

    /**
     * Generate a fresh pairing code for a business, stored in settings
     * (same place telegram_allowed_chat_ids already lives — no new table for
     * one ephemeral value). Called from the dashboard (authenticated); wipes
     * any prior unconsumed code and resets the attempt counter.
     */
    public static function generatePairingCode(Business $business): array
    {
        $code = '';
        for ($i = 0; $i < self::PAIRING_CODE_LENGTH; $i++) {
            $code .= self::PAIRING_CODE_CHARSET[random_int(0, strlen(self::PAIRING_CODE_CHARSET) - 1)];
        }

        $expiresAt = now()->addMinutes(self::PAIRING_CODE_TTL_MIN);

        $settings = $business->settings ?? [];
        $settings['telegram_pairing_code'] = $code;
        $settings['telegram_pairing_code_expires_at'] = $expiresAt->toIso8601String();
        $business->update(['settings' => $settings]);

        Cache::forget(self::pairingAttemptsKey($business->id));

        return ['code' => $code, 'expires_at' => $expiresAt];
    }

    private static function pairingAttemptsKey(string $businessId): string
    {
        return "telegram_pair_attempts:{$businessId}";
    }

    /**
     * Handle a `/pair CODE` message from ANY chat, authorised or not — this
     * is the one message type handleUpdate() lets through before the
     * allowlist gate. Every branch below either denies (no state change) or
     * grants exactly the sending chat, never more.
     */
    private function handlePairingAttempt(int $chatId, int $userId, string $text): void
    {
        $parts = preg_split('/\s+/', $text, 2);
        $code = isset($parts[1]) ? strtoupper(trim($parts[1])) : '';

        if (! $this->businessId) {
            $this->sendMessage($chatId, '⛔ This bot is not linked to a business — contact your operator.');

            return;
        }

        $business = Business::find($this->businessId);
        if (! $business) {
            return;
        }

        if ($code === '') {
            $this->sendMessage($chatId, "To link this chat, generate a pairing code from your dashboard (Settings → Telegram Bot), then send:\n/pair YOUR-CODE");

            return;
        }

        $attemptsKey = self::pairingAttemptsKey($this->businessId);
        $attempts = (int) Cache::get($attemptsKey, 0);

        if ($attempts >= self::PAIRING_MAX_ATTEMPTS) {
            $this->sendMessage($chatId, '⛔ Too many incorrect attempts. Generate a new pairing code from your dashboard.');

            return;
        }

        $settings = $business->settings ?? [];
        $storedCode = $settings['telegram_pairing_code'] ?? null;
        $expiresAt = $settings['telegram_pairing_code_expires_at'] ?? null;

        if (! $storedCode || ! $expiresAt || now()->greaterThan(Carbon::parse($expiresAt))) {
            $this->sendMessage($chatId, '⛔ No active pairing code. Generate a new one from your dashboard.');

            return;
        }

        if (! hash_equals($storedCode, $code)) {
            Cache::put($attemptsKey, $attempts + 1, now()->addMinutes(self::PAIRING_CODE_TTL_MIN));
            Log::warning('Telegram pairing attempt with incorrect code', [
                'business_id' => $this->businessId,
                'chat_id' => $chatId,
                'attempt' => $attempts + 1,
            ]);
            $this->sendMessage($chatId, '⛔ Incorrect pairing code.');

            return;
        }

        // Success — grant this chat, consume the code (single-use).
        $allowed = (array) ($settings['telegram_allowed_chat_ids'] ?? []);
        if (! in_array($chatId, $allowed, true)) {
            $allowed[] = $chatId;
        }
        $settings['telegram_allowed_chat_ids'] = $allowed;
        $allowedGroupUsers = (array) ($settings['telegram_allowed_user_ids'] ?? []);
        if (! in_array($userId, $allowedGroupUsers, true)) {
            $allowedGroupUsers[] = $userId;
        }
        $settings['telegram_allowed_user_ids'] = $allowedGroupUsers;
        unset($settings['telegram_pairing_code'], $settings['telegram_pairing_code_expires_at']);
        $business->update(['settings' => $settings]);
        $this->allowedUsers = $allowed;
        $this->allowedGroupUsers = $allowedGroupUsers;

        Cache::forget($attemptsKey);

        SystemEvent::emit(
            type: 'telegram.chat_paired',
            message: "A new Telegram chat was linked to {$business->name} via pairing code.",
            severity: 'info',
            source: 'telegram',
            businessId: $this->businessId,
        );

        $this->sendMessage($chatId, "✅ This chat is now linked to *{$business->name}*. You're all set!");
    }

    public function apiCall(string $method, array $payload): array
    {
        try {
            $response = Http::timeout(30)
                ->retry(3, 500)
                ->post("{$this->apiBase}/{$method}", $payload);

            if ($response->failed()) {
                Log::error("Telegram API error [{$method}]", [
                    'status' => $response->status(),
                    'response' => $response->json(),
                ]);
            }

            return $response->json() ?? ['ok' => false];
        } catch (\Throwable $e) {
            Log::error("Telegram API exception [{$method}]", ['error' => $e->getMessage()]);

            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}
