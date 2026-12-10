<?php

namespace App\Modules\Marketplace\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

class Offer extends Model
{
    use HasPublicUlid;

    protected $table = 'offers';

    protected $guarded = ['id', 'ulid'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }
}
