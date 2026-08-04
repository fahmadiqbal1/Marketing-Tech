<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `experiments` had no tenant column, so every client's experiments shared one
 * pool — the same class of gap the spine work closed for workflows.
 *
 * Backfilled from parent_campaign_id where that is unambiguous; the rest stay
 * NULL (platform-level) rather than being guessed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('experiments') || Schema::hasColumn('experiments', 'business_id')) {
            return;
        }

        Schema::table('experiments', function (Blueprint $table) {
            $table->uuid('business_id')->nullable()->index()->after('id');
        });

        DB::statement(<<<'SQL'
            UPDATE experiments e
            SET business_id = c.business_id
            FROM campaigns c
            WHERE e.parent_campaign_id = c.id
              AND e.business_id IS NULL
              AND c.business_id IS NOT NULL
        SQL);
    }

    public function down(): void
    {
        if (Schema::hasTable('experiments') && Schema::hasColumn('experiments', 'business_id')) {
            Schema::table('experiments', function (Blueprint $table) {
                $table->dropColumn('business_id');
            });
        }
    }
};
