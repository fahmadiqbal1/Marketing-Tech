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

    protected $fillable = ['name', 'slug', 'careers_domain', 'settings', 'is_active', 'stripe_customer_id', 'trial_ends_at'];

    protected $casts = [
        'settings'       => 'array',
        'is_active'      => 'boolean',
        'trial_ends_at'  => 'datetime',
    ];

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class)->withoutGlobalScopes();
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
