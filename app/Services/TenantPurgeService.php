<?php

namespace App\Services;

use App\Models\Business;
use Illuminate\Support\Facades\DB;

/**
 * Permanently deletes a tenant and every row keyed to it.
 *
 * Single source of truth for tenant destruction, shared by:
 *   - AccountController::destroy (a tenant self-deleting their own account)
 *   - php artisan tenant:purge   (operator wiping a client for a fresh start)
 *   - AdminController::purgeTenant (the same, from the operator console)
 *
 * Uses Postgres information_schema to find every table carrying a business_id
 * column, so new tenant-scoped tables are covered automatically. Superadmin
 * users are NEVER deleted, even if one happens to be attached to the business.
 */
class TenantPurgeService
{
    /** Every public table that has a business_id column. */
    public function tablesWithBusinessId(): array
    {
        $rows = DB::select(
            "select table_name from information_schema.columns
             where column_name = 'business_id' and table_schema = 'public'"
        );

        return array_map(fn ($r) => $r->table_name, $rows);
    }

    /**
     * Dry-run: per-table count of rows that WOULD be deleted for this tenant,
     * plus the business row itself. Never mutates anything.
     *
     * @return array<string,int>  table name => row count (only non-zero tables)
     */
    public function preview(Business $business): array
    {
        $counts = [];
        foreach ($this->tablesWithBusinessId() as $table) {
            $count = $this->scopedQuery($table, $business->id)->count();
            if ($count > 0) {
                $counts[$table] = $count;
            }
        }
        $counts['businesses'] = 1; // the tenant row itself

        return $counts;
    }

    /**
     * Transactionally delete every row keyed to this tenant, then the business
     * row. Superadmin users survive. Returns per-table deleted counts.
     *
     * @return array<string,int>
     */
    public function purge(Business $business): array
    {
        $businessId = $business->id;

        return DB::transaction(function () use ($businessId) {
            $deleted = [];
            foreach ($this->tablesWithBusinessId() as $table) {
                $n = $this->scopedQuery($table, $businessId)->delete();
                if ($n > 0) {
                    $deleted[$table] = $n;
                }
            }
            $deleted['businesses'] = DB::table('businesses')->where('id', $businessId)->delete();

            return $deleted;
        });
    }

    /**
     * A delete/count query scoped to the tenant. The users table is special-
     * cased so superadmins (agency operators) are never swept up in a purge.
     */
    private function scopedQuery(string $table, string $businessId): \Illuminate\Database\Query\Builder
    {
        $query = DB::table($table)->where('business_id', $businessId);

        if ($table === 'users') {
            // Keep superadmins. NULL/other roles are treated as deletable.
            $query->where(function ($q) {
                $q->where('role', '!=', 'superadmin')->orWhereNull('role');
            });
        }

        return $query;
    }
}
