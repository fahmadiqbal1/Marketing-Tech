<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Redirects users whose business hasn't completed the onboarding wizard
 * to /onboarding (unless they're already on it, or it's an API call).
 *
 * "Completed" means business.settings.onboarding_completed === true,
 * which the user sets by clicking through (or explicitly skipping) the wizard.
 */
class EnsureOnboarded
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();
        if (! $user || ! $user->business) {
            return $next($request);
        }

        // Don't gate JSON API calls — only the page views.
        if ($request->expectsJson() || $request->is('dashboard/api/*')) {
            return $next($request);
        }

        $completed = (bool) ($user->business->settings['onboarding_completed'] ?? false);
        if ($completed) {
            return $next($request);
        }

        return redirect('/onboarding');
    }
}
