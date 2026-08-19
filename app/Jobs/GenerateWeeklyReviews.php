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
        // Skipped at a single active business — a cross-client roll-up is a
        // near-duplicate of that one client's own review with nothing
        // meaningful added, and the portfolio cockpit view has nothing to
        // roll up until there's a second tenant.
        $message = "Weekly operating reviews generated for {$generated} client(s).";
        if ($businesses->count() > 1) {
            $portfolio = $reviews->generatePortfolio($start, $end);
            $message   = "Weekly operating reviews generated for {$generated} client(s) — {$portfolio->headline}";
        }

        SystemEvent::emit(
            type:     'reporting.weekly_reviews',
            message:  $message,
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
