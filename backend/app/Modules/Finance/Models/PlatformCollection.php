<?php

namespace App\Modules\Finance\Models;

use Illuminate\Database\Eloquent\Model;

/** Thin model over `platform_collections` (used for route binding by ulid and audit entity names; writes go through the Finance services). */
class PlatformCollection extends Model
{
    protected $table = 'platform_collections';

    protected $guarded = [];

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }
}
