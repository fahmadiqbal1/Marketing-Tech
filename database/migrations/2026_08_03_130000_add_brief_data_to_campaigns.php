<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The canonical typed campaign brief (App\Briefs\CampaignBrief).
 *
 * Column roles, so these three never get confused again:
 *   brief       (text)  — the operator's free-form ask, exactly as typed
 *   brief_data  (jsonb) — the canonical typed contract every module consumes
 *   concept     (jsonb) — legacy projection, now DERIVED from brief_data
 *
 * No backfill: CampaignBrief::fromCampaign() adapts a concept-only campaign on
 * read, and marks it schema_version = 'legacy-concept' so consumers can tell an
 * adapted brief from an authored one instead of silently treating a lossy
 * conversion as complete.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('campaigns')) {
            return;
        }

        Schema::table('campaigns', function (Blueprint $table) {
            if (! Schema::hasColumn('campaigns', 'brief_data')) {
                $table->jsonb('brief_data')->nullable();
            }
            if (! Schema::hasColumn('campaigns', 'brief_version')) {
                $table->string('brief_version', 32)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('campaigns')) {
            return;
        }

        Schema::table('campaigns', function (Blueprint $table) {
            foreach (['brief_data', 'brief_version'] as $column) {
                if (Schema::hasColumn('campaigns', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
