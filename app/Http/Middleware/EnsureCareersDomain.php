<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the internal `_careers-domain` routes: they may only be reached via a
 * genuine careers-domain rewrite (ResolveCareersDomain sets the `careers_business`
 * request attribute). A direct hit to `/_careers-domain/...` on the main app
 * domain has no such attribute → 404. Defense in depth for the CNAME routing.
 */
class EnsureCareersDomain
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->attributes->has('careers_business'), 404);

        return $next($request);
    }
}
