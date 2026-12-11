<?php

namespace App\Modules\Enterprise\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/** Thin model over `product_categories` (route binding by ulid, audit entity name). Writes go through the Enterprise services. */
class ProductCategory extends Model
{
    use HasPublicUlid;

    protected $table = 'product_categories';

    protected $guarded = ['id'];
}
