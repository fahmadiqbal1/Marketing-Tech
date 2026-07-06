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
            // Core AI-provider credentials (Anthropic/OpenAI/Gemini/custom-platform
            // keys) must survive a tenant purge at platform level — otherwise the
            // whole app loses its only copy of a key the moment the tenant who
            // happened to save it gets wiped. Do this BEFORE the generic sweep
            // below, which would otherwise hard-delete every api_credentials row
            // still scoped to this business.
            $this->rescopeCoreCredentials($businessId);

            $deleted = [];
            foreach ($this->tablesWithBusinessId() as $table) {
                $n = $this->scopedQuery($table, $businessId)->delete();
                if ($n > 0) {
                    $deleted[$table] = $n;
                }
            }
            $deleted['businesses'] = DB::table('businesses')->where('id', $businessId)->delete();

            // scopedQuery() deliberately excludes superadmins from the users
            // sweep above so the agency operator survives — but that leaves
            // their business_id dangling now that the business row is gone.
            // Clear it so nothing downstream resolves a dead tenant.
            DB::table('users')
                ->where('business_id', $businessId)
                ->where('role', 'superadmin')
                ->update(['business_id' => null]);

            return $deleted;
        });
    }

    /**
     * Re-scope core AI-provider credentials to platform level (business_id
     * NULL) instead of letting them fall into the generic per-table purge
     * sweep. If a platform-level row for the same (provider, env_key) already
     * exists, the tenant-scoped duplicate is dropped instead (the unique index
     * on (business_id, provider, env_key) — NULLS NOT DISTINCT — forbids two
     * platform-level rows for the same key).
     */
    private function rescopeCoreCredentials(string $businessId): void
    {
        $rows = DB::table('api_credentials')->where('business_id', $businessId)->get();

        foreach ($rows as $row) {
            if (! ApiCredentialService::isCoreProviderEnvKey($row->env_key)) {
                continue; // tenant-only secret — swept by the generic loop below
            }

            $platformExists = DB::table('api_credentials')
                ->whereNull('business_id')
                ->where('provider', $row->provider)
                ->where('env_key', $row->env_key)
                ->exists();

            if ($platformExists) {
                DB::table('api_credentials')->where('id', $row->id)->delete();
            } else {
                DB::table('api_credentials')->where('id', $row->id)->update(['business_id' => null]);
            }
        }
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
