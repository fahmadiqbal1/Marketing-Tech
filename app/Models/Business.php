<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Business extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = ['name', 'slug', 'careers_domain', 'settings', 'is_active', 'autonomy_level', 'stripe_customer_id', 'trial_ends_at'];

    protected $casts = [
        'settings'       => 'array',
        'is_active'      => 'boolean',
        'trial_ends_at'  => 'datetime',
    ];

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    // ── Telegram ─────────────────────────────────────────────────────────────

    /**
     * Match a Telegram chat id to the business that has it in
     * settings.telegram_allowed_chat_ids. Was duplicated verbatim in four
     * places (TelegramBotService, CommandHandler, ProcessCampaignRequest,
     * CampaignApprovalService) — one copy here instead.
     */
    public static function forTelegramChat(int $chatId): ?self
    {
        return static::all()->first(function (self $b) use ($chatId) {
            $allowed = (array) ($b->settings['telegram_allowed_chat_ids'] ?? []);
            return in_array($chatId, array_map('intval', $allowed), true);
        });
    }

    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class)->withoutGlobalScopes();
    }

    // ── Governance ────────────────────────────────────────────────────────────

    /**
     * How autonomous this client's agents are ALLOWED to be, as configured.
     * The effective level is min(this, readiness ceiling) — see AutonomyPolicy.
     */
    public function autonomyLevel(): \App\Governance\AutonomyLevel
    {
        if (! $this->is_active) {
            return \App\Governance\AutonomyLevel::Suspended;
        }

        return \App\Governance\AutonomyLevel::fromNullable($this->autonomy_level);
    }

    /** Effective level after the readiness gate caps it. */
    public function effectiveAutonomyLevel(): \App\Governance\AutonomyLevel
    {
        $configured = $this->autonomyLevel();
        $ceiling    = app(\App\Governance\ClientReadinessService::class)->autonomyCeiling($this);

        return $configured->isAtMost($ceiling) ? $configured : $ceiling;
    }

    public function readiness(): array
    {
        return app(\App\Governance\ClientReadinessService::class)->assess($this);
    }

    // ── Billing ───────────────────────────────────────────────────────────────

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** The current (most recent) subscription, if any. */
    public function subscription(): HasOne
    {
        // Plain ordered hasOne (NOT latestOfMany): one-of-many adds a MAX(primary
        // key) tiebreaker, and Postgres has no max() for the UUID PK. Ordering +
        // first() yields the latest without that subquery.
        return $this->hasOne(Subscription::class)->orderByDesc('created_at');
    }

    /** Tenant is in the app-level signup trial (no paid subscription yet). */
    public function onTrial(): bool
    {
        return $this->trial_ends_at !== null
            && $this->trial_ends_at->isFuture()
            && ! $this->hasValidSubscription();
    }

    public function hasValidSubscription(): bool
    {
        $sub = $this->relationLoaded('subscription') ? $this->subscription : $this->subscription()->first();

        return $sub !== null && $sub->valid();
    }

    /** Tenant may use paid features (active sub OR within trial). */
    public function isEntitled(): bool
    {
        return $this->hasValidSubscription() || $this->onTrial();
    }

    /** Resolve the effective Plan, falling back to the free plan. */
    public function currentPlan(): ?Plan
    {
        $sub = $this->relationLoaded('subscription') ? $this->subscription : $this->subscription()->first();

        if ($sub && $sub->valid() && $sub->plan_id) {
            $plan = $sub->relationLoaded('plan') ? $sub->plan : $sub->plan()->first();
            if ($plan) {
                return $plan;
            }
        }

        return Plan::where('slug', config('billing.free_plan', 'free'))->first();
    }

    public function planSlug(): string
    {
        return $this->currentPlan()?->slug ?? config('billing.free_plan', 'free');
    }

    /** A numeric/boolean limit for the current plan. null = unlimited. */
    public function planLimit(string $key, mixed $default = null): mixed
    {
        return $this->currentPlan()?->limit($key, $default) ?? $default;
    }
}
