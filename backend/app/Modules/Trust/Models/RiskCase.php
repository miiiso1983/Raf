<?php

namespace App\Modules\Trust\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/** Thin model over `risk_cases` (route binding by ulid, audit entity name). Writes go through the Trust services. */
class RiskCase extends Model
{
    use HasPublicUlid;

    public $timestamps = false;

    protected $table = 'risk_cases';

    protected $guarded = ['id'];
}
