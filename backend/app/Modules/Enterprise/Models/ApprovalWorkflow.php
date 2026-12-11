<?php

namespace App\Modules\Enterprise\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/** Thin model over `approval_workflows` (route binding by ulid, audit entity name). Writes go through the Enterprise services. */
class ApprovalWorkflow extends Model
{
    use HasPublicUlid;

    protected $table = 'approval_workflows';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['conditions' => 'array', 'is_enabled' => 'boolean'];
    }
}
