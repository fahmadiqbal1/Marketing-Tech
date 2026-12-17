<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Stripe (native HTTP integration — see App\Services\Billing\StripeService)
    |--------------------------------------------------------------------------
    */

    'stripe' => [
        'key'            => env('STRIPE_KEY'),            // publishable key (pk_…)
        'secret'         => env('STRIPE_SECRET'),         // secret key (sk_…)
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'), // whsec_…
        'api_base'       => env('STRIPE_API_BASE', 'https://api.stripe.com/v1'),
    ],

    // PingPong (Pakistan-friendly gateway). Credentials are normally set via the
    // dashboard (DB) and bridged into this config by IntegrationCredentialServiceProvider.
    'pingpong' => [
        'merchant_id'    => env('PINGPONG_MERCHANT_ID'),
        'api_key'        => env('PINGPONG_API_KEY'),
        'api_secret'     => env('PINGPONG_API_SECRET'),
        'webhook_secret' => env('PINGPONG_WEBHOOK_SECRET'),
        'api_base'       => env('PINGPONG_API_BASE', 'https://api.pingpongx.com'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Social Media Platform Configuration
    |--------------------------------------------------------------------------
    */

    'social' => [
        'auto_post_enabled' => env('SOCIAL_AUTO_POST_ENABLED', false),
        'dry_run'           => env('SOCIAL_DRY_RUN', false),
    ],

    // OAuth callback URLs default to canonical /oauth/{platform}/callback under APP_URL.
    // Override via SOCIAL_*_REDIRECT_URI env vars only when you need a different host.

    'instagram' => [
        'client_id'     => env('SOCIAL_INSTAGRAM_CLIENT_ID'),
        'client_secret' => env('SOCIAL_INSTAGRAM_CLIENT_SECRET'),
        'redirect_uri'  => env('SOCIAL_INSTAGRAM_REDIRECT_URI', rtrim(env('APP_URL', ''), '/') . '/oauth/instagram/callback'),
    ],

    'twitter' => [
        'client_id'     => env('SOCIAL_TWITTER_CLIENT_ID'),
        'client_secret' => env('SOCIAL_TWITTER_CLIENT_SECRET'),
        'bearer_token'  => env('SOCIAL_TWITTER_BEARER_TOKEN'),
        'redirect_uri'  => env('SOCIAL_TWITTER_REDIRECT_URI', rtrim(env('APP_URL', ''), '/') . '/oauth/twitter/callback'),
    ],

    'linkedin' => [
        'client_id'     => env('SOCIAL_LINKEDIN_CLIENT_ID'),
        'client_secret' => env('SOCIAL_LINKEDIN_CLIENT_SECRET'),
        'redirect_uri'  => env('SOCIAL_LINKEDIN_REDIRECT_URI', rtrim(env('APP_URL', ''), '/') . '/oauth/linkedin/callback'),
    ],

    'facebook' => [
        'client_id'     => env('SOCIAL_FACEBOOK_CLIENT_ID'),
        'client_secret' => env('SOCIAL_FACEBOOK_CLIENT_SECRET'),
        'redirect_uri'  => env('SOCIAL_FACEBOOK_REDIRECT_URI', rtrim(env('APP_URL', ''), '/') . '/oauth/facebook/callback'),
    ],

    'tiktok' => [
        'client_key'    => env('SOCIAL_TIKTOK_CLIENT_KEY'),
        'client_secret' => env('SOCIAL_TIKTOK_CLIENT_SECRET'),
        'redirect_uri'  => env('SOCIAL_TIKTOK_REDIRECT_URI', rtrim(env('APP_URL', ''), '/') . '/oauth/tiktok/callback'),
    ],

    'youtube' => [
        'client_id'     => env('SOCIAL_YOUTUBE_CLIENT_ID'),
        'client_secret' => env('SOCIAL_YOUTUBE_CLIENT_SECRET'),
        'redirect_uri'  => env('SOCIAL_YOUTUBE_REDIRECT_URI', rtrim(env('APP_URL', ''), '/') . '/oauth/youtube/callback'),
    ],

    // Threads (Meta) — separate app from Facebook though hosted in same dashboard.
    // App ID 863712082802761 is already configured in the Aviva Marketing app
    // (Settings → Basic → Threads app ID).
    'threads' => [
        'client_id'     => env('SOCIAL_THREADS_CLIENT_ID'),
        'client_secret' => env('SOCIAL_THREADS_CLIENT_SECRET'),
        'redirect_uri'  => env('SOCIAL_THREADS_REDIRECT_URI', rtrim(env('APP_URL', ''), '/') . '/oauth/threads/callback'),
    ],

    // Bluesky uses per-user app passwords — no platform-level app credentials.
    // Mastodon is federated per-instance — credentials live on each SocialAccount.
    // Both are intentionally omitted here.

    // Geocoding for the patient-catchment map. Nominatim is the only provider implemented.
    'geocoder' => [
        'provider' => env('GEOCODER_PROVIDER', 'nominatim'),
    ],

];
