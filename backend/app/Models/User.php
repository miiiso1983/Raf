<?php

namespace App\Models;

use App\Modules\Access\Models\PlatformStaffRole;
use App\Modules\Shared\Support\HasPublicUlid;
use App\Modules\Tenancy\Models\OrganizationMembership;
use App\Modules\Workers\Models\WorkerProfile;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasPublicUlid, Notifiable;

    protected $fillable = ['phone_e164', 'full_name_ar', 'full_name_en', 'locale', 'email'];

    protected $hidden = ['password', 'remember_token', 'mfa_secret', 'id'];

    protected function casts(): array
    {
        return [
            'phone_verified_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'mfa_enabled_at' => 'datetime',
            'last_login_at' => 'datetime',
            'deletion_requested_at' => 'datetime',
            'password' => 'hashed',
            'mfa_secret' => 'encrypted',
        ];
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(OrganizationMembership::class);
    }

    public function activeMemberships(): HasMany
    {
        return $this->memberships()->where('status', 'active');
    }

    public function workerProfile(): HasOne
    {
        return $this->hasOne(WorkerProfile::class);
    }

    public function platformRoles(): HasMany
    {
        return $this->hasMany(PlatformStaffRole::class)->whereNull('revoked_at');
    }

    public function isPlatformStaff(): bool
    {
        return $this->platformRoles()->exists();
    }

    public function maskedPhone(): string
    {
        return substr($this->phone_e164, 0, 6).'****'.substr($this->phone_e164, -3);
    }
}
