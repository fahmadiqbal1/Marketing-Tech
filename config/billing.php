<?php

/*
|--------------------------------------------------------------------------
| Billing / subscription configuration
|--------------------------------------------------------------------------
| The `plans` array is the source of truth for the PlanSeeder. Stripe price
| IDs come from env so the same code runs against test + live Stripe keys.
| `features` are the per-tier limits enforced by the plan-gating middleware
| and PlanGate service (U6). A null limit means "unlimited".
*/

return [

    // Master switch — when false, gating/quotas are not enforced (e.g. self-hosted).
    // Default OFF: this is an operator-run agency model, not self-serve SaaS —
    // clients are onboarded from /admin and billed out-of-band unless enabled.
    'enabled' => (bool) env('BILLING_ENABLED', false),

    // Active payment gateway: 'stripe' | 'pingpong' | 'manual'.
    // 'manual' = operator collects payment out-of-band (e.g. PingPong link/bank)
    // then assigns the plan from /admin. Settable from the dashboard.
    'gateway' => env('BILLING_GATEWAY', 'manual'),

    // Hard-enforce plan limits & feature gates. Default false so enabling billing
    // on an existing instance never disrupts current tenants until plans are set up.
    // Set true for a fresh multi-tenant SaaS deployment.
    'enforce_limits' => (bool) env('BILLING_ENFORCE_LIMITS', false),

    // Slug of the always-available fallback plan.
    'free_plan' => 'free',

    // App-level free trial granted at signup (days). 0 = no signup trial.
    'trial_days' => (int) env('BILLING_TRIAL_DAYS', 14),

    'currency' => env('BILLING_CURRENCY', 'usd'),

    'plans' => [
        [
            'slug' => 'free',
            'name' => 'Free',
            'description' => 'Kick the tyres — one channel, light automation.',
            'price_cents' => 0,
            'interval' => 'month',
            'stripe_price_id' => null,
            'trial_days' => 0,
            'sort_order' => 0,
            'features' => [
                'max_social_accounts'  => 1,
                'max_posts_per_month'  => 10,
                'max_ai_usd_per_month' => 2,
                'max_team_members'     => 1,
                'inbound_engagement'   => false,
                'image_generation'     => false,
                'priority_support'     => false,
                'white_label'          => false,
            ],
        ],
        [
            'slug' => 'starter',
            'name' => 'Starter',
            'description' => 'For a single business getting serious about social.',
            'price_cents' => 4900,
            'interval' => 'month',
            'stripe_price_id' => env('STRIPE_PRICE_STARTER'),
            'trial_days' => 14,
            'sort_order' => 1,
            'features' => [
                'max_social_accounts'  => 3,
                'max_posts_per_month'  => 60,
                'max_ai_usd_per_month' => 15,
                'max_team_members'     => 2,
                'inbound_engagement'   => false,
                'image_generation'     => true,
                'priority_support'     => false,
                'white_label'          => false,
            ],
        ],
        [
            'slug' => 'pro',
            'name' => 'Pro',
            'description' => 'Full autonomy across every channel, with inbound.',
            'price_cents' => 14900,
            'interval' => 'month',
            'stripe_price_id' => env('STRIPE_PRICE_PRO'),
            'trial_days' => 14,
            'sort_order' => 2,
            'features' => [
                'max_social_accounts'  => 8,
                'max_posts_per_month'  => 300,
                'max_ai_usd_per_month' => 60,
                'max_team_members'     => 5,
                'inbound_engagement'   => true,
                'image_generation'     => true,
                'priority_support'     => true,
                'white_label'          => false,
            ],
        ],
        [
            'slug' => 'agency',
            'name' => 'Agency',
            'description' => 'Unlimited scale for agencies running many brands.',
            'price_cents' => 39900,
            'interval' => 'month',
            'stripe_price_id' => env('STRIPE_PRICE_AGENCY'),
            'trial_days' => 0,
            'sort_order' => 3,
            'features' => [
                'max_social_accounts'  => null, // unlimited
                'max_posts_per_month'  => null,
                'max_ai_usd_per_month' => 250,
                'max_team_members'     => 20,
                'inbound_engagement'   => true,
                'image_generation'     => true,
                'priority_support'     => true,
                'white_label'          => true,
            ],
        ],
    ],
];
