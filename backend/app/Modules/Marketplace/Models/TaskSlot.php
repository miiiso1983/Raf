<?php

namespace App\Modules\Marketplace\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskSlot extends Model
{
    use HasPublicUlid;

    protected $table = 'task_slots';

    protected $guarded = ['id', 'ulid'];

    protected function casts(): array
    {
        return ['submitted_at' => 'datetime', 'review_due_at' => 'datetime', 'approved_at' => 'datetime', 'dispute_open' => 'bool', 'risk_hold' => 'bool'];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
