<?php

namespace App\Http\Middleware;

use App\Models\Business;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Custom careers-domain routing (CNAME support).
 *
 * When a request arrives on a Host that matches a business's `careers_domain`
 * (e.g. careers.calengsol.com), we resolve that business and internally rewrite
 * the request under the `_careers-domain` prefix so the dedicated careers routes
 * serve it — WITHOUT a redirect, so the client's own domain stays in the address
 * bar. Session / CSRF / throttle still apply via the normal `web` group because
 * the rewritten path is a real route in routes/web.php.
 *
 * Registered as an EARLY global middleware (bootstrap/app.php) so the rewrite
 * happens before routing. It is a no-op for every request whose Host is not a
 * configured careers domain (the overwhelming majority) — one 300s-cached lookup
 * that also caches negatives, so the main app domain never hits the DB here. The
 * domain→id mapping is self-healing: a cached id that no longer resolves (tenant
 * recreated / purged) is dropped and re-resolved once, never serving a ghost row.
 */
class ResolveCareersDomain
{
    /** Internal path prefix the careers-domain routes live under. */
    public const PREFIX = '_careers-domain';

    public function handle(Request $request, Closure $next): Response
    {
        $host = $this->normalizeHost($request->getHost());

        if ($host !== '') {
            $business = $this->resolveBusiness($host);
            if ($business !== null) {
                // Rewrite the path under the careers-domain namespace so the
                // dedicated routes match. The address bar is untouched (this is
                // an internal rewrite, not a redirect).
                $newPath = '/' . self::PREFIX . rtrim($request->getPathInfo(), '/');
                $qs = $request->getQueryString();
                $request->server->set('REQUEST_URI', $newPath . ($qs !== null ? '?' . $qs : ''));

                $rewritten = Request::createFromBase($request);
                $rewritten->attributes->set('careers_business', $business);

                return $next($rewritten);
            }
        }

        return $next($request);
    }

    /** Lower-case, drop any port, and ignore a leading www. */
    private function normalizeHost(string $host): string
    {
        $host = strtolower(trim($host));
        $host = (string) preg_replace('/:\d+$/', '', $host);        // strip :port
        return (string) preg_replace('/^www\./', '', $host);        // ignore www.
    }

    /**
     * Resolve a normalized host to its Business, cached 300s. Negatives are cached
     * as an empty string so non-careers hosts don't re-query every request. If a
     * cached id no longer resolves to a live business (tenant recreated/purged),
     * the mapping is self-healed and re-resolved once.
     */
    private function resolveBusiness(string $host): ?Business
    {
        $key = 'careers-domain:' . $host;

        $id = Cache::remember($key, 300, fn () => $this->lookupId($host) ?? '');
        if ($id === '') {
            return null;
        }

        $business = Business::find($id);
        if ($business !== null) {
            return $business;
        }

        // Stale mapping — drop it and resolve fresh exactly once.
        Cache::forget($key);
        $freshId = $this->lookupId($host);
        Cache::put($key, $freshId ?? '', 300);

        return $freshId !== null ? Business::find($freshId) : null;
    }

    private function lookupId(string $host): ?string
    {
        return Business::query()
            ->whereRaw('lower(careers_domain) = ?', [$host])
            ->value('id');
    }
}
