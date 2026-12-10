<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use App\Modules\Shared\Support\HasGeoPoint;
use App\Modules\Tenancy\Support\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Branch extends Model
{
    use BelongsToTenant, HasGeoPoint, HasPublicUlid, SoftDeletes;

    protected $guarded = ['id', 'ulid', 'organization_id', 'location'];

    protected $hidden = ['location'];

    protected function casts(): array
    {
        return ['name' => 'array', 'working_hours' => 'array'];
    }
}
