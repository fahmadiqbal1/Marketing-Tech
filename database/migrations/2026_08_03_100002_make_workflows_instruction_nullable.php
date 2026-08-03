<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `workflows.instruction` was created NOT NULL in 2024_01_01_000001 and then
 * superseded by `input_payload` in 2024_01_01_000018 — but the NOT NULL
 * constraint was never dropped, and no caller has written the column since.
 *
 * The result: EVERY Workflow::create() raised
 *   SQLSTATE[23502] null value in column "instruction"
 * so WorkflowDispatcher::dispatch(), AgentOrchestrator::dispatchWorkflow() and
 * therefore POST /api/workflows could never succeed. No test covered workflow
 * creation, so it stayed invisible.
 *
 * input_payload is the source of truth; the legacy column is kept (readers may
 * still reference it) but is now nullable and backfilled by Workflow::creating().
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('workflows') || ! Schema::hasColumn('workflows', 'instruction')) {
            return;
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE workflows ALTER COLUMN instruction DROP NOT NULL');
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('workflows') || ! Schema::hasColumn('workflows', 'instruction')) {
            return;
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("UPDATE workflows SET instruction = '' WHERE instruction IS NULL");
            DB::statement('ALTER TABLE workflows ALTER COLUMN instruction SET NOT NULL');
        }
    }
};
