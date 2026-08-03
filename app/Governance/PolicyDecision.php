<?php

namespace App\Governance;

use Illuminate\Contracts\Support\Arrayable;

/**
 * The single answer to "may this happen?".
 *
 * The audit's finding was that approval logic lived in five places
 * (WorkflowStateMachine, campaign services, hiring approval, calendar
 * moderation, Telegram callbacks) with no shared vocabulary and no recorded
 * reason. Every gate now returns one of these, and the reason + policy version
 * are persisted alongside whatever the decision governed, so an operator can
 * always answer "why did this publish / why is this waiting on me?".
 */
final class PolicyDecision implements Arrayable
{
    public const ALLOW            = 'allow';
    public const REQUIRES_APPROVAL = 'requires_approval';
    public const DENY             = 'deny';

    /** Bump when the rules below change meaning, so old records stay interpretable. */
    public const POLICY_VERSION = '2026-08-03.1';

    private function __construct(
        public readonly string        $outcome,
        public readonly string        $action,
        public readonly RiskLevel     $risk,
        public readonly AutonomyLevel $autonomy,
        public readonly string        $reason,
        public readonly array         $context = [],
        public readonly string        $policyVersion = self::POLICY_VERSION,
    ) {}

    public static function allow(string $action, RiskLevel $risk, AutonomyLevel $autonomy, string $reason, array $context = []): self
    {
        return new self(self::ALLOW, $action, $risk, $autonomy, $reason, $context);
    }

    public static function requiresApproval(string $action, RiskLevel $risk, AutonomyLevel $autonomy, string $reason, array $context = []): self
    {
        return new self(self::REQUIRES_APPROVAL, $action, $risk, $autonomy, $reason, $context);
    }

    public static function deny(string $action, RiskLevel $risk, AutonomyLevel $autonomy, string $reason, array $context = []): self
    {
        return new self(self::DENY, $action, $risk, $autonomy, $reason, $context);
    }

    public function isAllowed(): bool
    {
        return $this->outcome === self::ALLOW;
    }

    public function needsApproval(): bool
    {
        return $this->outcome === self::REQUIRES_APPROVAL;
    }

    public function isDenied(): bool
    {
        return $this->outcome === self::DENY;
    }

    /** True when the action must NOT proceed unattended (denied or awaiting a human). */
    public function blocksAutonomousExecution(): bool
    {
        return ! $this->isAllowed();
    }

    public function toArray(): array
    {
        return [
            'outcome'        => $this->outcome,
            'action'         => $this->action,
            'risk'           => $this->risk->value,
            'autonomy'       => $this->autonomy->value,
            'reason'         => $this->reason,
            'context'        => $this->context,
            'policy_version' => $this->policyVersion,
            'decided_at'     => now()->toIso8601String(),
        ];
    }
}
