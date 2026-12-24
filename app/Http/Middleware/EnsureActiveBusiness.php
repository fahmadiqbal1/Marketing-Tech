<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks access for tenants whose business has been suspended (is_active = false)
 * by a platform operator, and for any non-operator login that has NO tenant.
 * Superadmins are exempt (so support can still log in).
 *
 * The tenant requirement is what makes the BusinessScope safe: it adds no filter
 * for a user without a business_id, so such a login would otherwise read every
 * client's rows. It fails closed here, once, for every route behind this middleware.
 */
class EnsureActiveBusiness
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->isSuperAdmin()) {
            if ($user->business_id === null) {
                abort(403, 'This login is not attached to a client account. Contact your operator.');
            }

            $business = $user->business;
            if (! $business) {
                abort(403, 'This login is not attached to a client account. Contact your operator.');
            }
            if (! $business->is_active) {
                if ($request->expectsJson()) {
                    return response()->json(['message' => 'This account is suspended. Please contact support.'], 403);
                }

                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect('/login')->withErrors([
                    'email' => 'This account is suspended. Please contact support.',
                ]);
            }
        }

        return $next($request);
    }
}
