<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-tenant credential storage.
 *
 * business_id is nullable:
 *   - NULL = platform-default credential (one row per (provider, env_key)).
 *   - UUID = business-specific override (one row per (business_id, provider, env_key)).
 *
 * Lookup precedence in ApiCredentialService::retrieve():
 *   business override → platform default → env() fallback.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_credentials', function (Blueprint $table) {
            $table->uuid('business_id')->nullable()->index()->after('id');
        });

        // Drop the old (provider, env_key) unique — replaced by composite below.
        Schema::table('api_credentials', function (Blueprint $table) {
            $table->dropUnique(['provider', 'env_key']);
        });

        // PostgreSQL 15+: treat NULL as a distinct value in the unique index
        // so we get exactly one platform-default row per (provider, env_key).
        DB::statement('CREATE UNIQUE INDEX api_credentials_tenant_key_unique
                       ON api_credentials (business_id, provider, env_key)
                       NULLS NOT DISTINCT');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS api_credentials_tenant_key_unique');

        Schema::table('api_credentials', function (Blueprint $table) {
            $table->unique(['provider', 'env_key']);
            $table->dropColumn('business_id');
        });
    }
};
