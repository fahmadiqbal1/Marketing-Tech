<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflows', function (Blueprint $table): void {
            $table->unsignedInteger('version')->default(0);
            $table->unsignedInteger('current_attempt')->default(1);
            $table->uuid('processing_token')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->index(['processing_token', 'lease_expires_at']);
        });

        Schema::table('workflow_tasks', function (Blueprint $table): void {
            $table->unsignedInteger('workflow_attempt')->default(1);
            $table->index(['workflow_id', 'workflow_attempt', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('workflow_tasks', function (Blueprint $table): void {
            $table->dropIndex(['workflow_id', 'workflow_attempt', 'status']);
            $table->dropColumn('workflow_attempt');
        });

        Schema::table('workflows', function (Blueprint $table): void {
            $table->dropIndex(['processing_token', 'lease_expires_at']);
            $table->dropColumn(['version', 'current_attempt', 'processing_token', 'lease_expires_at']);
        });
    }
};
