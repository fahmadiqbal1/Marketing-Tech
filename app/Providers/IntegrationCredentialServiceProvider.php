<?php

namespace App\Providers;

use App\Services\ApiCredentialService;
use Illuminate\Support\ServiceProvider;

/**
 * Bridges Mail (SMTP) and payment-gateway credentials stored in the DB (set via
 * the dashboard Settings page) onto Laravel's runtime config. Mirrors
 * SocialCredentialServiceProvider so operators configure everything from the UI
 * — no .env editing — and it stays correct after `php artisan config:cache`.
 */
class IntegrationCredentialServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        try {
            $creds = $this->app->make(ApiCredentialService::class);

            // envKey (DB) → config path
            $map = [
                // Mail / SMTP
                'MAIL_MAILER'        => 'mail.default',
                'MAIL_HOST'          => 'mail.mailers.smtp.host',
                'MAIL_PORT'          => 'mail.mailers.smtp.port',
                'MAIL_USERNAME'      => 'mail.mailers.smtp.username',
                'MAIL_PASSWORD'      => 'mail.mailers.smtp.password',
                'MAIL_ENCRYPTION'    => 'mail.mailers.smtp.encryption',
                'MAIL_FROM_ADDRESS'  => 'mail.from.address',
                'MAIL_FROM_NAME'     => 'mail.from.name',

                // Payment gateway selector + credentials
                'BILLING_GATEWAY'         => 'billing.gateway',
                'STRIPE_SECRET'           => 'services.stripe.secret',
                'STRIPE_KEY'              => 'services.stripe.key',
                'STRIPE_WEBHOOK_SECRET'   => 'services.stripe.webhook_secret',
                'PINGPONG_MERCHANT_ID'    => 'services.pingpong.merchant_id',
                'PINGPONG_API_KEY'        => 'services.pingpong.api_key',
                'PINGPONG_API_SECRET'     => 'services.pingpong.api_secret',
                'PINGPONG_WEBHOOK_SECRET' => 'services.pingpong.webhook_secret',
            ];

            $overrides = [];
            foreach ($map as $envKey => $configPath) {
                $val = $creds->retrieve($envKey);
                if ($val !== null && $val !== '') {
                    $overrides[$configPath] = $val;
                }
            }

            if ($overrides) {
                config($overrides);
            }
        } catch (\Throwable) {
            // DB unavailable (e.g. during migrate) — env() defaults remain active.
        }
    }
}
