<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Convert learned patterns into evidence-linked recommendations with expiry,
 * not timeless prompt text."
 *
 * Patterns were previously derived on the fly and injected into prompts as bare
 * assertions, with no record of what supported them, no confidence, no expiry —
 * and no tenant filter, so one client's winning hooks were taught to another
 * client's agents.
 *
 * Each row now carries the claim, the evidence behind it (sample size, effect
 * size, the variations it came from), a confidence, and a date it stops being
 * asserted unless fresh evidence renews it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learned_patterns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // NULL = platform-wide (learned from shared skills, not a client's data).
            $table->uuid('business_id')->nullable()->index();

            $table->string('agent_type', 50)->index();
            $table->string('pattern_type', 50); // hook | format | length | timing

            $table->text('claim');
            // Stable hash of the claim so re-derivation updates instead of stacking.
            $table->string('claim_hash', 64);

            $table->jsonb('evidence')->default('{}');
            $table->decimal('confidence', 3, 2)->default(0.50);

            $table->timestamp('expires_at')->index();
            $table->timestamp('superseded_at')->nullable();

            $table->timestamps();

            $table->unique(['business_id', 'agent_type', 'claim_hash'], 'learned_patterns_unique');
            $table->index(['agent_type', 'expires_at'], 'learned_patterns_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('learned_patterns');
    }
};
