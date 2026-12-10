<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use App\Modules\Tenancy\Support\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Region extends Model
{
    use BelongsToTenant, HasPublicUlid;

    protected $guarded = ['id', 'ulid', 'organization_id'];

    protected function casts(): array
    {
        return ['name' => 'array', 'governorate_ids' => 'array'];
    }
}
