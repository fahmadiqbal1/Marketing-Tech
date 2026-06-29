<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Subscription extends Model
{
    use HasUuids;

    protected $fillable = [
        'business_id', 'plan_id', 'status', 'stripe_subscription_id', 'stripe_price_id',
        'current_period_end', 'trial_ends_at', 'cancel_at_period_end', 'canceled_at', 'ends_at',
    ];

    protected $casts = [
        'current_period_end'   => 'datetime',
        'trial_ends_at'        => 'datetime',
        'canceled_at'          => 'datetime',
        'ends_at'              => 'datetime',
        'cancel_at_period_end' => 'boolean',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function onTrial(): bool
    {
        return $this->status === 'trialing'
            && $this->trial_ends_at !== null
            && $this->trial_ends_at->isFuture();
    }

    public function onGracePeriod(): bool
    {
        return $this->ends_at !== null && $this->ends_at->isFuture();
    }

    /** Subscription entitles the tenant to paid features right now. */
    public function valid(): bool
    {
        if (in_array($this->status, ['active', 'trialing'], true)) {
            if ($this->current_period_end === null || $this->current_period_end->isFuture()) {
                return true;
            }
        }

        return $this->onGracePeriod();
    }
}
