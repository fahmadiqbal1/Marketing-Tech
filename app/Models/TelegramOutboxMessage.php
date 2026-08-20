<?php

namespace App\Models;

use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Gate 3, G3-4 (ADR-0004): a durable record of "we intend to send this" so a
 * failed or interrupted Telegram delivery is retryable rather than silently
 * lost. See TelegramOutboxService.
 */
class TelegramOutboxMessage extends Model
{
    use HasUuids;

    protected $table = 'telegram_outbox';

    protected static function booted(): void
    {
        static::addGlobalScope(new BusinessScope());
    }

    protected $fillable = [
        'business_id',
        'chat_id',
        'kind',
        'payload',
        'status',
        'attempts',
        'max_attempts',
        'last_error',
        'next_attempt_at',
        'sent_at',
        'claimed_at',
        'idempotency_key',
    ];

    protected $casts = [
        'payload'          => 'array',
        'attempts'         => 'integer',
        'max_attempts'     => 'integer',
        'next_attempt_at'  => 'datetime',
        'sent_at'          => 'datetime',
        'claimed_at'       => 'datetime',
    ];

    /** End-to-end delivery latency, or null while still undelivered. */
    public function deliveryLatencySeconds(): ?int
    {
        return $this->sent_at
            ? (int) $this->created_at->diffInSeconds($this->sent_at)
            : null;
    }
}
