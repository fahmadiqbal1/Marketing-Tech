<?php

namespace App\Models;

use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OperatingReview extends Model
{
    use HasUuids;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_FINAL = 'final';

    protected $fillable = [
        'business_id', 'period_start', 'period_end', 'status',
        'headline', 'data', 'recommendations', 'operator_notes', 'generated_at',
    ];

    protected $casts = [
        'data'            => 'array',
        'recommendations' => 'array',
        'period_start'    => 'date',
        'period_end'      => 'date',
        'generated_at'    => 'datetime',
    ];

    protected static function booted(): void
    {
        // Tenant-scoped like everything else. The portfolio roll-up has
        // business_id = NULL, so it is invisible to clients and visible to the
        // operator (whose queries run unscoped as a superadmin).
        static::addGlobalScope(new BusinessScope());
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /** TRUE for the cross-client roll-up rather than a single client's review. */
    public function isPortfolio(): bool
    {
        return $this->business_id === null;
    }

    public function label(): string
    {
        return $this->period_start->format('j M') . ' – ' . $this->period_end->format('j M Y');
    }
}
