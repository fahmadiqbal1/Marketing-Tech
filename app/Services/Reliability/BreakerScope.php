<?php

namespace App\Services\Reliability;

/**
 * Identifies what a circuit breaker protects.
 *
 * The old breaker keyed on the tool name alone, so one client's expired
 * credential could fail-fast that tool for every other client on the platform.
 * A scope now carries tenant and target, and each scope has an independent
 * state machine.
 */
final class BreakerScope
{
    public function __construct(
        public readonly string  $tool,
        public readonly ?string $tenant = null,
        public readonly ?string $target = null,     // provider, platform or account
        public readonly ?string $operation = null,
    ) {}

    public static function tool(string $tool, ?string $tenant = null): self
    {
        return new self(tool: $tool, tenant: $tenant);
    }

    /** Fully-qualified key — the breaker that normally trips. */
    public function key(): string
    {
        return implode('|', [
            $this->tool,
            $this->tenant ?? '*',
            $this->target ?? '*',
            $this->operation ?? '*',
        ]);
    }

    /**
     * Tenant-independent key for the same tool/target.
     *
     * Trips only on much broader evidence (see CircuitBreaker::$globalMultiplier)
     * and exists to catch a genuinely down provider — not one bad tenant.
     */
    public function globalKey(): string
    {
        return implode('|', [$this->tool, '*', $this->target ?? '*', $this->operation ?? '*']);
    }

    public function isTenantScoped(): bool
    {
        return $this->tenant !== null && $this->tenant !== '';
    }

    public function label(): string
    {
        return $this->key();
    }
}
