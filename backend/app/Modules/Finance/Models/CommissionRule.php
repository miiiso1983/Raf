<?php

namespace App\Modules\Finance\Models;

use Illuminate\Database\Eloquent\Model;

/** Thin model over `commission_rules` (used for route binding by ulid and audit entity names; writes go through the Finance services). */
class CommissionRule extends Model
{
    protected $table = 'commission_rules';

    protected $guarded = [];

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }
}
