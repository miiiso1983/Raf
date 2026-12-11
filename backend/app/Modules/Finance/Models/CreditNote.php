<?php

namespace App\Modules\Finance\Models;

use Illuminate\Database\Eloquent\Model;

/** Thin model over `credit_notes` (used for route binding by ulid and audit entity names; writes go through the Finance services). */
class CreditNote extends Model
{
    protected $table = 'credit_notes';

    protected $guarded = [];

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }
}
