<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiCredential extends Model
{
    protected $fillable = [
        'business_id',
        'provider',
        'env_key',
        'encrypted_value',
        'is_valid',
        'validated_at',
    ];

    protected $casts = [
        'is_valid'     => 'boolean',
        'validated_at' => 'datetime',
    ];

    protected $hidden = ['encrypted_value'];

    public function business()
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * Scope: rows owned by a specific business, or NULL = platform default.
     */
    public function scopeForBusiness($query, ?string $businessId)
    {
        return $businessId === null
            ? $query->whereNull('business_id')
            : $query->where('business_id', $businessId);
    }
}
