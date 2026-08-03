<?php

namespace App\Artifacts;

/**
 * The artifact protocol.
 *
 * The audit: "agents share tools but not a universal artifact contract. A
 * strategy should create a typed brief; copy should create a typed draft; media
 * should attach a typed asset; review should issue a verification report;
 * publishing should create a receipt; measurement should create an observation.
 * Free-form strings should be the display layer, not the system's internal
 * handoff format."
 *
 * Each kind declares the keys its payload must carry, so a handoff either
 * type-checks or fails loudly instead of quietly passing prose downstream.
 */
enum ArtifactKind: string
{
    case Brief        = 'brief';
    case Draft        = 'draft';
    case Asset        = 'asset';
    case Verification = 'verification';
    case Approval     = 'approval';
    case Receipt      = 'receipt';
    case Observation  = 'observation';
    case Lesson       = 'lesson';

    /** Fallback for an agent conclusion that is genuinely just an answer. */
    case Conclusion = 'conclusion';

    /** @return list<string> payload keys that must be present and non-empty */
    public function requiredKeys(): array
    {
        return match ($this) {
            self::Brief        => ['objective', 'audience'],
            self::Draft        => ['body', 'channel'],
            self::Asset        => ['storage_key', 'mime_type'],
            self::Verification => ['subject', 'passed', 'checks'],
            self::Approval     => ['subject', 'decision', 'decided_by'],
            self::Receipt      => ['operation', 'status'],
            self::Observation  => ['metric', 'value', 'measured_at'],
            self::Lesson       => ['lesson'],
            self::Conclusion   => ['summary'],
        };
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /**
     * The kind an agent's final answer becomes when it declares nothing more
     * specific. Knowledge/growth/marketing/hiring conclusions used to be left as
     * job-result strings — queryable by nothing.
     */
    public static function default(): self
    {
        return self::Conclusion;
    }
}
