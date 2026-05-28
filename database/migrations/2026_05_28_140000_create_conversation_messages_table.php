<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rolling conversational memory per Telegram chat. Gives the bot/orchestrator
 * short-term memory so it remembers what was said earlier in the conversation
 * instead of treating every message in isolation.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('conversation_messages', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id')->nullable();
            $t->bigInteger('chat_id');               // Telegram chat id
            $t->string('role', 16);                  // user | assistant
            $t->text('content');
            $t->timestamp('created_at')->useCurrent();

            $t->index(['business_id', 'chat_id', 'created_at']);
            $t->index(['chat_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_messages');
    }
};
