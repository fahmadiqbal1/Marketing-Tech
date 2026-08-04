<?php

namespace App\Outcomes;

/**
 * One link in the chain the outcome ledger normalises:
 *
 *   campaign → content → platform post → click/session → lead → conversion → revenue
 *
 * The split that matters is `isActivity()` vs `isBusinessOutcome()`. Impressions,
 * clicks and engagement are activity — useful signal, but the audit's point was
 * that a head of marketing is judged on leads, pipeline and revenue, and a
 * platform that reports only activity lets "winner" mean "best-performing post"
 * rather than "campaign that advanced the client's objective".
 */
enum OutcomeStage: string
{
    case Impression   = 'impression';
    case Engagement   = 'engagement';
    case Click        = 'click';
    case Session      = 'session';
    case Lead         = 'lead';
    case QualifiedLead = 'qualified_lead';
    case Conversion   = 'conversion';
    case Revenue      = 'revenue';
    case Spend        = 'spend';

    public function label(): string
    {
        return match ($this) {
            self::QualifiedLead => 'Qualified lead',
            default             => ucfirst($this->value),
        };
    }

    /** Platform-side activity: cheap to measure, weak evidence of value. */
    public function isActivity(): bool
    {
        return in_array($this, [self::Impression, self::Engagement, self::Click, self::Session], true);
    }

    /** What the client's business actually cares about. */
    public function isBusinessOutcome(): bool
    {
        return in_array($this, [self::Lead, self::QualifiedLead, self::Conversion, self::Revenue], true);
    }

    /** Carries money rather than a count. */
    public function isMonetary(): bool
    {
        return in_array($this, [self::Revenue, self::Spend], true);
    }
}
