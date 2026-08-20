<?php

namespace App\Models;

use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Model;

class SystemEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'event_type',
        'severity',
        'source',
        'entity_id',
        'entity_type',
        'message',
        'payload',
        'chat_id',
        'business_id',
        'notified',
        'occurred_at',
    ];

    protected $casts = [
        'payload'     => 'array',
        'notified'    => 'boolean',
        'occurred_at' => 'datetime',
    ];

    /** Default values so legacy create() calls without event_type/source don't throw. */
    protected $attributes = [
        'event_type' => 'app.event',
        'severity'   => 'info',
        'source'     => 'app',
        'payload'    => '{}',
        'notified'   => false,
    ];

    /**
     * Scoped in authenticated HTTP contexts (dashboard reads) exactly like
     * every other tenant model — deliberately does NOT protect queue-worker
     * reads (SupervisorService::sendPendingAlerts(), OperationsController's
     * cross-tenant admin views), which already filter business_id explicitly
     * because BusinessScope no-ops without an authenticated session. Added
     * 2026-08-20 (Gate 6): the dashboard's "recent events"/System Events page
     * had no filter of its own and was showing every tenant's events to any
     * logged-in business user.
     */
    protected static function booted(): void
    {
        static::addGlobalScope(new BusinessScope());
    }

    /**
     * @param ?string $businessId Owning tenant. Required for
     *   SupervisorService::sendPendingAlerts() to route an error/critical
     *   event to Telegram at all — it resolves that business's own bot
     *   (TelegramBotService::forBusiness()) and broadcasts to every chat id
     *   configured on it. An event with no business_id can never be
     *   delivered by the generic alert sweep, only ever logged.
     */
    public static function emit(
        string  $type,
        string  $message,
        string  $severity    = 'info',
        ?string $source      = 'app',
        ?string $entityId    = null,
        ?string $entityType  = null,
        array   $payload     = [],
        ?int    $chatId      = null,
        ?string $businessId  = null,
    ): void {
        try {
            static::create([
                'event_type'  => $type,
                'severity'    => $severity,
                'source'      => $source,
                'entity_id'   => $entityId,
                'entity_type' => $entityType,
                'message'     => $message,
                'payload'     => $payload,
                'chat_id'     => $chatId,
                'business_id' => $businessId,
                'occurred_at' => now(),
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("SystemEvent::emit failed: " . $e->getMessage());
        }
    }
}
