<?php

namespace App\Services\Telegram;

use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\Scopes\BusinessScope;
use App\Models\SystemEvent;
use App\Models\TelegramOutboxMessage;
use App\Services\ApiCredentialService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Gate 3, G3-4 (ADR-0004): makes a Telegram send retryable instead of
 * "logged and the caller moves on as if it succeeded". The intent to notify
 * is recorded durably (enqueue()); a separate dispatcher (dispatchPending(),
 * run from the DispatchTelegramOutbox scheduled command) delivers with its
 * own backoff and gives up loudly after max_attempts, rather than silently.
 *
 * Scoped to the two kinds actually driven by fire-and-forget queue jobs
 * today — 'approval_card' (SendCalendarApprovalCardJob) and plain 'text'
 * notifications. Interactive command replies (a live webhook responding to
 * something the owner just typed) are NOT routed through this — a failed
 * reply there is naturally self-healing (the owner sees nothing happened and
 * tries again), and outbox semantics would only add latency to a
 * synchronous conversation.
 */
class TelegramOutboxService
{
    private const BACKOFF_BASE_MINUTES = 2;

    public function __construct(
        private readonly TelegramBotService $bot,
        private readonly ApiCredentialService $credentials,
    ) {}

    /**
     * Record intent to send. Safe to call more than once for the same
     * logical notification — a duplicate idempotency_key is a silent no-op,
     * not an error (mirrors ExecutionReceipt::claim()'s pattern).
     */
    public function enqueue(string $businessId, int $chatId, string $kind, array $payload, string $idempotencyKey): void
    {
        try {
            DB::transaction(fn () => TelegramOutboxMessage::create([
                'id'              => (string) Str::uuid(),
                'business_id'     => $businessId,
                'chat_id'         => $chatId,
                'kind'            => $kind,
                'payload'         => $payload,
                'status'          => 'pending',
                'idempotency_key' => $idempotencyKey,
            ]));
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) !== '23505' && ! str_contains($e->getMessage(), 'Unique')) {
                throw $e;
            }
            Log::info('TelegramOutboxService: duplicate enqueue ignored', ['idempotency_key' => $idempotencyKey]);
        }
    }

    /**
     * Attempt delivery of every due row. Called every minute by
     * DispatchTelegramOutbox — see routes/console.php.
     */
    /**
     * How long a claim is honoured before another worker may reclaim the row.
     * Longer than a single delivery attempt, short enough that a worker killed
     * mid-flight doesn't strand a notification for long.
     */
    private const CLAIM_LEASE_SECONDS = 300;

    public function dispatchPending(int $limit = 100): void
    {
        $rows = TelegramOutboxMessage::withoutGlobalScope(BusinessScope::class)
            ->where(function ($q) {
                $q->where('status', 'pending')
                  ->orWhere(function ($stale) {
                      // Reclaim a lease abandoned by a dead worker.
                      $stale->where('status', 'claimed')
                            ->where('claimed_at', '<', now()->subSeconds(self::CLAIM_LEASE_SECONDS));
                  });
            })
            ->where(function ($q) {
                $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now());
            })
            ->orderBy('created_at')
            ->limit($limit)
            ->get();

        foreach ($rows as $row) {
            // ATOMIC CLAIM. This command runs every minute; a run that takes
            // longer than a minute overlaps the next, and without a claim both
            // workers see the same pending rows and both send — the owner gets
            // the same approval card twice. Same duplicate-delivery shape
            // already fixed for agent jobs and workflow tasks.
            if (! $this->claim($row)) {
                continue;
            }

            $this->attemptDelivery($row);
        }
    }

    /**
     * Move one row pending|stale-claimed -> claimed. Exactly one racing worker
     * gets affected-rows=1.
     */
    private function claim(TelegramOutboxMessage $row): bool
    {
        $affected = TelegramOutboxMessage::withoutGlobalScope(BusinessScope::class)
            ->where('id', $row->id)
            ->where(function ($q) {
                $q->where('status', 'pending')
                  ->orWhere(function ($stale) {
                      $stale->where('status', 'claimed')
                            ->where('claimed_at', '<', now()->subSeconds(self::CLAIM_LEASE_SECONDS));
                  });
            })
            ->update(['status' => 'claimed', 'claimed_at' => now()]);

        if ($affected === 0) {
            return false;
        }

        $row->refresh();

        return true;
    }

    private function attemptDelivery(TelegramOutboxMessage $row): void
    {
        $business = Business::find($row->business_id);
        if (! $business) {
            $row->update(['status' => 'abandoned', 'last_error' => 'Business no longer exists']);
            return;
        }

        try {
            $tenantBot = $this->bot->forBusiness($business, $this->credentials);
        } catch (\Throwable $e) {
            $this->recordFailure($row, "No bot configured: {$e->getMessage()}");
            return;
        }

        $result = match ($row->kind) {
            'text'           => $tenantBot->sendMessage(
                (int) $row->chat_id,
                (string) ($row->payload['text'] ?? ''),
                [],
                (string) ($row->payload['parse_mode'] ?? 'Markdown'),
            ),
            'approval_card'  => $this->deliverApprovalCard($tenantBot, $row),
            default          => ['ok' => false, 'description' => "unknown outbox kind: {$row->kind}"],
        };

        if ($result['ok'] ?? false) {
            $row->update(['status' => 'sent', 'sent_at' => now(), 'last_error' => null]);
            return;
        }

        // Telegram reports the reason as `description`; TelegramBotService::apiCall()
        // reports a transport/exception failure as `error`. Reading only the
        // former meant every exception-path failure was recorded as "Unknown
        // Telegram API error" — a durable failure state that tells the
        // operator nothing is only half the point of having one.
        $this->recordFailure($row, (string) (
            $result['description']
            ?? $result['error']
            ?? 'Unknown Telegram API error'
        ));
    }

    private function deliverApprovalCard(TelegramBotService $tenantBot, TelegramOutboxMessage $row): array
    {
        // Regenerated fresh from live state, not a stale pre-rendered
        // snapshot — if the entry changed (or vanished) between enqueue and
        // this retry, the retry reflects reality.
        $entryId = $row->payload['entry_id'] ?? null;
        $entry   = $entryId ? ContentCalendar::withoutGlobalScopes()->find($entryId) : null;

        if (! $entry) {
            return ['ok' => false, 'description' => 'Calendar entry no longer exists'];
        }

        return $tenantBot->sendCalendarApprovalCard($entry, (int) $row->chat_id);
    }

    private function recordFailure(TelegramOutboxMessage $row, string $error): void
    {
        $attempts = $row->attempts + 1;

        if ($attempts >= $row->max_attempts) {
            $row->update(['status' => 'failed', 'attempts' => $attempts, 'last_error' => $error]);

            SystemEvent::emit(
                type:       'telegram_outbox.exhausted',
                message:    "Telegram delivery to chat {$row->chat_id} failed after {$attempts} attempts and was abandoned: {$error}",
                severity:   'error',
                source:     'telegram',
                entityId:   $row->id,
                entityType: 'TelegramOutboxMessage',
                businessId: $row->business_id,
            );

            Log::error('TelegramOutboxService: exhausted retries', ['id' => $row->id, 'error' => $error]);
            return;
        }

        // 2, 4, 8, 16 minutes — bounded by max_attempts (default 5), so the
        // longest possible wait before giving up is well under an hour.
        //
        // status returns to 'pending': this attempt is over, so the claim must
        // be released now rather than left to expire with the lease. Without
        // this the row would sit 'claimed' and be skipped until
        // CLAIM_LEASE_SECONDS elapsed, silently delaying every retry.
        $row->update([
            'status'          => 'pending',
            'claimed_at'      => null,
            'attempts'        => $attempts,
            'last_error'      => $error,
            'next_attempt_at' => now()->addMinutes(self::BACKOFF_BASE_MINUTES ** $attempts),
        ]);
    }
}
