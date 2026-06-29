<?php

namespace App\Http\Middleware;

use App\Services\Billing\PlanGate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware: gate access to a plan feature.
 *   Route::get(...)->middleware('feature:inbound_engagement');
 * Passes through when billing enforcement is off (everyone allowed).
 */
class RequiresFeature
{
    public function __construct(private readonly PlanGate $gate) {}

    public function handle(Request $request, Closure $next, string $feature): Response
    {
        $business = $request->user()?->business;

        if ($business && $this->gate->feature($business, $feature)) {
            return $next($request);
        }

        // No business or feature not in plan.
        if (! $business || ! $this->gate->enforcing()) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message'  => 'This feature requires a higher plan.',
                'feature'  => $feature,
                'upgrade'  => route('billing.pricing'),
            ], 402);
        }

        return redirect()->route('billing.pricing')
            ->with('error', 'That feature requires a higher plan. Pick one below to unlock it.');
    }
}
