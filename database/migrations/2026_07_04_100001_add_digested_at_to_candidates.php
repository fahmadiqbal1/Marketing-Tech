<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tracks when a candidate was last included in the daily top-5 digest
 * (SendCandidateDigest). NULL = not yet digested → eligible for the next run.
 * This is only a prioritisation marker; every candidate always stays visible
 * in the pipeline/portal regardless of digest state.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('candidates', function (Blueprint $table) {
            $table->timestamp('digested_at')->nullable();
            $table->index('digested_at');
        });
    }

    public function down(): void
    {
        Schema::table('candidates', function (Blueprint $table) {
            $table->dropIndex(['digested_at']);
            $table->dropColumn('digested_at');
        });
    }
};
