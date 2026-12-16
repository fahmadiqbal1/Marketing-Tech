<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts a route to a client's owner/admin logins (and platform operators).
 *
 * Staff logins added by an operator carry role `user`: they can run the
 * day-to-day work (approve content, manage campaigns and candidates) but not
 * touch what holds the client's keys or widens what agents can reach —
 * credentials, integrations, tool servers, agent prompts, bot pairing.
 */
class IsTenantAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->user()?->role, ['admin', 'superadmin'], true)) {
            abort(403, 'This action is limited to account owners.');
        }

        return $next($request);
    }
}
