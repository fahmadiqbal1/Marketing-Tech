<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces email verification ONLY when config('auth.require_email_verification')
 * is true. This lets the full verification flow ship without locking out existing
 * (pre-verification) tenants until an operator deliberately turns it on.
 */
class EnsureEmailVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('auth.require_email_verification', false)) {
            return $next($request);
        }

        $user = $request->user();

        if ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Your email address is not verified.'], 409);
            }

            return redirect()->route('verification.notice');
        }

        return $next($request);
    }
}
