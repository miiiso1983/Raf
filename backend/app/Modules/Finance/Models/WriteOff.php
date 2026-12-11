<?php

namespace App\Modules\Finance\Models;

use Illuminate\Database\Eloquent\Model;

/** Thin model over `receivable_write_offs` (used for route binding by ulid and audit entity names; writes go through the Finance services). */
class WriteOff extends Model
{
    protected $table = 'receivable_write_offs';

    protected $guarded = [];

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }
}
