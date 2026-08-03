<?php

namespace Tests\Unit;

use App\Services\Reliability\BreakerScope;
use App\Services\Reliability\CircuitBreaker;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * "Circuit breakers are scoped and observable."
 *
 * Each test maps to one of the audit's required improvements for the breaker.
 */
class CircuitBreakerTest extends TestCase
{
    private CircuitBreaker $breaker;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        // Short cooldown so half-open behaviour is testable without sleeping.
        $this->breaker = new CircuitBreaker(
            failureThreshold: 3,
            cooldownSeconds: 60,
            maxCooldownSeconds: 600,
            halfOpenMaxProbes: 1,
        );
    }

    private function trip(BreakerScope $scope, int $times = 3): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->breaker->recordFailure($scope, 'provider timeout');
        }
    }

    // ── Basic state machine ───────────────────────────────────────

    public function test_starts_closed_and_allows_traffic(): void
    {
        $scope = new BreakerScope('publish', 'tenant-a');

        $this->assertTrue($this->breaker->allows($scope));
        $this->assertSame(CircuitBreaker::CLOSED, $this->breaker->state($scope)['state']);
    }

    public function test_opens_at_the_failure_threshold(): void
    {
        $scope = new BreakerScope('publish', 'tenant-a');
        $this->trip($scope);

        $this->assertSame(CircuitBreaker::OPEN, $this->breaker->state($scope)['state']);
        $this->assertFalse($this->breaker->allows($scope));
    }

    public function test_success_resets_the_failure_count_below_threshold(): void
    {
        $scope = new BreakerScope('publish', 'tenant-a');

        $this->breaker->recordFailure($scope, 'x');
        $this->breaker->recordFailure($scope, 'x');
        $this->breaker->recordSuccess($scope);
        $this->breaker->recordFailure($scope, 'x');
        $this->breaker->recordFailure($scope, 'x');

        $this->assertTrue($this->breaker->allows($scope));
    }

    // ── Tenant scoping ────────────────────────────────────────────

    public function test_one_tenants_failures_do_not_block_another_tenant(): void
    {
        $a = new BreakerScope('publish', 'tenant-a', 'instagram');
        $b = new BreakerScope('publish', 'tenant-b', 'instagram');

        $this->trip($a);

        $this->assertFalse($this->breaker->allows($a));
        // This is the audit's core complaint about the old global-per-tool breaker.
        $this->assertTrue($this->breaker->allows($b));
    }

    public function test_a_provider_wide_outage_still_opens_the_global_breaker(): void
    {
        // Global threshold is failureThreshold * globalMultiplier (3 * 4 = 12).
        foreach (range(1, 4) as $i) {
            $this->trip(new BreakerScope('publish', "tenant-{$i}", 'instagram'));
        }

        // A fresh tenant is now refused because the provider itself looks down.
        $this->assertFalse($this->breaker->allows(new BreakerScope('publish', 'tenant-new', 'instagram')));

        // A different provider is unaffected.
        $this->assertTrue($this->breaker->allows(new BreakerScope('publish', 'tenant-new', 'linkedin')));
    }

    // ── Half-open probing ─────────────────────────────────────────

    public function test_cooldown_grants_exactly_one_probe_not_a_flood(): void
    {
        $scope = new BreakerScope('publish', 'tenant-a');
        $this->trip($scope);

        $this->travel(61)->seconds();

        $this->assertTrue($this->breaker->allows($scope), 'first caller gets the probe');
        $this->assertSame(CircuitBreaker::HALF_OPEN, $this->breaker->state($scope)['state']);

        // The old breaker simply let the TTL expire and reopened to ALL traffic.
        $this->assertFalse($this->breaker->allows($scope), 'second caller is still refused');
    }

    public function test_successful_probe_closes_the_breaker(): void
    {
        $scope = new BreakerScope('publish', 'tenant-a');
        $this->trip($scope);
        $this->travel(61)->seconds();

        $this->breaker->allows($scope);          // take the probe
        $this->breaker->recordSuccess($scope);   // probe succeeded

        $this->assertSame(CircuitBreaker::CLOSED, $this->breaker->state($scope)['state']);
        $this->assertTrue($this->breaker->allows($scope));
    }

    public function test_failed_probe_reopens_with_a_longer_cooldown(): void
    {
        $scope = new BreakerScope('publish', 'tenant-a');
        $this->trip($scope);
        $firstCooldown = $this->breaker->state($scope)['cooldown_seconds'];

        $this->travel(61)->seconds();
        $this->breaker->allows($scope);
        $this->breaker->recordFailure($scope, 'still broken');

        $state = $this->breaker->state($scope);
        $this->assertSame(CircuitBreaker::OPEN, $state['state']);
        $this->assertGreaterThan($firstCooldown, $state['cooldown_seconds']);
    }

    public function test_success_while_open_does_not_close_the_breaker(): void
    {
        $scope = new BreakerScope('publish', 'tenant-a');
        $this->trip($scope);

        // An in-flight call that started before the trip is not evidence of recovery.
        $this->breaker->recordSuccess($scope);

        $this->assertSame(CircuitBreaker::OPEN, $this->breaker->state($scope)['state']);
    }

    // ── Error classification ──────────────────────────────────────

    public function test_permanent_input_errors_do_not_trip_the_breaker(): void
    {
        $scope = new BreakerScope('publish', 'tenant-a');

        for ($i = 0; $i < 10; $i++) {
            $this->breaker->recordFailure($scope, 'invalid argument', transient: false);
        }

        $this->assertTrue($this->breaker->allows($scope));
        $this->assertSame(10, $this->breaker->state($scope)['permanent_failures']);
    }

    // ── Observability & override ──────────────────────────────────

    public function test_snapshot_exposes_open_breakers_to_the_operator(): void
    {
        $scope = new BreakerScope('publish', 'tenant-a', 'instagram');
        $this->trip($scope);

        $snapshot = $this->breaker->snapshot();
        $keys     = array_column($snapshot, 'scope');

        $this->assertContains($scope->key(), $keys);

        $row = $snapshot[array_search($scope->key(), $keys, true)];
        $this->assertSame(CircuitBreaker::OPEN, $row['state']);
        $this->assertSame('provider timeout', $row['last_error']);
        $this->assertNotNull($row['next_probe_in']);
    }

    public function test_reset_forces_a_scope_closed(): void
    {
        $scope = new BreakerScope('publish', 'tenant-a');
        $this->trip($scope);
        $this->assertFalse($this->breaker->allows($scope));

        $this->breaker->reset($scope);

        $this->assertTrue($this->breaker->allows($scope));
    }

    public function test_is_open_is_read_only_and_does_not_consume_a_probe(): void
    {
        $scope = new BreakerScope('publish', 'tenant-a');
        $this->trip($scope);
        $this->travel(61)->seconds();

        $this->assertTrue($this->breaker->isOpen($scope));
        $this->assertSame(CircuitBreaker::OPEN, $this->breaker->state($scope)['state']);

        // The probe is still available for a real caller.
        $this->assertTrue($this->breaker->allows($scope));
    }
}
