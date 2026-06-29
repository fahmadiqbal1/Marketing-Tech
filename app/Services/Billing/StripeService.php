<?php

namespace App\Services\Billing;

use App\Models\Business;
use App\Models\Plan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Native Stripe integration over the HTTP API (no SDK — matches the codebase's
 * house style of raw platform calls). All methods degrade gracefully when Stripe
 * is not configured so the app remains fully functional in self-hosted/dev mode.
 */
class StripeService
{
    public function isConfigured(): bool
    {
        return ! empty(config('services.stripe.secret'));
    }

    private function base(): string
    {
        return rtrim((string) config('services.stripe.api_base', 'https://api.stripe.com/v1'), '/');
    }

    private function client()
    {
        return Http::asForm()
            ->withToken((string) config('services.stripe.secret'))
            ->acceptJson()
            ->timeout(30);
    }

    /** Get-or-create the Stripe customer for a business; persists the id. */
    public function ensureCustomer(Business $business, ?string $email = null): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        if (! empty($business->stripe_customer_id)) {
            return $business->stripe_customer_id;
        }

        try {
            $resp = $this->client()->post($this->base() . '/customers', array_filter([
                'name'                 => $business->name,
                'email'                => $email,
                'metadata[business_id]' => $business->id,
            ]));

            if ($resp->failed()) {
                Log::warning('Stripe createCustomer failed', ['body' => $resp->body()]);
                return null;
            }

            $id = $resp->json('id');
            $business->forceFill(['stripe_customer_id' => $id])->save();

            return $id;
        } catch (\Throwable $e) {
            Log::error('Stripe ensureCustomer error', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /** Create a Checkout Session for a subscription; returns the hosted URL. */
    public function createCheckoutSession(Business $business, Plan $plan, string $successUrl, string $cancelUrl, ?string $email = null): ?string
    {
        if (! $this->isConfigured() || empty($plan->stripe_price_id)) {
            return null;
        }

        $customer = $this->ensureCustomer($business, $email);

        $params = [
            'mode'                       => 'subscription',
            'success_url'                => $successUrl,
            'cancel_url'                 => $cancelUrl,
            'line_items[0][price]'       => $plan->stripe_price_id,
            'line_items[0][quantity]'    => 1,
            'client_reference_id'        => $business->id,
            'metadata[business_id]'      => $business->id,
            'metadata[plan_id]'          => $plan->id,
            'subscription_data[metadata][business_id]' => $business->id,
            'subscription_data[metadata][plan_id]'     => $plan->id,
        ];

        if ($customer) {
            $params['customer'] = $customer;
        } elseif ($email) {
            $params['customer_email'] = $email;
        }

        if ($plan->trial_days > 0) {
            $params['subscription_data[trial_period_days]'] = $plan->trial_days;
        }

        try {
            $resp = $this->client()->post($this->base() . '/checkout/sessions', $params);
            if ($resp->failed()) {
                Log::warning('Stripe createCheckoutSession failed', ['body' => $resp->body()]);
                return null;
            }

            return $resp->json('url');
        } catch (\Throwable $e) {
            Log::error('Stripe checkout error', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /** Create a Billing Portal session so the customer can self-manage. */
    public function createBillingPortalSession(Business $business, string $returnUrl): ?string
    {
        if (! $this->isConfigured() || empty($business->stripe_customer_id)) {
            return null;
        }

        try {
            $resp = $this->client()->post($this->base() . '/billing_portal/sessions', [
                'customer'   => $business->stripe_customer_id,
                'return_url' => $returnUrl,
            ]);
            if ($resp->failed()) {
                Log::warning('Stripe billing portal failed', ['body' => $resp->body()]);
                return null;
            }

            return $resp->json('url');
        } catch (\Throwable $e) {
            Log::error('Stripe portal error', ['error' => $e->getMessage()]);
            return null;
        }
    }

    public function retrieveSubscription(string $subscriptionId): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            $resp = $this->client()->get($this->base() . '/subscriptions/' . $subscriptionId);
            return $resp->successful() ? $resp->json() : null;
        } catch (\Throwable $e) {
            Log::error('Stripe retrieveSubscription error', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Verify a Stripe webhook signature (t=…,v1=… scheme) without the SDK.
     * Returns true when the signature is valid within the tolerance window.
     */
    public function verifyWebhookSignature(string $payload, ?string $sigHeader, int $toleranceSeconds = 300): bool
    {
        $secret = (string) config('services.stripe.webhook_secret');
        if ($secret === '' || empty($sigHeader)) {
            return false;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $sigHeader) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, null);
            if ($k === 't') {
                $timestamp = $v;
            } elseif ($k === 'v1') {
                $signatures[] = $v;
            }
        }

        if ($timestamp === null || empty($signatures)) {
            return false;
        }

        if (abs(time() - (int) $timestamp) > $toleranceSeconds) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);

        foreach ($signatures as $sig) {
            if (hash_equals($expected, (string) $sig)) {
                return true;
            }
        }

        return false;
    }
}
