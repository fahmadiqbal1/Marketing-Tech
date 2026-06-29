<?php

return [
    'defaults' => [
        'guard'     => 'web',
        'passwords' => 'users',
    ],

    /*
    | When true, the EnsureEmailVerified middleware blocks dashboard access until
    | a user verifies their email. Default false so existing (pre-verification)
    | tenants are never locked out; flip on once a mailer is configured.
    */
    'require_email_verification' => (bool) env('AUTH_REQUIRE_EMAIL_VERIFICATION', false),

    'guards' => [
        'web' => [
            'driver'   => 'session',
            'provider' => 'users',
        ],
    ],

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model'  => App\Models\User::class,
        ],
    ],

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table'    => 'password_reset_tokens',
            'expire'   => 60,
            'throttle' => 60,
        ],
    ],

    'password_timeout' => 10800,
];
