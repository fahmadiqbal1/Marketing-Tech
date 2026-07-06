<?php

namespace App\Console\Commands;

use App\Services\ApiCredentialService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-time (and safe-to-repeat) cleanup for api_credentials rows whose
 * business_id points at a business that no longer exists — the state a
 * purged tenant leaves behind if TenantPurgeService::purge() ran before its
 * credential re-scoping was added (see CLAUDE.md "Credential scoping
 * integrity").
 *
 * Core AI-provider keys (Anthropic/OpenAI/Gemini/custom-platform) are
 * re-scoped to platform level (business_id NULL) instead of deleted — the
 * app may be relying on them right now via the env-fallback chain. Anything
 * else orphaned is a dead tenant's own secret and is deleted.
 *
 * Idempotent: once a row is re-scoped or deleted it's no longer orphaned, so
 * running this again finds nothing to do.
 *
 *   php artisan credentials:rescope-orphans
 */
class RescopeOrphanCredentials extends Command
{
    protected $signature   = 'credentials:rescope-orphans';
    protected $description = 'Re-scope or delete api_credentials rows whose business_id points at a deleted tenant';

    public function handle(): int
    {
        $orphans = DB::table('api_credentials')
            ->whereNotNull('business_id')
            ->whereNotIn('business_id', function ($q) {
                $q->select('id')->from('businesses');
            })
            ->get();

        if ($orphans->isEmpty()) {
            $this->info('No orphaned credential rows found.');
            return self::SUCCESS;
        }

        $actions = [];

        foreach ($orphans as $row) {
            if (! ApiCredentialService::isCoreProviderEnvKey($row->env_key)) {
                DB::table('api_credentials')->where('id', $row->id)->delete();
                $actions[] = [$row->id, $row->provider, $row->env_key, $row->business_id, 'deleted (dead tenant secret)'];
                continue;
            }

            $platformExists = DB::table('api_credentials')
                ->whereNull('business_id')
                ->where('provider', $row->provider)
                ->where('env_key', $row->env_key)
                ->exists();

            if ($platformExists) {
                DB::table('api_credentials')->where('id', $row->id)->delete();
                $actions[] = [$row->id, $row->provider, $row->env_key, $row->business_id, 'deleted (platform default already exists)'];
            } else {
                DB::table('api_credentials')->where('id', $row->id)->update(['business_id' => null]);
                $actions[] = [$row->id, $row->provider, $row->env_key, $row->business_id, 're-scoped to platform'];
            }
        }

        $this->table(['ID', 'Provider', 'Env Key', 'Orphan Business ID', 'Action'], $actions);
        $this->info(count($actions) . ' orphaned credential row(s) processed.');

        return self::SUCCESS;
    }
}
