<?php

namespace App\Jobs;

use App\Governance\DriftDetector;
use App\Models\Business;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Daily quality-drift sweep across every active client.
 *
 * Only clients actually running unattended are worth checking — a client on
 * Approval Required already has a human in the loop, so there is nothing to
 * revoke and nothing at risk.
 */
class DetectQualityDrift implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue('low');
    }

    public function handle(DriftDetector $detector): void
    {
        $businesses = Business::where('is_active', true)
            ->where('autonomy_level', \App\Governance\AutonomyLevel::GuardedAuto->value)
            ->get();

        $downgraded = 0;

        foreach ($businesses as $business) {
            try {
                $result = $detector->evaluate($business);

                if (! empty($result['changed'])) {
                    $downgraded++;
                }
            } catch (\Throwable $e) {
                Log::error('DetectQualityDrift: client failed', [
                    'business_id' => $business->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        Log::info('DetectQualityDrift complete', [
            'checked'    => $businesses->count(),
            'downgraded' => $downgraded,
        ]);
    }
}
