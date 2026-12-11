<?php

namespace App\Modules\Enterprise\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/** Thin model over `approval_requests` (route binding by ulid, audit entity name). Writes go through the Enterprise services. */
class ApprovalRequest extends Model
{
    use HasPublicUlid;

    protected $table = 'approval_requests';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['step_approvers' => 'array', 'step_due_at' => 'datetime', 'escalated_at' => 'datetime', 'decided_at' => 'datetime'];
    }
}
