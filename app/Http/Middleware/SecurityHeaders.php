<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies baseline security headers (CSP, HSTS, X-Frame-Options, etc.) to every
 * response. Driven entirely by config/security.php so policy can be tuned per
 * environment without code changes.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        // Some responses (e.g. streamed/binary downloads) don't expose a headers bag
        // we should mutate; guard defensively.
        if (! method_exists($response, 'headers') && ! property_exists($response, 'headers')) {
            return $response;
        }

        $this->applyStaticHeaders($response);
        $this->applyHsts($request, $response);
        $this->applyCsp($response);

        return $response;
    }

    private function applyStaticHeaders(Response $response): void
    {
        foreach ((array) config('security.headers', []) as $name => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            // Don't clobber a header a specific response intentionally set.
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }
    }

    private function applyHsts(Request $request, Response $response): void
    {
        $hsts = (array) config('security.hsts', []);
        if (empty($hsts['enabled']) || ! $request->isSecure()) {
            return;
        }

        $value = 'max-age=' . (int) ($hsts['max_age'] ?? 31536000);
        if (! empty($hsts['include_subdomains'])) {
            $value .= '; includeSubDomains';
        }
        if (! empty($hsts['preload'])) {
            $value .= '; preload';
        }

        $response->headers->set('Strict-Transport-Security', $value);
    }

    private function applyCsp(Response $response): void
    {
        $csp = (array) config('security.csp', []);
        if (empty($csp['enabled'])) {
            return;
        }

        $directives = (array) ($csp['directives'] ?? []);
        if (empty($directives)) {
            return;
        }

        $policy = collect($directives)
            ->map(fn ($value, $name) => trim($name . ' ' . $value))
            ->implode('; ');

        $header = ! empty($csp['report_only'])
            ? 'Content-Security-Policy-Report-Only'
            : 'Content-Security-Policy';

        if (! $response->headers->has($header)) {
            $response->headers->set($header, $policy);
        }
    }
}
