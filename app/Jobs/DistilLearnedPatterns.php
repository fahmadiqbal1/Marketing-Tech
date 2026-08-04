<?php

namespace App\Jobs;

use App\Models\Business;
use App\Models\SystemEvent;
use App\Services\Intelligence\PatternDistiller;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Re-earns each client's learned patterns from measured performance, and
 * retires the ones whose evidence has aged out.
 *
 * Running this on a schedule is what makes expiry meaningful: a pattern that
 * stops being supported simply stops being renewed, and drops out of prompts on
 * its own rather than being asserted forever.
 */
class DistilLearnedPatterns implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 600;

    private const AGENT_TYPES = ['content', 'marketing', 'growth', 'hiring'];

    public function __construct()
    {
        $this->onQueue('low');
    }

    public function handle(PatternDistiller $distiller): void
    {
        $expired = $distiller->expireStale();
        $written = 0;

        foreach (Business::where('is_active', true)->get() as $business) {
            foreach (self::AGENT_TYPES as $agentType) {
                try {
                    $written += $distiller->distil($business->id, $agentType);
                } catch (\Throwable $e) {
                    Log::error('DistilLearnedPatterns: failed', [
                        'business_id' => $business->id,
                        'agent_type'  => $agentType,
                        'error'       => $e->getMessage(),
                    ]);
                }
            }
        }

        if ($written > 0 || $expired > 0) {
            SystemEvent::emit(
                type:     'intelligence.patterns_distilled',
                message:  "Learned patterns: {$written} earned or renewed, {$expired} expired.",
                severity: 'info',
                source:   'intelligence',
                payload:  ['written' => $written, 'expired' => $expired],
            );
        }

        Log::info('DistilLearnedPatterns complete', ['written' => $written, 'expired' => $expired]);
    }
}
