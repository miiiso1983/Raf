<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Organization extends Model
{
    use HasPublicUlid, SoftDeletes;

    public const TYPES = ['fmcg_company', 'retailer', 'retail_chain'];

    protected $guarded = ['id', 'ulid', 'verification_status', 'verified_at', 'created_by_user_id', 'is_demo'];

    protected function casts(): array
    {
        return ['trade_name' => 'array', 'verified_at' => 'datetime'];
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(OrganizationMembership::class);
    }

    public function isVerified(): bool
    {
        return $this->verification_status === 'verified';
    }
}
