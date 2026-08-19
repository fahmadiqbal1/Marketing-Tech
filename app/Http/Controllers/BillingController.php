<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use App\Services\Billing\PlanGate;
use App\Services\Billing\StripeService;
use App\Services\Billing\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class BillingController extends Controller
{
    public function __construct(
        private readonly StripeService $stripe,
        private readonly SubscriptionService $subscriptions,
        private readonly PlanGate $gate,
    ) {}

    /** In-dashboard billing page: current plan, usage, manage subscription. */
    public function settings(Request $request)
    {
        $business = $request->user()->business;

        return view('billing.settings', [
            'business'    => $business,
            'plan'        => $business?->currentPlan(),
            'subscription'=> $business?->subscription,
            'snapshot'    => $business ? $this->gate->snapshot($business) : null,
            'onTrial'     => (bool) $business?->onTrial(),
            'trialEndsAt' => $business?->trial_ends_at,
            'stripeReady' => $this->stripe->isConfigured(),
            'hasCustomer' => ! empty($business?->stripe_customer_id),
        ]);
    }

    /** Public-facing pricing / plan-selection page. */
    public function pricing(Request $request)
    {
        // Nav-hidden but was reachable behind auth alone (no BILLING_ENABLED
        // check) — the full checkout/webhook surface was live attack/
        // maintenance surface with no active use in agency mode.
        abort_unless((bool) config('billing.enabled'), 404);

        $business = $request->user()?->business;

        return view('billing.pricing', [
            'plans'       => Plan::active()->get(),
            'business'    => $business,
            'currentPlan' => $business?->currentPlan(),
            'stripeReady' => $this->stripe->isConfigured(),
        ]);
    }

    /** Start a Stripe Checkout session for the chosen plan. */
    public function checkout(Request $request, Plan $plan)
    {
        abort_unless((bool) config('billing.enabled'), 404);

        $business = $request->user()->business;

        if (! $business) {
            return redirect('/billing')->with('error', 'No business is associated with your account.');
        }

        if ($plan->isFree()) {
            return redirect('/billing')->with('status', 'You are already on the free plan.');
        }

        if (! $this->stripe->isConfigured() || empty($plan->stripe_price_id)) {
            return redirect('/billing')->with('error', 'Billing is not configured yet. Please contact support.');
        }

        $url = $this->stripe->createCheckoutSession(
            $business,
            $plan,
            url('/billing/success?session_id={CHECKOUT_SESSION_ID}'),
            url('/billing/cancel'),
            $request->user()->email,
        );

        if (! $url) {
            return redirect('/billing')->with('error', 'Could not start checkout. Please try again.');
        }

        return redirect()->away($url);
    }

    public function success(Request $request)
    {
        return redirect('/dashboard/billing')
            ->with('status', 'Thanks for subscribing! Your plan is being activated.');
    }

    public function cancel(Request $request)
    {
        return redirect('/billing')->with('status', 'Checkout cancelled — no charge was made.');
    }

    /** Redirect to the Stripe Billing Portal for self-service management. */
    public function portal(Request $request)
    {
        abort_unless((bool) config('billing.enabled'), 404);

        $business = $request->user()->business;

        if (! $business || ! $this->stripe->isConfigured() || empty($business->stripe_customer_id)) {
            return redirect('/dashboard/billing')->with('error', 'No billing account found yet.');
        }

        $url = $this->stripe->createBillingPortalSession($business, url('/dashboard/billing'));

        return $url
            ? redirect()->away($url)
            : redirect('/dashboard/billing')->with('error', 'Could not open the billing portal.');
    }

    /** Stripe webhook — signature-verified, stateless (routes/api.php). */
    public function webhook(Request $request): JsonResponse
    {
        $payload   = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');

        if (! $this->stripe->verifyWebhookSignature($payload, $sigHeader)) {
            Log::warning('Stripe webhook signature verification failed');
            return response()->json(['error' => 'invalid signature'], 400);
        }

        $event  = json_decode($payload, true) ?: [];
        $type   = $event['type'] ?? '';
        $object = $event['data']['object'] ?? [];

        try {
            switch ($type) {
                case 'checkout.session.completed':
                    $subId = $object['subscription'] ?? null;
                    if ($subId) {
                        $stripeSub = $this->stripe->retrieveSubscription($subId);
                        if ($stripeSub) {
                            // Carry checkout metadata onto the subscription for resolution.
                            $stripeSub['metadata'] = array_merge(
                                $stripeSub['metadata'] ?? [],
                                $object['metadata'] ?? []
                            );
                            $this->subscriptions->syncFromStripe($stripeSub);
                        }
                    }
                    break;

                case 'customer.subscription.created':
                case 'customer.subscription.updated':
                    $this->subscriptions->syncFromStripe($object);
                    break;

                case 'customer.subscription.deleted':
                    $this->subscriptions->markCanceled($object);
                    break;

                case 'invoice.payment_failed':
                    $this->subscriptions->markPastDue($object['subscription'] ?? null);
                    break;
            }
        } catch (\Throwable $e) {
            Log::error('Stripe webhook handling error', ['type' => $type, 'error' => $e->getMessage()]);
            // Return 200 so Stripe doesn't hammer retries on a bug we'll fix forward.
            return response()->json(['received' => true, 'handled' => false]);
        }

        return response()->json(['received' => true]);
    }
}
