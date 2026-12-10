<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use App\Modules\Tenancy\Support\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Invitation extends Model
{
    use BelongsToTenant, HasPublicUlid;

    protected $guarded = ['id', 'ulid'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['grants' => 'array', 'expires_at' => 'datetime', 'accepted_at' => 'datetime', 'revoked_at' => 'datetime'];
    }
}
