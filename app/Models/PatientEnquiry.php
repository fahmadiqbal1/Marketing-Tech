<?php

namespace App\Models;

use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PatientEnquiry extends Model
{
    use HasUuids, SoftDeletes;

    protected $table = 'patient_enquiries';

    protected $fillable = [
        'business_id',
        'source', 'source_ref',
        'name', 'phone',
        'raw_location', 'normalized_location', 'neighborhood', 'city', 'country',
        'lat', 'lng',
        'geocode_provider', 'geocode_precision', 'geocoded_at',
        'interest', 'status', 'notes',
    ];

    protected $casts = [
        'lat'          => 'float',
        'lng'          => 'float',
        'geocoded_at'  => 'datetime',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new BusinessScope());
        static::creating(function (self $model) {
            if (auth()->check() && auth()->user()->business_id) {
                $model->business_id ??= auth()->user()->business_id;
            }
        });
    }

    public const SOURCES = ['telegram', 'whatsapp', 'instagram', 'facebook', 'walk_in', 'website', 'call', 'other'];
    public const STATUSES = ['new', 'contacted', 'booked', 'visited', 'converted', 'lost'];
}
