<?php

namespace App\Jobs;

use App\Models\Business;
use App\Models\SystemEvent;
use App\Services\Reporting\OperatingReviewService;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Friday's deliverable: one operating review per active client, then the
 * portfolio roll-up built from them.
 *
 * Idempotent — regenerating a week updates that week's row, and never touches a
 * review the operator has already signed off (status = final).
 */
class GenerateWeeklyReviews implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 600;

    public function __construct(
        public readonly ?string $periodStart = null,
    ) {
        $this->onQueue('low');
    }

    public function handle(OperatingReviewService $reviews): void
    {
        [$start, $end] = $this->periodStart
            ? [CarbonImmutable::parse($this->periodStart)->startOfWeek(), CarbonImmutable::parse($this->periodStart)->startOfWeek()->addDays(6)]
            : $reviews->lastCompleteWeek();

        $businesses = Business::where('is_active', true)->get();

        $generated = 0;

        foreach ($businesses as $business) {
            try {
                $reviews->generateForBusiness($business, $start, $end);
                $generated++;
            } catch (\Throwable $e) {
                // One client's bad data must not cost every other client its report.
                Log::error('GenerateWeeklyReviews: client failed', [
                    'business_id' => $business->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        // Built from the per-client rows above, so it always agrees with them.
        $portfolio = $reviews->generatePortfolio($start, $end);

        SystemEvent::emit(
            type:     'reporting.weekly_reviews',
            message:  "Weekly operating reviews generated for {$generated} client(s) — {$portfolio->headline}",
            severity: 'info',
            source:   'reporting',
            payload:  ['period_start' => $start->toDateString(), 'clients' => $generated],
        );

        Log::info('GenerateWeeklyReviews complete', [
            'period_start' => $start->toDateString(),
            'clients'      => $generated,
        ]);
    }
}
