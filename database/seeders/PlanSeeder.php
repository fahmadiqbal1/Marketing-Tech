<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

class PlanSeeder extends Seeder
{
    /** Idempotent: upserts the plan catalogue from config/billing.php. */
    public function run(): void
    {
        foreach ((array) config('billing.plans', []) as $def) {
            Plan::updateOrCreate(
                ['slug' => $def['slug']],
                [
                    'name'            => $def['name'],
                    'description'     => $def['description'] ?? null,
                    'price_cents'     => $def['price_cents'] ?? 0,
                    'currency'        => $def['currency'] ?? config('billing.currency', 'usd'),
                    'interval'        => $def['interval'] ?? 'month',
                    'stripe_price_id' => $def['stripe_price_id'] ?? null,
                    'trial_days'      => $def['trial_days'] ?? 0,
                    'features'        => $def['features'] ?? [],
                    'is_active'       => $def['is_active'] ?? true,
                    'sort_order'      => $def['sort_order'] ?? 0,
                ]
            );
        }
    }
}
