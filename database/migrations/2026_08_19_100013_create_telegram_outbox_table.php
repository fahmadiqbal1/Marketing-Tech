<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gate 3 (orchestration determinism & recovery), ADR-0004 / G3-4 + decision 7:
 * a Telegram send that fails was logged and the caller moved on as if it had
 * succeeded — most visibly, SendCalendarApprovalCardJob never even inspected
 * sendCalendarApprovalCard()'s return value, so a transient Telegram API
 * failure meant the owner's approval card just never arrived, silently.
 * This table makes that retryable: the intent to notify is recorded
 * separately from the attempt to deliver it, so a crash or a failed attempt
 * doesn't lose the notification.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_outbox', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id')->index();
            $table->bigInteger('chat_id');
            // 'text' (payload: {text, parse_mode}) | 'approval_card' (payload:
            // {entry_id} — regenerated fresh from live ContentCalendar state
            // at delivery time via TelegramBotService::sendCalendarApprovalCard(),
            // not a stale pre-rendered snapshot).
            $table->string('kind', 40);
            $table->jsonb('payload');
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('max_attempts')->default(5);
            $table->text('last_error')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            // Prevents double-enqueue (e.g. two failed immediate-send attempts
            // for the exact same notification racing to enqueue).
            $table->string('idempotency_key')->unique();
            $table->timestamps();

            $table->index(['status', 'next_attempt_at']);
        });

        DB::statement("ALTER TABLE telegram_outbox ADD CONSTRAINT telegram_outbox_status_check
            CHECK (status IN ('pending','sent','failed','abandoned'))");

        DB::statement(
            "ALTER TABLE telegram_outbox ADD CONSTRAINT telegram_outbox_business_id_fk "
            . "FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_outbox');
    }
};
