<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Plan extends Model
{
    use HasUuids;

    protected $fillable = [
        'slug', 'name', 'description', 'price_cents', 'currency', 'interval',
        'stripe_price_id', 'trial_days', 'features', 'is_active', 'sort_order',
    ];

    protected $casts = [
        'features'    => 'array',
        'is_active'   => 'boolean',
        'price_cents' => 'integer',
        'trial_days'  => 'integer',
        'sort_order'  => 'integer',
    ];

    public function isFree(): bool
    {
        return $this->price_cents <= 0;
    }

    /** A limit/feature value from the plan's features map. */
    public function limit(string $key, mixed $default = null): mixed
    {
        return data_get($this->features, $key, $default);
    }

    public function priceLabel(): string
    {
        if ($this->isFree()) {
            return 'Free';
        }

        $amount = number_format($this->price_cents / 100, ($this->price_cents % 100 === 0) ? 0 : 2);

        return '$' . $amount . '/' . $this->interval;
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true)->orderBy('sort_order');
    }
}
