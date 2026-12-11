<?php

namespace App\Modules\Enterprise\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/** Thin model over `api_keys` (route binding by ulid, audit entity name). Writes go through the Enterprise services. */
class ApiKey extends Model
{
    use HasPublicUlid;

    protected $table = 'api_keys';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['scopes' => 'array', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime'];
    }
}
