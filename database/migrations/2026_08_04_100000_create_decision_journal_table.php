<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The decision journal.
 *
 * The audit: "Decision journal: records the goal, evidence, options, decision,
 * approval, result, and lesson for every material marketing decision."
 *
 * The pieces already existed but scattered — a PolicyDecision in calendar
 * metadata, an approval in another metadata blob, a publish receipt in a third
 * table, an outcome in the ledger. Nothing joined them, so "why did we do this
 * and did it work?" had no single answer.
 *
 * Deliberately append-only apart from `result`/`lesson`, which are filled in
 * later when the outcome is known — a decision's record must not be rewritten
 * once made.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('decision_journal', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id')->nullable()->index();

            // What the decision was about: campaign | content | publish |
            // autonomy | budget | experiment
            $table->string('subject_type', 50)->index();
            $table->string('subject_id', 64)->nullable()->index();

            $table->text('goal');
            $table->jsonb('evidence')->default('{}');   // what we knew, and how well
            $table->jsonb('options')->default('[]');    // what was considered
            $table->text('decision');
            // agent | operator | policy | system
            $table->string('decided_by', 32)->index();
            $table->string('decided_by_ref', 191)->nullable(); // email / job id

            $table->jsonb('policy')->default('{}');     // the PolicyDecision that governed it
            $table->jsonb('approval')->default('{}');   // who approved, when, via what

            // Filled in later, when the outcome is actually known.
            $table->jsonb('result')->nullable();
            $table->text('lesson')->nullable();
            $table->timestamp('reviewed_at')->nullable();

            $table->timestamp('occurred_at')->index();
            $table->timestamps();

            $table->index(['business_id', 'occurred_at'], 'decision_journal_tenant_time_idx');
            $table->index(['subject_type', 'subject_id'], 'decision_journal_subject_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('decision_journal');
    }
};
