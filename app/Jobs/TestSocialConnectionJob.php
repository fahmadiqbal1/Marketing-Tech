<?php

namespace App\Jobs;

use App\Models\SocialAccount;
use App\Services\Social\SocialPlatformService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class TestSocialConnectionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 2;
    public int $timeout = 30;

    public function __construct(public readonly SocialAccount $account)
    {
        $this->onQueue('low');
    }

    public function handle(SocialPlatformService $social): void
    {
        $driver  = $social->driver($this->account->platform);
        $account = $this->account;

        // Auto-refresh expired access tokens BEFORE testing. Without this, the
        // health check fails the moment the access_token expires (1h for
        // Google/Meta/LinkedIn) even though a perfectly good refresh_token is
        // sitting in the DB. The account flips RED until publish forces a
        // refresh — creating the "keeps disconnecting" perception.
        try {
            if (method_exists($account, 'isTokenExpired')
                && $account->isTokenExpired()
                && method_exists($driver, 'refreshToken')
                && ! empty($account->refresh_token)) {
                $refreshed = $driver->refreshToken($account);
                if ($refreshed instanceof SocialAccount) {
                    $account = $refreshed;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('TestSocialConnectionJob: refresh failed, testing with stale token', [
                'account_id' => $account->id,
                'platform'   => $account->platform,
                'error'      => $e->getMessage(),
            ]);
        }

        try {
            $result = $driver->testConnection($account);
        } catch (\Throwable $e) {
            $result = ['healthy' => false, 'error' => $e->getMessage()];
        }

        $account->update([
            'connection_healthy' => $result['healthy'],
            'last_tested_at'     => now(),
            'last_error'         => $result['error'] ?? null,
        ]);

        Log::info('TestSocialConnectionJob', [
            'account_id' => $account->id,
            'platform'   => $account->platform,
            'healthy'    => $result['healthy'],
        ]);
    }
}
