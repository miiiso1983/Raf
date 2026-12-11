<?php

namespace App\Modules\Enterprise\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/** Thin model over `brands` (route binding by ulid, audit entity name). Writes go through the Enterprise services. */
class Brand extends Model
{
    use HasPublicUlid;

    protected $table = 'brands';

    protected $guarded = ['id'];
}
