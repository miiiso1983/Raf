<?php

namespace App\Modules\Enterprise\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/** Thin model over `products` (route binding by ulid, audit entity name). Writes go through the Enterprise services. */
class Product extends Model
{
    use HasPublicUlid;

    protected $table = 'products';

    protected $guarded = ['id'];
}
