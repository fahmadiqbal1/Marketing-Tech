<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tracks every AI API call's token + cost usage, scoped by business.
 * Used by AiCostTrackerService for monthly caps and per-business billing reports.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_usage', function (Blueprint $table) {
            $table->id();
            $table->uuid('business_id')->nullable()->index();
            $table->string('provider', 32);        // anthropic | openai | dalle
            $table->string('model', 64)->nullable();
            $table->string('feature', 64)->nullable(); // e.g. 'agent_call', 'compliance', 'calendar_planner'
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedSmallInteger('image_count')->default(0);
            $table->decimal('cost_usd', 10, 6)->default(0);
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->index();

            $table->index(['business_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage');
    }
};
