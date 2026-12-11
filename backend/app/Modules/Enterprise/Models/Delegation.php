<?php

namespace App\Modules\Enterprise\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/** Thin model over `delegations` (route binding by ulid, audit entity name). Writes go through the Enterprise services. */
class Delegation extends Model
{
    use HasPublicUlid;

    protected $table = 'delegations';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'revoked_at' => 'datetime'];
    }
}
