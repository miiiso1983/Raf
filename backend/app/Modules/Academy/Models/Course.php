<?php

namespace App\Modules\Academy\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/** Thin model over `courses` (route binding by ulid, audit entity name). Writes go through the Academy service. */
class Course extends Model
{
    use HasPublicUlid;

    protected $table = 'courses';

    protected $guarded = ['id'];
}
