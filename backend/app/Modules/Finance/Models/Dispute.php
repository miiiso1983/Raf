<?php

namespace App\Modules\Finance\Models;

use Illuminate\Database\Eloquent\Model;

/** Thin model over `disputes` (used for route binding by ulid and audit entity names; writes go through the Finance services). */
class Dispute extends Model
{
    protected $table = 'disputes';

    protected $guarded = [];

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }
}
