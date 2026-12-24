<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasFactory, HasUuids, Notifiable;

    protected $fillable = ['name', 'email', 'password', 'business_id', 'role'];

    protected $hidden = ['password', 'remember_token'];

    protected $casts = [
        'password'          => 'hashed',
        'email_verified_at' => 'datetime',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'superadmin';
    }

    /**
     * A client's owner/admin login, or a platform operator (not day-to-day staff).
     *
     * An `admin` with no business is NOT an owner of anything: BusinessScope adds
     * no filter for them and ApiCredentialService would resolve their writes to
     * the platform scope, so they must not pass the owner-only gate.
     */
    public function isTenantAdmin(): bool
    {
        return $this->isSuperAdmin()
            || ($this->role === 'admin' && $this->business_id !== null);
    }
}
