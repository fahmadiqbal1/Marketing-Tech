<?php

namespace App\Governance;

/**
 * How much a client's agents may do without a human in the loop.
 *
 * This is a per-CLIENT setting, not a platform switch. The audit's point was
 * that autonomy is earned per client and revocable: a new client starts at
 * DRAFT_ONLY, is promoted as its readiness improves, and can be dropped back
 * automatically when quality or reliability degrades.
 */
enum AutonomyLevel: string
{
    /** Agents may produce drafts. Nothing leaves the platform. */
    case DraftOnly = 'draft_only';

    /** Default. Everything outbound needs one human approval. */
    case ApprovalRequired = 'approval_required';

    /** Low-risk work inside brand/compliance rules auto-approves; the rest still needs a human. */
    case GuardedAuto = 'guarded_auto';

    /** Nothing runs at all — agent work and publishing are both refused. */
    case Suspended = 'suspended';

    public function label(): string
    {
        return match ($this) {
            self::DraftOnly        => 'Draft only',
            self::ApprovalRequired => 'Approval required',
            self::GuardedAuto      => 'Guarded auto',
            self::Suspended        => 'Suspended',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::DraftOnly        => 'Agents draft content but nothing is published, even if approved.',
            self::ApprovalRequired => 'Every outbound action waits for a person. The safe default.',
            self::GuardedAuto      => 'Routine low-risk content publishes on its own; new offers, claims and spend still wait for you.',
            self::Suspended        => 'All agent work is stopped for this client.',
        };
    }

    /** May any outbound (client-visible) action happen at this level? */
    public function allowsOutbound(): bool
    {
        return $this === self::ApprovalRequired || $this === self::GuardedAuto;
    }

    /** May agents run at all? */
    public function allowsAgentWork(): bool
    {
        return $this !== self::Suspended;
    }

    /** Highest risk this level may auto-approve without a human. */
    public function autoApproveCeiling(): ?RiskLevel
    {
        return $this === self::GuardedAuto ? RiskLevel::Low : null;
    }

    public function rank(): int
    {
        return match ($this) {
            self::Suspended        => 0,
            self::DraftOnly        => 1,
            self::ApprovalRequired => 2,
            self::GuardedAuto      => 3,
        };
    }

    public function isAtMost(self $ceiling): bool
    {
        return $this->rank() <= $ceiling->rank();
    }

    public static function default(): self
    {
        return self::ApprovalRequired;
    }

    public static function fromNullable(?string $value): self
    {
        return $value ? (self::tryFrom($value) ?? self::default()) : self::default();
    }

    /** @return array<string, string> value => label, for form selects */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $c) => [$c->value => $c->label()])
            ->all();
    }
}
