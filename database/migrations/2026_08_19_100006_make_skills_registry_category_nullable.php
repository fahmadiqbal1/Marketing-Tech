<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SkillExecutorService::syncRegistry() never set `category` — a NOT NULL
 * column with no default — for any skill class. The 8 legacy skills only
 * avoided a crash because SkillsRegistrySeeder gives them a row with a
 * category BEFORE syncRegistry() ever runs; the 7 App\Skills\Marketing\*
 * classes have no seeder row at all, so a first sync would insert into a
 * NOT NULL column with no value and fail outright.
 *
 * This system (the executable skill_exec path) is currently unreachable in
 * production — WorkflowDispatcher::dispatch(), its only producer, has zero
 * callers — and is being deliberately left that way for now (see the
 * 2026-08-19 remediation plan). This migration only removes the crash risk
 * so the class is safe to touch/sync without a design decision being forced
 * by a schema constraint; it does not activate anything.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE skills_registry ALTER COLUMN category DROP NOT NULL');
    }

    public function down(): void
    {
        DB::statement("UPDATE skills_registry SET category = 'general' WHERE category IS NULL");
        DB::statement('ALTER TABLE skills_registry ALTER COLUMN category SET NOT NULL');
    }
};
