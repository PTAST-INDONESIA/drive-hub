<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['nik', 'name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    public const array ROLES = ['driver', 'user', 'ga', 'it', 'security'];

    public const array ROLES_MANAGED_BY_GA = ['driver', 'user', 'ga'];

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'nik' => 'string',
            'email_verified_at' => UtcDateTimeCast::class,
            'password' => 'hashed',
            'is_active' => 'boolean',
            'is_setup_admin' => 'boolean',
            'must_change_password' => 'boolean',
        ];
    }

    /** @return HasOne<Driver, $this> */
    public function driver(): HasOne
    {
        return $this->hasOne(Driver::class);
    }

    /** @return HasOne<Passenger, $this> */
    public function passenger(): HasOne
    {
        return $this->hasOne(Passenger::class);
    }

    /** @return HasMany<AuditLog, $this> */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class, 'actor_user_id');
    }

    /** @return HasMany<SyncEvent, $this> */
    public function syncEvents(): HasMany
    {
        return $this->hasMany(SyncEvent::class, 'actor_user_id');
    }
}
