<?php

namespace App\Jobs;

use App\Models\Business;
use App\Models\SystemEvent;
use App\Outcomes\OutcomeLedger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Pulls the last few days of activity and enquiries into the outcome ledger.
 *
 * Runs on an overlapping window on purpose: metrics arrive late and enquiries
 * get their status updated after the fact, so re-reading recent days catches
 * both. Safe because every ledger write is keyed and idempotent.
 */
class IngestOutcomes implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 600;

    /** Overlap window — long enough for late metrics, short enough to stay cheap. */
    private const LOOKBACK_DAYS = 7;

    public function __construct(public readonly ?string $businessId = null)
    {
        $this->onQueue('low');
    }

    public function handle(OutcomeLedger $ledger): void
    {
        $from = Carbon::now()->subDays(self::LOOKBACK_DAYS)->startOfDay();
        $to   = Carbon::now()->endOfDay();

        $businesses = $this->businessId
            ? Business::where('id', $this->businessId)->get()
            : Business::where('is_active', true)->get();

        $totals = ['performance' => 0, 'enquiries' => 0, 'ai_spend' => 0];

        foreach ($businesses as $business) {
            try {
                $written = $ledger->ingestAll($business, $from, $to);

                foreach ($written as $key => $n) {
                    $totals[$key] += $n;
                }
            } catch (\Throwable $e) {
                // One client's bad data must not stop the rest.
                Log::error('IngestOutcomes: client failed', [
                    'business_id' => $business->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        $written = array_sum($totals);

        if ($written > 0) {
            SystemEvent::emit(
                type:     'outcomes.ingested',
                message:  "Outcome ledger updated: {$written} new event(s) across {$businesses->count()} client(s).",
                severity: 'info',
                source:   'reporting',
                payload:  $totals + ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            );
        }

        Log::info('IngestOutcomes complete', $totals + ['clients' => $businesses->count()]);
    }
}
