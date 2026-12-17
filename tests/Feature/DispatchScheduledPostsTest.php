<?php

namespace Tests\Feature;

use App\Jobs\DispatchScheduledPosts;
use App\Models\Business;
use App\Models\ContentCalendar;
use App\Services\IterationEngineService;
use App\Services\Social\SocialPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The every-minute scheduler tick: ticks must not overlap, and a rate-limited entry must be
 * deferred rather than burned. The publisher itself is mocked; what is under test is the
 * scheduling policy.
 */
class DispatchScheduledPostsTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = Business::factory()->create();
    }

    private function due(array $attrs = []): ContentCalendar
    {
        return ContentCalendar::create(array_merge([
            'business_id'       => $this->business->id,
            'title'             => 'Due post',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => 'Open Saturday mornings.',
            'status'            => 'scheduled',
            'moderation_status' => 'approved',
            'scheduled_at'      => now()->subMinutes(2),
            'retry_count'       => 0,
        ], $attrs));
    }

    private function tick(SocialPublisher $publisher): void
    {
        (new DispatchScheduledPosts())->handle($publisher, app(IterationEngineService::class));
    }

    public function test_a_tick_is_skipped_while_the_previous_one_is_still_running(): void
    {
        $publisher = \Mockery::mock(SocialPublisher::class);
        $this->app->instance(SocialPublisher::class, $publisher);
        $this->due();

        $middleware = (new DispatchScheduledPosts())->middleware()[0];
        $key        = 'laravel-queue-overlap:' . DispatchScheduledPosts::class . ':dispatch-scheduled-posts';

        // The previous tick holds the mutex.
        $held = Cache::lock($key, 60);
        $this->assertTrue($held->get());

        $publisher->shouldReceive('publishEntry')->never();
        $ran = false;
        $middleware->handle(new DispatchScheduledPosts(), function () use (&$ran) {
            $ran = true;
        });
        $this->assertFalse($ran, 'an overlapping tick must not run');

        // Once the previous tick is done, the next one runs.
        $held->release();
        $middleware->handle(new DispatchScheduledPosts(), function () use (&$ran) {
            $ran = true;
        });
        $this->assertTrue($ran);
    }

    public function test_the_overlap_mutex_outlives_the_job_timeout(): void
    {
        $job        = new DispatchScheduledPosts();
        $middleware = $job->middleware()[0];

        $this->assertGreaterThan($job->timeout, $middleware->expiresAfter, 'a killed worker must not wedge the scheduler forever, but the mutex must outlast a healthy run');
    }

    public function test_a_rate_limited_entry_is_deferred_not_counted_as_a_retry(): void
    {
        $entry = $this->due();

        $publisher = \Mockery::mock(SocialPublisher::class);
        $publisher->shouldReceive('publishEntry')->once()->andReturn([
            'outcome' => SocialPublisher::OUTCOME_RATE_LIMIT, 'reason' => 'RATE_LIMITED:120', 'retry_after' => 120,
        ]);

        $this->tick($publisher);

        $fresh = $entry->fresh();
        $this->assertSame(0, $fresh->retry_count, 'nothing was attempted, so no retry is used up');
        $this->assertSame('scheduled', $fresh->status);
        $this->assertTrue(\Illuminate\Support\Carbon::parse($fresh->metadata['publish_not_before'])->isFuture());
    }

    public function test_deferring_keeps_metadata_written_since_the_tick_loaded_the_entry(): void
    {
        $entry = $this->due(['metadata' => ['approved_by' => ['user' => 'a@b.c']]]);

        $publisher = \Mockery::mock(SocialPublisher::class);
        $publisher->shouldReceive('publishEntry')->once()->andReturnUsing(function (ContentCalendar $e) {
            // Something else stamps metadata while this entry is being processed.
            ContentCalendar::find($e->id)->update(['metadata' => ['policy' => ['risk' => 'high']]]);

            return ['outcome' => SocialPublisher::OUTCOME_RATE_LIMIT, 'reason' => 'RATE_LIMITED:60', 'retry_after' => 60];
        });

        $this->tick($publisher);

        $meta = $entry->fresh()->metadata;
        $this->assertSame('high', $meta['policy']['risk'], 'the concurrent stamp must survive');
        $this->assertArrayHasKey('publish_not_before', $meta);
    }

    public function test_a_deferred_entry_is_not_retried_until_its_delay_has_passed(): void
    {
        $entry = $this->due(['metadata' => ['publish_not_before' => now()->addMinutes(5)->toIso8601String()]]);

        $publisher = \Mockery::mock(SocialPublisher::class);
        $publisher->shouldReceive('publishEntry')->never();
        $this->tick($publisher);

        // Delay over: it goes out again.
        $entry->fresh()->update(['metadata' => ['publish_not_before' => now()->subSecond()->toIso8601String()]]);
        $publisher = \Mockery::mock(SocialPublisher::class);
        $publisher->shouldReceive('publishEntry')->once()->andReturn(['outcome' => SocialPublisher::OUTCOME_SIMULATED, 'result' => []]);
        $this->tick($publisher);
    }

    public function test_repeated_rate_limiting_never_strands_an_entry(): void
    {
        // Used to: three limited minutes -> retry_count 3 -> excluded from scheduledNow() forever,
        // still 'scheduled', never 'failed', no alert.
        $entry = $this->due();

        foreach (range(1, 4) as $_) {
            $entry->fresh()->update(['metadata' => ['publish_not_before' => now()->subSecond()->toIso8601String()]]);
            $publisher = \Mockery::mock(SocialPublisher::class);
            $publisher->shouldReceive('publishEntry')->once()->andReturn([
                'outcome' => SocialPublisher::OUTCOME_RATE_LIMIT, 'reason' => 'RATE_LIMITED:30', 'retry_after' => 30,
            ]);
            $this->tick($publisher);
        }

        $this->assertTrue(ContentCalendar::scheduledNow()->whereKey($entry->id)->exists(), 'still eligible once its delay passes');
        $this->assertSame(0, $entry->fresh()->retry_count);
    }

    public function test_a_rate_limit_holds_back_only_that_clients_entries_on_that_platform(): void
    {
        $other = Business::factory()->create();

        // A is overdue by more than 30 min, so it has priority 0 and always sorts first: B (the
        // same client + platform) must come after it, whatever order the query returns rows in.
        $a = $this->due(['title' => 'A', 'scheduled_at' => now()->subMinutes(40)]);
        $b = $this->due(['title' => 'B', 'scheduled_at' => now()->subMinutes(5)]);                        // same client, same platform
        $c = $this->due(['title' => 'C', 'platform' => 'linkedin', 'scheduled_at' => now()->subMinutes(4)]); // same client, other platform
        $d = $this->due(['title' => 'D', 'business_id' => $other->id, 'scheduled_at' => now()->subMinutes(3)]); // other client, same platform

        $seen = [];
        $publisher = \Mockery::mock(SocialPublisher::class);
        $publisher->shouldReceive('publishEntry')->times(3)->andReturnUsing(function (ContentCalendar $e) use (&$seen) {
            $seen[] = $e->title;

            return $e->title === 'A'
                ? ['outcome' => SocialPublisher::OUTCOME_RATE_LIMIT, 'reason' => 'RATE_LIMITED:60', 'retry_after' => 60]
                : ['outcome' => SocialPublisher::OUTCOME_SIMULATED, 'result' => []];
        });

        $this->tick($publisher);

        $this->assertEqualsCanonicalizing(['A', 'C', 'D'], $seen, 'B (same client + platform) waits; other platform and other client do not');
    }

    public function test_a_malformed_deferral_value_does_not_stop_the_rest_of_the_tick(): void
    {
        $this->due(['title' => 'Broken', 'scheduled_at' => now()->subMinutes(10), 'metadata' => ['publish_not_before' => 'not-a-date']]);
        $this->due(['title' => 'Fine', 'scheduled_at' => now()->subMinutes(5)]);

        $seen = [];
        $publisher = \Mockery::mock(SocialPublisher::class);
        $publisher->shouldReceive('publishEntry')->twice()->andReturnUsing(function (ContentCalendar $e) use (&$seen) {
            $seen[] = $e->title;

            return ['outcome' => SocialPublisher::OUTCOME_SIMULATED, 'result' => []];
        });

        $this->tick($publisher);

        $this->assertEqualsCanonicalizing(['Broken', 'Fine'], $seen);
    }
}
