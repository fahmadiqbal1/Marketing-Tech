<?php

namespace App\Outcomes;

/**
 * How an outcome was tied back to marketing activity, recorded on every event
 * so a rollup can say how much of it to believe.
 *
 * `None` is a first-class, frequently-correct answer. A lead that arrived
 * through a form carrying no campaign reference genuinely cannot be attributed,
 * and recording that honestly is more useful than crediting whichever campaign
 * happened to be running.
 */
enum AttributionModel: string
{
    /** The source itself named the campaign (UTM, tracked link, explicit field). */
    case Declared = 'declared';

    case LastTouch  = 'last_touch';
    case FirstTouch = 'first_touch';
    case Linear     = 'linear';

    /** Unattributable. Counted in business totals, never credited to a campaign. */
    case None = 'none';

    public function label(): string
    {
        return match ($this) {
            self::Declared   => 'Declared by source',
            self::LastTouch  => 'Last touch',
            self::FirstTouch => 'First touch',
            self::Linear     => 'Linear',
            self::None       => 'Unattributed',
        };
    }

    /** Default confidence for this model, before per-source adjustment. */
    public function baseConfidence(): float
    {
        return match ($this) {
            self::Declared   => 0.95,
            self::LastTouch  => 0.70,
            self::FirstTouch => 0.60,
            self::Linear     => 0.55,
            self::None       => 0.10,
        };
    }

    public function canCreditACampaign(): bool
    {
        return $this !== self::None;
    }
}
