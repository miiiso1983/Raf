<?php

namespace App\Modules\Enterprise\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/** Thin model over `budgets` (route binding by ulid, audit entity name). Writes go through the Enterprise services. */
class Budget extends Model
{
    use HasPublicUlid;

    protected $table = 'budgets';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['period_start' => 'date', 'period_end' => 'date'];
    }
}
