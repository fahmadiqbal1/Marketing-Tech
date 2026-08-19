<?php

namespace App\Services\Reliability;

use App\Models\SystemEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Scoped closed → open → half-open circuit breaker.
 *
 * Replaces the previous cache-flag fail-fast switch, which was:
 *   - global per tool (one tenant's bad credential blocked every tenant),
 *   - binary (TTL expiry reopened the gate to ALL traffic at once),
 *   - blind to the difference between "this input was invalid" and
 *     "the provider is down",
 *   - invisible to the operator,
 *   - racy (read-modify-write on a plain cache counter).
 *
 * State per scope:
 *
 *   CLOSED --failures >= threshold--> OPEN --cooldown elapsed--> HALF_OPEN
 *      ^                                ^                            |
 *      +------- probe succeeded --------+------ probe failed --------+
 *
 * HALF_OPEN admits a bounded number of probes (1 by default); every other
 * caller is still refused until the probe reports back. Repeated reopening
 * doubles the cooldown (flap damping) up to $maxCooldownSeconds.
 */
class CircuitBreaker
{
    public const CLOSED    = 'closed';
    public const OPEN      = 'open';
    public const HALF_OPEN = 'half_open';

    private const PREFIX     = 'cb:state:';
    private const LOCK       = 'cb:lock:';
    private const INDEX      = 'cb:index';
    private const INDEX_MAX  = 500;

    public function __construct(
        private readonly int $failureThreshold   = 5,
        private readonly int $cooldownSeconds    = 120,
        private readonly int $maxCooldownSeconds = 1800,
        private readonly int $halfOpenMaxProbes  = 1,
        private readonly int $stateTtlSeconds    = 3600,
        /** Global (all-tenant) breaker needs this multiple of the evidence. */
        private readonly int $globalMultiplier   = 4,
    ) {}

    // ── Gate ──────────────────────────────────────────────────────

    /**
     * May this call proceed? Grants a half-open probe slot when due.
     */
    public function allows(BreakerScope $scope): bool
    {
        // A tenant-scoped call is also gated by the provider-wide breaker.
        if ($scope->isTenantScoped() && ! $this->allowsKey($scope->globalKey(), $scope)) {
            return false;
        }

        return $this->allowsKey($scope->key(), $scope);
    }

    private function allowsKey(string $key, BreakerScope $scope): bool
    {
        return $this->mutate($key, function (array $state) use ($key, $scope): array {
            if ($state['state'] === self::CLOSED) {
                return [$state, true];
            }

            if ($state['state'] === self::OPEN) {
                if (($state['next_probe_at'] ?? 0) > now()->timestamp) {
                    return [$state, false];
                }

                // Cooldown elapsed — admit exactly one probe, not all traffic.
                $state['state']            = self::HALF_OPEN;
                $state['probes_in_flight'] = 1;
                $state['changed_at']       = now()->timestamp;

                Log::info('CircuitBreaker: half-open probe granted', ['scope' => $key]);
                $this->emit($scope, $key, 'half_open', 'Cooldown elapsed — probing with a single call.');

                return [$state, true];
            }

            // HALF_OPEN — bounded concurrent probes only.
            if (($state['probes_in_flight'] ?? 0) < $this->halfOpenMaxProbes) {
                $state['probes_in_flight'] = ($state['probes_in_flight'] ?? 0) + 1;

                return [$state, true];
            }

            return [$state, false];
        });
    }

    /** Read-only check — never grants a probe. Use for dashboards. */
    public function isOpen(BreakerScope $scope): bool
    {
        $state = $this->read($scope->key());

        return $state['state'] !== self::CLOSED;
    }

    // ── Outcome recording ─────────────────────────────────────────

    public function recordSuccess(BreakerScope $scope): void
    {
        $this->settleSuccess($scope->key(), $scope);

        if ($scope->isTenantScoped()) {
            $this->settleSuccess($scope->globalKey(), $scope);
        }
    }

    private function settleSuccess(string $key, BreakerScope $scope): void
    {
        $this->mutate($key, function (array $state) use ($key, $scope): array {
            $wasHalfOpen = $state['state'] === self::HALF_OPEN;

            // A success reported while the breaker is OPEN is an in-flight call
            // that started before it tripped. It is not evidence of recovery —
            // only a granted half-open probe is. Record the sample and stay open.
            if ($state['state'] === self::OPEN) {
                $state['successes'] = ($state['successes'] ?? 0) + 1;
                $state['samples']   = ($state['samples'] ?? 0) + 1;

                return [$state, null];
            }

            $state['state']            = self::CLOSED;
            $state['failures']         = 0;
            $state['probes_in_flight'] = 0;
            $state['last_error']       = null;
            $state['opened_at']        = null;
            $state['next_probe_at']    = null;
            $state['changed_at']       = now()->timestamp;
            $state['successes']        = ($state['successes'] ?? 0) + 1;

            if ($wasHalfOpen) {
                // Recovered: forget the flap history so cooldown starts fresh.
                $state['consecutive_opens'] = 0;
                Log::info('CircuitBreaker: closed after successful probe', ['scope' => $key]);
                $this->emit($scope, $key, 'closed', 'Probe succeeded — traffic restored.');
            }

            return [$state, null];
        });
    }

    /**
     * @param bool $transient FALSE for permanent input/validation errors (bad
     *   arguments, 4xx). Those are recorded for observability but must NOT count
     *   toward provider health — a malformed request says nothing about whether
     *   the provider is up, and letting it trip the breaker punishes every other
     *   caller for one bad prompt.
     */
    public function recordFailure(BreakerScope $scope, string $error, bool $transient = true): void
    {
        $this->settleFailure($scope->key(), $scope, $error, $transient, $this->failureThreshold);

        if ($scope->isTenantScoped()) {
            $this->settleFailure(
                $scope->globalKey(),
                $scope,
                $error,
                $transient,
                $this->failureThreshold * $this->globalMultiplier,
            );
        }
    }

    private function settleFailure(string $key, BreakerScope $scope, string $error, bool $transient, int $threshold): void
    {
        $this->mutate($key, function (array $state) use ($key, $scope, $error, $transient, $threshold): array {
            $state['last_error']  = substr($error, 0, 500);
            $state['changed_at']  = now()->timestamp;
            $state['samples']     = ($state['samples'] ?? 0) + 1;

            if (! $transient) {
                $state['permanent_failures'] = ($state['permanent_failures'] ?? 0) + 1;
                $state['probes_in_flight']   = max(0, ($state['probes_in_flight'] ?? 0) - 1);

                return [$state, null];
            }

            $state['failures'] = ($state['failures'] ?? 0) + 1;

            $wasHalfOpen = $state['state'] === self::HALF_OPEN;

            if ($wasHalfOpen || $state['failures'] >= $threshold) {
                $opens    = ($state['consecutive_opens'] ?? 0) + 1;
                $cooldown = min($this->cooldownSeconds * (2 ** ($opens - 1)), $this->maxCooldownSeconds);

                $state['state']             = self::OPEN;
                $state['opened_at']         = now()->timestamp;
                $state['next_probe_at']     = now()->timestamp + $cooldown;
                $state['cooldown_seconds']  = $cooldown;
                $state['consecutive_opens'] = $opens;
                $state['probes_in_flight']  = 0;
                $state['failures']          = 0;

                Log::warning('CircuitBreaker: opened', [
                    'scope'      => $key,
                    'cooldown_s' => $cooldown,
                    'opens'      => $opens,
                    'error'      => $state['last_error'],
                ]);

                $this->emit(
                    $scope,
                    $key,
                    'open',
                    ($wasHalfOpen ? 'Probe failed — reopened' : 'Failure threshold reached')
                    . " for {$cooldown}s (open #{$opens}). Last error: {$state['last_error']}",
                    $opens >= 3 ? 'error' : 'warning',
                );
            }

            return [$state, null];
        });
    }

    // ── Observability ─────────────────────────────────────────────

    public function state(BreakerScope $scope): array
    {
        return $this->read($scope->key()) + ['scope' => $scope->key()];
    }

    /**
     * All known breakers and their state, for the operator console.
     * @return array<int, array>
     */
    public function snapshot(): array
    {
        $keys = Cache::get(self::INDEX, []);
        $out  = [];

        foreach ((array) $keys as $key) {
            $state = $this->read($key);

            if ($state['state'] === self::CLOSED && ($state['samples'] ?? 0) === 0) {
                continue;
            }

            $out[] = $state + [
                'scope'          => $key,
                'next_probe_in'  => $state['next_probe_at']
                    ? max(0, $state['next_probe_at'] - now()->timestamp)
                    : null,
            ];
        }

        usort($out, static fn ($a, $b) => ($b['changed_at'] ?? 0) <=> ($a['changed_at'] ?? 0));

        return $out;
    }

    /** Operator override — force a scope closed. */
    public function reset(BreakerScope $scope): void
    {
        Cache::forget(self::PREFIX . $scope->key());
        Cache::forget(self::PREFIX . $scope->globalKey());
    }

    // ── Internals ─────────────────────────────────────────────────

    private function defaults(): array
    {
        return [
            'state'              => self::CLOSED,
            'failures'           => 0,
            'permanent_failures' => 0,
            'successes'          => 0,
            'samples'            => 0,
            'consecutive_opens'  => 0,
            'probes_in_flight'   => 0,
            'opened_at'          => null,
            'next_probe_at'      => null,
            'cooldown_seconds'   => null,
            'last_error'         => null,
            'changed_at'         => null,
        ];
    }

    private function read(string $key): array
    {
        $state = Cache::get(self::PREFIX . $key, []);

        return array_merge($this->defaults(), is_array($state) ? $state : []);
    }

    /**
     * Serialised read-modify-write. The old implementation used a bare
     * Cache::get/put pair, so simultaneous failures from parallel workers raced
     * the counter and the breaker tripped late (or not at all).
     *
     * @param  callable(array): array{0: array, 1: mixed}  $mutator
     */
    private function mutate(string $key, callable $mutator): mixed
    {
        $lock = Cache::lock(self::LOCK . $key, 5);

        try {
            $lock->block(3);
        } catch (\Throwable) {
            // Could not serialise (lock contention or a store without lock
            // support): fail SAFE by allowing the call rather than hard-blocking
            // legitimate traffic on an infrastructure hiccup.
            Log::warning('CircuitBreaker: lock unavailable, proceeding unguarded', ['scope' => $key]);

            return true;
        }

        try {
            [$state, $return] = $mutator($this->read($key));

            Cache::put(self::PREFIX . $key, $state, $this->stateTtlSeconds);
            $this->index($key);

            return $return;
        } finally {
            optional($lock)->release();
        }
    }

    private function index(string $key): void
    {
        $keys = (array) Cache::get(self::INDEX, []);

        if (in_array($key, $keys, true)) {
            return;
        }

        $keys[] = $key;

        if (count($keys) > self::INDEX_MAX) {
            $keys = array_slice($keys, -self::INDEX_MAX);
        }

        Cache::put(self::INDEX, $keys, $this->stateTtlSeconds * 24);
    }

    private function emit(BreakerScope $scope, string $key, string $newState, string $message, string $severity = 'warning'): void
    {
        try {
            SystemEvent::emit(
                type:       "circuit_breaker.{$newState}",
                message:    "Circuit breaker {$newState}: {$key} — {$message}",
                severity:   $severity,
                source:     'reliability',
                entityId:   $scope->tenant,
                entityType: 'Business',
                payload:    ['scope' => $key, 'tool' => $scope->tool, 'target' => $scope->target],
                businessId: $scope->tenant,
            );
        } catch (\Throwable $e) {
            Log::debug('CircuitBreaker: could not emit system event', ['error' => $e->getMessage()]);
        }
    }
}
