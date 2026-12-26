<?php

namespace App\Modules\Marketplace\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Assignment extends Model
{
    use HasPublicUlid;

    protected $table = 'assignments';

    protected $guarded = ['id', 'ulid'];

    protected function casts(): array
    {
        return [
            'form_products' => 'array',
            'booked_at' => 'datetime', 'cancelled_at' => 'datetime', 'starts_at' => 'datetime', 'ends_at' => 'datetime',
            'on_the_way_at' => 'datetime', 'arrived_at' => 'datetime', 'site_approved_at' => 'datetime', 'work_started_at' => 'datetime', 'work_ended_at' => 'datetime', 'submitted_at' => 'datetime',
        ];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
