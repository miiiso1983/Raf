<?php

namespace App\Modules\Marketplace\Models;

use App\Modules\Shared\Support\HasGeoPoint;
use App\Modules\Shared\Support\HasPublicUlid;
use App\Modules\Tenancy\Support\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A unit of paid field work (REQ-TSK-001). Requester-private fields stay behind the tenant scope;
 * workers see the public projection built in TaskPresenter.
 */
class Task extends Model
{
    use BelongsToTenant, HasGeoPoint, HasPublicUlid;

    public const TYPES = ['single', 'group', 'recurring_occurrence', 'campaign_item', 'route'];

    public const METHODS = ['instant', 'application', 'direct'];

    public const PAYMENT_TERMS = ['immediate', 'end_of_day', 'weekly', 'biweekly', 'monthly', 'custom_days'];

    /** Posting states in which workers may still take a slot. */
    public const OPEN_STATES = ['published'];

    protected $guarded = ['id', 'ulid', 'organization_id', 'location', 'booked_count', 'posting_status', 'published_at', 'lock_version'];

    protected $hidden = ['location'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime', 'ends_at' => 'datetime', 'published_at' => 'datetime', 'cancelled_at' => 'datetime',
            'required_skills' => 'array', 'photo_requirements' => 'array', 'is_urgent' => 'bool', 'allow_unrated' => 'bool',
            'min_rating' => 'decimal:2',
        ];
    }

    public function slots(): HasMany
    {
        return $this->hasMany(TaskSlot::class);
    }

    public function serviceType(): BelongsTo
    {
        return $this->belongsTo(ServiceType::class);
    }

    public function durationMinutes(): int
    {
        return (int) $this->starts_at->diffInMinutes($this->ends_at);
    }
}
