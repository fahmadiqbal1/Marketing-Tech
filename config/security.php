<?php

/*
|--------------------------------------------------------------------------
| Security headers
|--------------------------------------------------------------------------
| Applied by App\Http\Middleware\SecurityHeaders to every response.
| env() is used here intentionally — config files are the one place env()
| is safe (evaluated only when config is cached). Tune per environment.
*/

return [

    // Strict-Transport-Security — only emitted on HTTPS requests.
    'hsts' => [
        'enabled'            => (bool) env('SECURITY_HSTS_ENABLED', true),
        'max_age'            => (int) env('SECURITY_HSTS_MAX_AGE', 31536000), // 1 year
        'include_subdomains' => (bool) env('SECURITY_HSTS_INCLUDE_SUBDOMAINS', true),
        'preload'            => (bool) env('SECURITY_HSTS_PRELOAD', false),
    ],

    // Static headers. Set a value to null to omit it.
    'headers' => [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options'        => env('SECURITY_FRAME_OPTIONS', 'SAMEORIGIN'),
        'Referrer-Policy'        => env('SECURITY_REFERRER_POLICY', 'strict-origin-when-cross-origin'),
        'X-XSS-Protection'       => '0', // modern guidance: rely on CSP, disable legacy auditor
        'Cross-Origin-Opener-Policy' => env('SECURITY_COOP', 'same-origin-allow-popups'),
        'Permissions-Policy'     => env(
            'SECURITY_PERMISSIONS_POLICY',
            'camera=(), microphone=(), geolocation=(), browsing-topics=(), interest-cohort=()'
        ),
    ],

    /*
    | Content-Security-Policy.
    | The app loads Tailwind/Alpine/Chart.js/GSAP from CDNs, and Alpine.js
    | evaluates expressions via the Function constructor — so script-src must
    | include 'unsafe-eval' and 'unsafe-inline'. We still lock down object-src,
    | base-uri, frame-ancestors and form-action, which blocks the most common
    | clickjacking / base-tag / form-hijack vectors.
    */
    'csp' => [
        'enabled'     => (bool) env('SECURITY_CSP_ENABLED', true),
        'report_only' => (bool) env('SECURITY_CSP_REPORT_ONLY', false),
        'directives'  => [
            'default-src'     => "'self'",
            'base-uri'        => "'self'",
            'object-src'      => "'none'",
            'frame-ancestors' => "'self'",
            'form-action'     => "'self'",
            'script-src'      => "'self' 'unsafe-inline' 'unsafe-eval' https://cdn.tailwindcss.com https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://unpkg.com",
            'style-src'       => "'self' 'unsafe-inline' https://fonts.googleapis.com https://cdn.jsdelivr.net",
            'font-src'        => "'self' https://fonts.gstatic.com data:",
            'img-src'         => "'self' data: blob: https:",
            'connect-src'     => "'self' https:",
            'worker-src'      => "'self' blob:",
            'manifest-src'    => "'self'",
        ],
    ],
];
