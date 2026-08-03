<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Durable receipts for every irreversible/external action the platform takes.
 *
 * The unique index on idempotency_key is the whole point: a receipt row is
 * CLAIMED before the external call, so a queue retry (or two workers racing the
 * same scheduled post) hits the constraint instead of publishing twice.
 *
 * Nothing may report "completed" for an external action without a settled
 * receipt — see WorkflowStateMachine::handleExecution() and DispatchScheduledPosts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_receipts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id')->nullable()->index();

            // What kind of action this receipt attests to.
            // social_publish | workflow_execution | no_external_action
            $table->string('kind', 64);

            // Claim key — deterministic for a given (action, subject, attempt window).
            $table->string('idempotency_key', 191)->unique();

            // Polymorphic subject (content_calendar entry, workflow, …)
            $table->string('subject_type', 100)->nullable();
            $table->string('subject_id', 64)->nullable();

            // in_flight | succeeded | failed | simulated | skipped
            $table->string('status', 32)->default('in_flight');

            $table->string('platform', 50)->nullable();
            $table->uuid('account_id')->nullable();

            $table->string('external_id', 255)->nullable();
            $table->text('external_url')->nullable();

            $table->smallInteger('attempt')->default(1);
            $table->jsonb('request')->default('{}');
            $table->jsonb('response')->default('{}');
            $table->text('error')->nullable();

            $table->timestamp('occurred_at')->nullable();
            $table->timestamps();

            $table->index(['subject_type', 'subject_id']);
            $table->index(['kind', 'status']);
            $table->index(['business_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_receipts');
    }
};
