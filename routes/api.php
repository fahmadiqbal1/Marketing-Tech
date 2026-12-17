<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\TelegramController;

/*
|--------------------------------------------------------------------------
| Telegram Webhook — no auth, verified by HMAC secret header
|--------------------------------------------------------------------------
*/
// Tenant-keyed: {businessSlug} resolves to the specific business that owns the bot.
// Slug regex matches MIXED CASE because Str::random(6) appended in AuthController
// produces alphanumeric mixed-case suffixes like 'aviva-healthcare-SC7F3G'.
Route::post('/webhook/telegram/{businessSlug}', [TelegramController::class, 'webhook'])
    ->name('telegram.webhook')
    ->where('businessSlug', '[A-Za-z0-9-]+')
    ->middleware('throttle:200,1');

// Stripe webhook — stateless, signature-verified inside the controller.
Route::post('/webhook/stripe', [\App\Http\Controllers\BillingController::class, 'webhook'])
    ->name('stripe.webhook')
    ->middleware('throttle:200,1');

// Inbound-email → candidate. Point your mail provider's inbound route (Mailgun
// Routes, Postmark inbound, SendGrid Inbound Parse) at this per-tenant URL.
Route::post('/webhook/inbound-email/{businessSlug}', [\App\Http\Controllers\CareersController::class, 'inboundEmail'])
    ->where('businessSlug', '[A-Za-z0-9-]+')
    ->middleware('throttle:120,1')
    ->name('careers.inbound-email');
