<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramOutboxService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class DispatchTelegramOutboxCommand extends Command
{
    protected $signature   = 'telegram:dispatch-outbox';
    protected $description = 'Attempt delivery of every due Telegram outbox message (Gate 3, G3-4)';

    public function handle(TelegramOutboxService $outbox): int
    {
        try {
            $outbox->dispatchPending();
            return Command::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('telegram:dispatch-outbox failed', ['error' => $e->getMessage()]);
            $this->error("Dispatch failed: {$e->getMessage()}");
            return Command::FAILURE;
        }
    }
}
