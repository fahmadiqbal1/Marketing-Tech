<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Custom careers domain (CNAME) per tenant. A client can point e.g.
 * careers.calengsol.com at the platform; the ResolveCareersDomain middleware
 * maps that Host header to this business and serves its careers pages at the
 * domain root — the client's own domain stays in the address bar (no redirect).
 *
 * Home = `businesses` (NOT business_profiles): a DNS host maps 1:1 to a tenant
 * exactly like `slug` already does here, the routing middleware resolves a
 * Business (not a content profile), and business_profiles holds content-
 * generation dimensions (identity / brand voice / …) where an infra hostname
 * would be semantically out of place.
 *
 * Nullable + unique — Postgres allows multiple NULLs, so only tenants that
 * actually configure a domain occupy the namespace.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('careers_domain')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropUnique(['careers_domain']);
            $table->dropColumn('careers_domain');
        });
    }
};
