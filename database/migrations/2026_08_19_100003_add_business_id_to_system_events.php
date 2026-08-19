<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SystemEvent::emit()'s $chatId is never passed a non-null value anywhere in
 * the codebase — so SupervisorService::sendPendingAlerts() (the one generic
 * error->Telegram bridge) has an empty result set by construction. The real
 * fix is business_id, not chat_id directly: sendPendingAlerts() needs to
 * resolve the TENANT'S bot token (TelegramBotService::forBusiness()) before
 * it can send anything, and broadcast to every chat id that business has
 * configured — the same pattern SendCalendarApprovalCardJob already uses.
 * A bare chat_id with no business context can't be routed through the
 * correct bot for a BYO-bot tenant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('system_events', function (Blueprint $table) {
            $table->uuid('business_id')->nullable()->index()->after('id');
        });
    }

    public function down(): void
    {
        Schema::table('system_events', function (Blueprint $table) {
            $table->dropColumn('business_id');
        });
    }
};
