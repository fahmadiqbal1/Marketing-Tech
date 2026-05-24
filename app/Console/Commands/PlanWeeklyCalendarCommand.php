<?php

namespace App\Console\Commands;

use App\Jobs\PlanWeeklyCalendarJob;
use App\Models\Business;
use Illuminate\Console\Command;

class PlanWeeklyCalendarCommand extends Command
{
    protected $signature   = 'calendar:plan-weekly
        {--business= : Slug of a single business to plan for (default: all active)}
        {--days=7    : Plan how many days ahead}
        {--sync      : Run synchronously instead of queueing}';

    protected $description = 'Dispatch the weekly calendar planner for every active business (or one by --business=slug).';

    public function handle(): int
    {
        $query = Business::where('is_active', true);

        if ($slug = $this->option('business')) {
            $query->where('slug', $slug);
        }

        $businesses = $query->get();
        if ($businesses->isEmpty()) {
            $this->warn('No matching active businesses.');
            return self::SUCCESS;
        }

        $days = max(1, min(30, (int) $this->option('days')));

        foreach ($businesses as $business) {
            if ($this->option('sync')) {
                $this->info("Running synchronously for {$business->slug}…");
                PlanWeeklyCalendarJob::dispatchSync($business->id, $days);
            } else {
                PlanWeeklyCalendarJob::dispatch($business->id, $days);
                $this->info("Dispatched planner for {$business->slug}");
            }
        }

        $this->info("Done — {$businesses->count()} business(es).");
        return self::SUCCESS;
    }
}
