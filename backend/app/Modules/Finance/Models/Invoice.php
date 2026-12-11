<?php

namespace App\Modules\Finance\Models;

use Illuminate\Database\Eloquent\Model;

/** Thin model over `invoices` (used for route binding by ulid and audit entity names; writes go through the Finance services). */
class Invoice extends Model
{
    protected $table = 'invoices';

    protected $guarded = [];

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }
}
