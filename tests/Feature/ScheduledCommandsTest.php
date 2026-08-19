<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * Guards against the exact regression this suite exists to catch: for a long
 * time, calendar:plan-weekly and supervisor:tick were only ever added to
 * app/Console/Kernel.php, a class Laravel 11 never actually binds (this app
 * uses the native routes/console.php Schedule:: calls exclusively) — so both
 * silently never ran in production. See the 2026-08-19 remediation plan.
 *
 * If this test ever fails, someone added a schedule entry to the wrong
 * place, or removed one of these from routes/console.php outright.
 */
class ScheduledCommandsTest extends TestCase
{
    private function scheduledCommandNames(): array
    {
        $events = app(Schedule::class)->events();

        return collect($events)
            ->map(fn ($event) => $event->command ?? $event->description ?? '')
            ->map(fn ($cmd) => (string) $cmd)
            ->all();
    }

    public function test_calendar_plan_weekly_is_actually_scheduled(): void
    {
        $names = $this->scheduledCommandNames();

        $this->assertTrue(
            collect($names)->contains(fn ($cmd) => str_contains($cmd, 'calendar:plan-weekly')),
            'calendar:plan-weekly is not registered in the live Laravel schedule (routes/console.php).'
        );
    }

    public function test_supervisor_tick_is_actually_scheduled(): void
    {
        $names = $this->scheduledCommandNames();

        $this->assertTrue(
            collect($names)->contains(fn ($cmd) => str_contains($cmd, 'supervisor:tick')),
            'supervisor:tick is not registered in the live Laravel schedule (routes/console.php).'
        );
    }

    public function test_telegram_dispatch_outbox_is_actually_scheduled(): void
    {
        $names = $this->scheduledCommandNames();

        $this->assertTrue(
            collect($names)->contains(fn ($cmd) => str_contains($cmd, 'telegram:dispatch-outbox')),
            'telegram:dispatch-outbox (Gate 3, G3-4) is not registered in the live Laravel schedule (routes/console.php).'
        );
    }

    public function test_dispatch_scheduled_posts_runs_every_minute(): void
    {
        $events = app(Schedule::class)->events();

        $found = collect($events)->first(
            fn ($event) => str_contains((string) ($event->command ?? ''), 'DispatchScheduledPosts')
                || str_contains((string) ($event->description ?? ''), 'DispatchScheduledPosts')
        );

        $this->assertNotNull($found, 'DispatchScheduledPosts is not registered in the live Laravel schedule.');
        $this->assertSame('* * * * *', $found->expression, 'DispatchScheduledPosts should run every minute.');
    }
}
