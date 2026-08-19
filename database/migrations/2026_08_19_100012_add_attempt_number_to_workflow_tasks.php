<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gate 3 (orchestration determinism & recovery), ADR-0004 / G3-1 decision 1+3:
 * every retry attempt of a task now gets a distinct number. Without this, a
 * late callback from a stale attempt (an agent job that finally responds
 * after its task was already reaped-and-retried by reapTimedOutTasks()) had
 * no way to be told apart from the current attempt, and could silently
 * overwrite a task that had already moved on. Incremented on every claim
 * (WorkflowTaskRunner::execute()); stamped into the dispatched AgentJob's
 * metadata so RunAgentJob's async callback can prove it's still reporting
 * for the CURRENT attempt before recordAsyncCompletion()/recordAsyncFailure()
 * are allowed to mutate the task.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflow_tasks', function (Blueprint $table) {
            $table->unsignedInteger('attempt_number')->default(0)->after('retry_count');
        });
    }

    public function down(): void
    {
        Schema::table('workflow_tasks', function (Blueprint $table) {
            $table->dropColumn('attempt_number');
        });
    }
};
