<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The failed_jobs table was created without Laravel's standard `uuid` column,
 * so the queue worker's failed-job insert threw "column uuid does not exist" —
 * meaning failures were silently swallowed instead of recorded. Add it.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('failed_jobs') && ! Schema::hasColumn('failed_jobs', 'uuid')) {
            Schema::table('failed_jobs', function (Blueprint $t) {
                $t->string('uuid')->nullable()->unique()->after('id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('failed_jobs', 'uuid')) {
            Schema::table('failed_jobs', function (Blueprint $t) {
                $t->dropUnique('failed_jobs_uuid_unique');
                $t->dropColumn('uuid');
            });
        }
    }
};
