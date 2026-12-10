<?php

namespace App\Modules\RetailNetwork\Models;

use App\Modules\Shared\Support\HasGeoPoint;
use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/** Shared marketplace directory entry (not tenant-private, REQ-TEN-005). */
class RetailLocation extends Model
{
    use HasGeoPoint, HasPublicUlid;

    public const TYPES = ['hypermarket', 'supermarket', 'minimarket', 'pharmacy', 'wholesale', 'other'];

    protected $guarded = ['id', 'ulid', 'retail_code', 'location', 'verification_status', 'merged_into_id'];

    protected $hidden = ['location'];

    protected function casts(): array
    {
        return ['name' => 'array', 'opening_hours' => 'array', 'categories' => 'array'];
    }
}
