<?php

namespace App\Modules\Finance\Models;

use Illuminate\Database\Eloquent\Model;

/** Thin model over `worker_receivables` (used for route binding by ulid and audit entity names; writes go through the Finance services). */
class Receivable extends Model
{
    protected $table = 'worker_receivables';

    protected $guarded = [];

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }
}
