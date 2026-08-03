<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-client autonomy: draft_only | approval_required | guarded_auto | suspended.
 *
 * Plain string (no DB enum/check) to match `campaigns.status` — adding a level
 * should not need a migration. The authority on valid values is
 * App\Governance\AutonomyLevel.
 *
 * Defaults to approval_required: existing clients keep needing a human for
 * everything outbound, which is what they had before this existed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('businesses') && ! Schema::hasColumn('businesses', 'autonomy_level')) {
            Schema::table('businesses', function (Blueprint $table) {
                $table->string('autonomy_level', 32)->default('approval_required')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('businesses') && Schema::hasColumn('businesses', 'autonomy_level')) {
            Schema::table('businesses', function (Blueprint $table) {
                $table->dropColumn('autonomy_level');
            });
        }
    }
};
