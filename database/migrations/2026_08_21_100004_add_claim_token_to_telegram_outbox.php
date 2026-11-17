<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_outbox', function (Blueprint $table): void {
            $table->uuid('claim_token')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('telegram_outbox', function (Blueprint $table): void {
            $table->dropColumn('claim_token');
        });
    }
};
