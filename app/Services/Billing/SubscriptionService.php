<?php

namespace App\Services\Billing;

use App\Models\Business;
use App\Models\Plan;
use App\Models\Subscription;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Reconciles the local `subscriptions` table with Stripe state. The webhook is
 * the source of truth — this maps a Stripe subscription object onto our row.
 */
class SubscriptionService
{
    /**
     * Create/update the local subscription from a Stripe subscription object
     * (the shape returned by the API and inside webhook event data.object).
     */
    public function syncFromStripe(array $stripeSub): ?Subscription
    {
        $stripeSubId = $stripeSub['id'] ?? null;
        if (! $stripeSubId) {
            return null;
        }

        $businessId = data_get($stripeSub, 'metadata.business_id');
        $business = $this->resolveBusiness($businessId, $stripeSub['customer'] ?? null);
        if (! $business) {
            Log::warning('Stripe subscription sync: business not found', ['sub' => $stripeSubId]);
            return null;
        }

        $priceId = data_get($stripeSub, 'items.data.0.price.id') ?? data_get($stripeSub, 'plan.id');
        $plan = $this->resolvePlan($priceId, data_get($stripeSub, 'metadata.plan_id'));

        $sub = Subscription::firstOrNew(['stripe_subscription_id' => $stripeSubId]);
        $sub->business_id          = $business->id;
        $sub->plan_id              = $plan?->id;
        $sub->status               = (string) ($stripeSub['status'] ?? $sub->status ?? 'incomplete');
        $sub->stripe_price_id      = $priceId;
        $sub->current_period_end   = $this->ts($stripeSub['current_period_end'] ?? null);
        $sub->trial_ends_at        = $this->ts($stripeSub['trial_end'] ?? null);
        $sub->cancel_at_period_end = (bool) ($stripeSub['cancel_at_period_end'] ?? false);
        $sub->canceled_at          = $this->ts($stripeSub['canceled_at'] ?? null);

        // Grace period: if canceled but still within the paid period.
        if (in_array($sub->status, ['canceled', 'unpaid'], true)) {
            $sub->ends_at = $sub->current_period_end;
        } elseif ($sub->cancel_at_period_end) {
            $sub->ends_at = $sub->current_period_end;
        } else {
            $sub->ends_at = null;
        }

        $sub->save();

        return $sub;
    }

    /** Mark a subscription canceled (customer.subscription.deleted). */
    public function markCanceled(array $stripeSub): ?Subscription
    {
        $sub = Subscription::where('stripe_subscription_id', $stripeSub['id'] ?? '')->first();
        if (! $sub) {
            return $this->syncFromStripe($stripeSub);
        }

        $sub->status      = 'canceled';
        $sub->canceled_at = now();
        $sub->ends_at     = $this->ts($stripeSub['current_period_end'] ?? null) ?? now();
        $sub->save();

        return $sub;
    }

    /** Flag a subscription past_due (invoice.payment_failed). */
    public function markPastDue(?string $stripeSubId): void
    {
        if (! $stripeSubId) {
            return;
        }
        Subscription::where('stripe_subscription_id', $stripeSubId)
            ->update(['status' => 'past_due']);
    }

    private function resolveBusiness(?string $businessId, ?string $customerId): ?Business
    {
        if ($businessId && ($b = Business::find($businessId))) {
            return $b;
        }
        if ($customerId) {
            return Business::where('stripe_customer_id', $customerId)->first();
        }
        return null;
    }

    private function resolvePlan(?string $priceId, ?string $planId): ?Plan
    {
        if ($priceId && ($p = Plan::where('stripe_price_id', $priceId)->first())) {
            return $p;
        }
        if ($planId) {
            return Plan::find($planId);
        }
        return null;
    }

    private function ts(mixed $unix): ?Carbon
    {
        return $unix ? Carbon::createFromTimestamp((int) $unix) : null;
    }
}
