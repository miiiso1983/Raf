<?php

namespace App\Modules\Marketplace\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

class Campaign extends Model
{
    use HasPublicUlid;

    protected $table = 'campaigns';

    protected $guarded = ['id', 'ulid'];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'kpi_targets' => 'array'];
    }
}
