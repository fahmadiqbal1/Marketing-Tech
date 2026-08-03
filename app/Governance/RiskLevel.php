<?php

namespace App\Governance;

/**
 * How much damage an action can do if it is wrong.
 *
 * Taken directly from the operator audit's approval model. The point of naming
 * risk explicitly is that approval stops being "everything waits for a human"
 * (which does not scale past a couple of clients) and becomes "the operator
 * spends attention only where being wrong is expensive".
 */
enum RiskLevel: string
{
    /** Evergreen content inside brand + compliance rules. */
    case Low = 'low';

    /** New creative, a new offer, or a new audience. */
    case Medium = 'medium';

    /** Paid budget, regulated claims, account permissions, bulk or destructive actions. */
    case High = 'high';

    /** Never autonomous under any level. Two-person approval or disabled. */
    case Critical = 'critical';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public function rank(): int
    {
        return match ($this) {
            self::Low      => 0,
            self::Medium   => 1,
            self::High     => 2,
            self::Critical => 3,
        };
    }

    public function isAtMost(?self $ceiling): bool
    {
        return $ceiling !== null && $this->rank() <= $ceiling->rank();
    }

    /** Tailwind classes matching the project palette (see resources/views/CLAUDE.md). */
    public function badgeClasses(): string
    {
        return match ($this) {
            self::Low      => 'bg-emerald-500/20 text-emerald-400',
            self::Medium   => 'bg-amber-500/20 text-amber-400',
            self::High     => 'bg-red-500/20 text-red-400',
            self::Critical => 'bg-red-600/30 text-red-300',
        };
    }
}
