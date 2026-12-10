<?php

namespace App\Modules\Marketplace\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

class RecurringSchedule extends Model
{
    use HasPublicUlid;

    protected $table = 'recurring_schedules';

    protected $guarded = ['id', 'ulid'];

    protected function casts(): array
    {
        return ['template' => 'array', 'weekdays' => 'array', 'start_date' => 'date', 'end_date' => 'date', 'last_generated_until' => 'date', 'auto_publish' => 'bool'];
    }
}
