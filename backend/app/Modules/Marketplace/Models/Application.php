<?php

namespace App\Modules\Marketplace\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

class Application extends Model
{
    use HasPublicUlid;

    protected $table = 'applications';

    protected $guarded = ['id', 'ulid'];
}
