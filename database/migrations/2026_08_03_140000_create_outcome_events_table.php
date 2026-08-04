<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The outcome ledger.
 *
 * The audit: "The platform needs a normalized Outcome Ledger joining campaign →
 * content → platform post/ad → click/session → lead → conversion/revenue, with
 * confidence and attribution model recorded. Without that ledger, 'winner' can
 * mean the best-performing post rather than the campaign that best advanced the
 * client's business objective."
 *
 * One row per observed outcome event at one stage of that chain. Deliberately
 * append-only and idempotent (`dedupe_key` unique) so re-ingesting a metrics
 * window cannot double-count.
 *
 * `confidence` and `attribution_model` are NOT decoration: a lead that arrived
 * through a form with no campaign reference is recorded with attribution 'none'
 * and low confidence rather than being silently credited to whatever campaign
 * happened to be running. An honest "we cannot attribute this" is the whole
 * point of the ledger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outcome_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id')->index();

            // Where in the chain this sits. Kept as a plain string (no DB enum)
            // so adding a stage does not need a migration — App\Outcomes\OutcomeStage
            // is the authority.
            $table->string('stage', 32)->index();

            // Chain links — all nullable because not every event can be traced
            // the whole way back, and pretending otherwise is the failure mode.
            $table->uuid('campaign_id')->nullable()->index();
            $table->uuid('content_calendar_id')->nullable()->index();
            $table->uuid('content_variation_id')->nullable()->index();
            $table->string('platform', 50)->nullable();
            $table->string('external_post_id', 255)->nullable();

            $table->integer('quantity')->default(1);
            $table->decimal('value_usd', 12, 2)->nullable(); // revenue (+) or spend (-)

            // declared | last_touch | first_touch | linear | none
            $table->string('attribution_model', 32)->default('none');
            // 0.00–1.00. How much we actually believe this link.
            $table->decimal('confidence', 3, 2)->default(0.50);

            // platform_api | crm | intake_form | manual | inferred
            $table->string('source', 32)->index();
            $table->string('source_ref', 255)->nullable();

            $table->timestamp('occurred_at')->index();
            $table->jsonb('metadata')->default('{}');

            // Idempotent ingestion: re-running a metrics window is a no-op.
            $table->string('dedupe_key', 191)->unique();

            $table->timestamps();

            $table->index(['business_id', 'stage', 'occurred_at'], 'outcome_events_tenant_stage_idx');
            $table->index(['campaign_id', 'stage'], 'outcome_events_campaign_stage_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outcome_events');
    }
};
