<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `workflows.user_id` and `agent_jobs.user_id` are BIGINT — they hold the
 * *Telegram* user id, because the platform was Telegram-first. `users.id` is a
 * UUID.
 *
 * AgentController::createWorkflow passed `$request->user()?->id` (a UUID) into
 * that bigint parameter, so POST /api/workflows died with
 *   SQLSTATE[22P02] invalid input syntax for type bigint
 * before it ever reached the workflow engine.
 *
 * Rather than widen a column whose meaning is "Telegram user", this adds an
 * explicit `actor_user_id` for the authenticated application user, so a
 * workflow started from the web app has a real audit trail.
 */
return new class extends Migration
{
    private array $tables = ['workflows', 'agent_jobs'];

    public function up(): void
    {
        foreach ($this->tables as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'actor_user_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->uuid('actor_user_id')->nullable()->index();
                });
            }
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'actor_user_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropColumn('actor_user_id');
                });
            }
        }
    }
};
