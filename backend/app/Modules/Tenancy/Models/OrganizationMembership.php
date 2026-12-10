<?php

namespace App\Modules\Tenancy\Models;

use App\Models\User;
use App\Modules\Access\Models\MembershipRole;
use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrganizationMembership extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id', 'ulid'];

    protected function casts(): array
    {
        return ['joined_at' => 'datetime'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function grants(): HasMany
    {
        return $this->hasMany(MembershipRole::class, 'membership_id')->whereNull('revoked_at');
    }
}
