<?php

namespace App\Models;

use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Queryable evidence trail for ComplianceFilterService results (ADR-0002/G2-4)
 * — content hash, rule-pack version, and the full result, not just a severity
 * string in content_calendar.metadata. Written by
 * ComplianceFilterService::evaluateAndRecord().
 */
class ContentComplianceAssessment extends Model
{
    use HasUuids;

    protected $table = 'content_compliance_assessments';

    protected static function booted(): void
    {
        static::addGlobalScope(new BusinessScope());
    }

    protected $fillable = [
        'business_id',
        'content_calendar_id',
        'content_hash',
        'rule_pack_version',
        'domain',
        'severity',
        'passed',
        'indeterminate',
        'used_llm',
        'issues',
    ];

    protected $casts = [
        'passed'        => 'boolean',
        'indeterminate' => 'boolean',
        'used_llm'      => 'boolean',
        'issues'        => 'array',
    ];

    public function contentCalendar(): BelongsTo
    {
        return $this->belongsTo(ContentCalendar::class, 'content_calendar_id');
    }
}
