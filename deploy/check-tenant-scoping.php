<?php

/**
 * CI guard: an UNQUALIFIED withoutGlobalScope(s) call on a route-parameter
 * lookup in an HTTP controller.
 *
 * Dropping the global scope is often legitimate. BusinessScope is a deliberate
 * no-op in queue-worker context (no auth session), so worker code must filter
 * business_id explicitly anyway, and cross-tenant admin/reconciliation reads
 * are real requirements. A queue job that looks up a UUID handed to it by
 * already-tenant-scoped dispatching code is likewise fine.
 *
 * The dangerous shape is narrower and specific: an HTTP controller dropping
 * the scope to look up an id that came from the REQUEST, without then
 * checking the row belongs to the caller. That converts "my record" into
 * "any tenant's record", and it is directly exploitable because the attacker
 * chooses the id.
 *
 * This is not hypothetical. Adversarial audit, 2026-08-21:
 *   DashboardController::apiTestSocialAccount()
 *       SocialAccount::withoutGlobalScopes()->findOrFail($id)
 *   reachable at POST /dashboard/api/social-accounts/{id}/test behind nothing
 *   but `auth` — any authenticated tenant could run a live connection test
 *   against another tenant's account AND mutate its connection_healthy /
 *   last_error fields via the update() that followed.
 *
 * Contrast the correct pattern in the same file, which this guard accepts:
 *   apiDeleteCalendarEntry() drops the scope for the lookup, then explicitly
 *   compares $entry->business_id against the authenticated user's before
 *   acting.
 *
 * Heuristic: within a controller, for each withoutGlobalScope* call, scan the
 * following ~20 lines for any tenant constraint or ownership check. If none
 * exists, fail. Allowlist by file for surfaces that are cross-tenant by design.
 *
 * Usage: php deploy/check-tenant-scoping.php
 */

$root = dirname(__DIR__);

/** Controllers that are cross-tenant BY DESIGN, with the reason. */
$ALLOWED = [
    'app/Http/Controllers/PortfolioController.php'  => 'Superadmin portfolio cockpit — reads across all tenants by design (IsSuperAdmin middleware).',
    'app/Http/Controllers/AdminController.php'      => 'Operator console — administering other tenants is the entire purpose (IsSuperAdmin middleware).',
    'app/Http/Controllers/OperationsController.php' => 'Exception queue — scopes to auth()->user()->business_id in its own when() clauses; superadmin sees all.',
    'app/Http/Controllers/CareersController.php'    => 'Public careers pages — resolves the tenant from the URL slug/domain, then scopes every query to it.',
];

/** Anything indicating the tenant was constrained or ownership verified. */
const TENANT_MARKERS = '/business_id|forBusiness|forTenant|requireTenant|isSuperAdmin|Gate::|authorize\(/i';

$offenders = [];

$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root . '/app/Http/Controllers', FilesystemIterator::SKIP_DOTS)
);

foreach ($iterator as $file) {
    if (! $file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }

    $rel = str_replace($root . '/', '', $file->getPathname());

    if (isset($ALLOWED[$rel])) {
        continue;
    }

    $lines = file($file->getPathname());

    foreach ($lines as $i => $line) {
        if (! str_contains($line, 'withoutGlobalScope')) {
            continue;
        }

        // Ignore matches inside comments — those are usually explaining why
        // the scope is NOT being dropped.
        $trimmed = ltrim($line);
        if (str_starts_with($trimmed, '*') || str_starts_with($trimmed, '//')) {
            continue;
        }

        // Look ahead far enough to see a "lookup, then verify ownership"
        // pattern, which is correct and common.
        $window = implode('', array_slice($lines, $i, 20));

        if (preg_match(TENANT_MARKERS, $window)) {
            continue;
        }

        $offenders[] = sprintf(
            "%s:%d  %s",
            $rel,
            $i + 1,
            trim(preg_replace('/\s+/', ' ', $line))
        );
    }
}

if ($offenders) {
    fwrite(STDERR, "\nUnqualified withoutGlobalScope() on a controller lookup.\n\n");
    fwrite(STDERR, "An HTTP controller dropping the tenant scope to look up a request-supplied id,\n");
    fwrite(STDERR, "without then verifying the row belongs to the caller, lets any authenticated\n");
    fwrite(STDERR, "tenant read or mutate another tenant's record. See the header of\n");
    fwrite(STDERR, "deploy/check-tenant-scoping.php for the live P0 this shape caused.\n\n");
    fwrite(STDERR, "Fix by removing withoutGlobalScopes(), or verify ownership explicitly\n");
    fwrite(STDERR, "(compare \$row->business_id to the authenticated user's), or — for a surface\n");
    fwrite(STDERR, "that is cross-tenant by design — add the file to \$ALLOWED with a reason.\n\n");
    foreach ($offenders as $o) {
        fwrite(STDERR, "  - {$o}\n");
    }
    fwrite(STDERR, "\n");
    exit(1);
}

echo "Tenant-scoping guard: OK\n";
