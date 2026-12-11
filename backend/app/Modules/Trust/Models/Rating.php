<?php

namespace App\Modules\Trust\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/** Thin model over `ratings` (route binding by ulid, audit entity name). Writes go through the Trust services. */
class Rating extends Model
{
    use HasPublicUlid;

    public $timestamps = false;

    protected $table = 'ratings';

    protected $guarded = ['id'];
}
