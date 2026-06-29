<?php

namespace App\Services\Billing;

use App\Models\Business;
use App\Models\ContentCalendar;
use Illuminate\Support\Facades\DB;

/**
 * Central plan-entitlement + usage-quota authority.
 *
 * Enforcement is active only when billing is enabled AND enforce_limits is on,
 * so the capability ships without disrupting existing tenants. When not
 * enforcing, every check passes (everyone gets full access).
 */
class PlanGate
{
    /** Limit keys → the usage counter that measures them. */
    private const USAGE_MAP = [
        'max_social_accounts'  => 'socialAccountsUsed',
        'max_posts_per_month'  => 'postsThisMonth',
    ];

    public function enforcing(): bool
    {
        return (bool) config('billing.enabled', true) && (bool) config('billing.enforce_limits', false);
    }

    /** Boolean feature flag from the current plan (image_generation, etc.). */
    public function feature(Business $business, string $key): bool
    {
        if (! $this->enforcing()) {
            return true;
        }

        return (bool) $business->planLimit($key, false);
    }

    /** Numeric limit for a key. null = unlimited. */
    public function limit(Business $business, string $key): ?int
    {
        $value = $business->planLimit($key, null);

        return $value === null ? null : (int) $value;
    }

    /** Is the tenant still within the limit for $key (optionally given precomputed usage)? */
    public function withinLimit(Business $business, string $key, ?int $used = null): bool
    {
        if (! $this->enforcing()) {
            return true;
        }

        $limit = $this->limit($business, $key);
        if ($limit === null) {
            return true; // unlimited
        }

        $used ??= $this->usageFor($business, $key);

        return $used < $limit;
    }

    /** Structured check result, useful for friendly upgrade messaging. */
    public function check(Business $business, string $key): array
    {
        $limit = $this->limit($business, $key);
        $used  = $this->usageFor($business, $key);

        return [
            'allowed'   => ! $this->enforcing() || $limit === null || $used < $limit,
            'limit'     => $limit,
            'used'      => $used,
            'remaining' => $limit === null ? null : max(0, $limit - $used),
            'enforcing' => $this->enforcing(),
        ];
    }

    public function usageFor(Business $business, string $key): int
    {
        $method = self::USAGE_MAP[$key] ?? null;

        return $method ? (int) $this->{$method}($business) : 0;
    }

    // ── Usage counters ──────────────────────────────────────────────────────────

    public function socialAccountsUsed(Business $business): int
    {
        return (int) $business->socialAccounts()->count();
    }

    public function postsThisMonth(Business $business): int
    {
        return (int) ContentCalendar::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('created_at', '>=', now()->startOfMonth())
            ->count();
    }

    public function aiSpendThisMonth(Business $business): float
    {
        return (float) DB::table('ai_usage')
            ->where('business_id', $business->id)
            ->where('created_at', '>=', now()->startOfMonth())
            ->sum('cost_usd');
    }

    /** Snapshot for dashboards / admin (usage vs limits across all metrics). */
    public function snapshot(Business $business): array
    {
        $plan = $business->currentPlan();

        return [
            'plan'      => $plan?->slug,
            'plan_name' => $plan?->name,
            'enforcing' => $this->enforcing(),
            'social_accounts' => $this->check($business, 'max_social_accounts'),
            'posts'           => $this->check($business, 'max_posts_per_month'),
            'ai_spend' => [
                'used'  => round($this->aiSpendThisMonth($business), 2),
                'limit' => $this->limit($business, 'max_ai_usd_per_month'),
            ],
            'features' => [
                'inbound_engagement' => $this->feature($business, 'inbound_engagement'),
                'image_generation'   => $this->feature($business, 'image_generation'),
                'white_label'        => $this->feature($business, 'white_label'),
            ],
        ];
    }
}
