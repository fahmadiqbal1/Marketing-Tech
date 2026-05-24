<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant-scope media_assets so photos/videos uploaded via Telegram
 * are attached to the correct business and visible only to that tenant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_assets', function (Blueprint $table) {
            if (! Schema::hasColumn('media_assets', 'business_id')) {
                $table->uuid('business_id')->nullable()->index()->after('id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('media_assets', function (Blueprint $table) {
            if (Schema::hasColumn('media_assets', 'business_id')) {
                $table->dropColumn('business_id');
            }
        });
    }
};
