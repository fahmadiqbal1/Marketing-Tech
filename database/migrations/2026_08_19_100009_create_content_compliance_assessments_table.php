<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gate 2 (publication governance), ADR-0002 / G2-4: compliance results were
 * only ever a severity string buried in content_calendar.metadata.compliance
 * — no hash, no rule-pack version, no queryable history. This gives every
 * ComplianceFilterService::evaluateAndRecord() call a real, queryable
 * evidence trail: what was assessed, against which rules, with what result.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_compliance_assessments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id')->nullable();
            $table->foreignUuid('content_calendar_id')->nullable()->constrained('content_calendar')->nullOnDelete();
            $table->string('content_hash', 64); // sha256
            $table->unsignedSmallInteger('rule_pack_version');
            $table->string('domain');
            $table->enum('severity', ['none', 'low', 'medium', 'high'])->default('none');
            $table->boolean('passed')->default(true);
            $table->boolean('indeterminate')->default(false);
            $table->boolean('used_llm')->default(false);
            $table->jsonb('issues')->default('[]');
            $table->timestamps();

            $table->index('business_id');
            $table->index('content_calendar_id');
            $table->index('content_hash');
        });

        DB::statement(
            "ALTER TABLE content_compliance_assessments ADD CONSTRAINT content_compliance_assessments_business_id_fk "
            . "FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('content_compliance_assessments');
    }
};
