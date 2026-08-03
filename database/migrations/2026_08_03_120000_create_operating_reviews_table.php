<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The weekly operating review — a durable client deliverable.
 *
 * The audit: "The system can assemble parts of this report, but a durable
 * WeeklyOperatingReview artifact and cross-client roll-up are missing. This is a
 * high-value agency deliverable and the natural home for human strategic
 * judgment."
 *
 * business_id NULL == the portfolio roll-up across every client.
 * Unique on (business_id, period_start) so regenerating a week updates it
 * instead of stacking duplicates.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operating_reviews', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id')->nullable()->index(); // NULL = portfolio roll-up

            $table->date('period_start');
            $table->date('period_end');

            // draft | final — final means the operator has annotated and signed it off.
            $table->string('status', 32)->default('draft');

            $table->string('headline', 500)->nullable();
            $table->jsonb('data')->default('{}');            // the measured facts
            $table->jsonb('recommendations')->default('[]'); // next actions, each with a why
            $table->text('operator_notes')->nullable();      // human strategic judgment

            $table->timestamp('generated_at')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'period_start'], 'operating_reviews_tenant_period_unique');
            $table->index(['period_start', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operating_reviews');
    }
};
