<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks access for tenants whose business has been suspended (is_active = false)
 * by a platform operator. Superadmins are exempt (so support can still log in).
 */
class EnsureActiveBusiness
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->isSuperAdmin()) {
            $business = $user->business;
            if ($business && ! $business->is_active) {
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
