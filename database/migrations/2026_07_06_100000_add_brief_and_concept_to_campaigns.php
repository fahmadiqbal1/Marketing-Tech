<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campaign generate→review→act loop (FINAL_PLAN.md C7):
 *   - `brief`   — operator's free-text "what do you want this campaign to achieve".
 *   - `concept` — the AI-generated plan (objective/KPI/audience/channels/key
 *     messages/sample posts/schedule/rationale) + a `revisions` array appended
 *     on every "Improve" round + a `denied` block on "Deny".
 *
 * `status` is a plain string(50) column (no DB enum/check constraint — see
 * 2024_01_01_000008_create_campaigns_table.php), so it already safely accepts
 * the new values this loop introduces: generating, review, archived
 * (draft/active/paused/completed already existed). Nothing to migrate there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->text('brief')->nullable()->after('name');
            $table->jsonb('concept')->nullable()->default(null)->after('brief');
        });
    }

    public function down(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn(['brief', 'concept']);
        });
    }
};
