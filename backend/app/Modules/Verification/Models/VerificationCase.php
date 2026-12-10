<?php

namespace App\Modules\Verification\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

class VerificationCase extends Model
{
    use HasPublicUlid;

    public const OPEN = ['verification_pending', 'under_review', 'info_requested'];

    protected $guarded = ['id', 'ulid', 'open_key'];

    protected function casts(): array
    {
        return ['submitted_at' => 'datetime', 'decided_at' => 'datetime', 'sla_due_at' => 'datetime'];
    }

    public function subjectModel(): ?Model
    {
        return match ($this->subject_type) {
            'worker_profile' => \App\Modules\Workers\Models\WorkerProfile::find($this->subject_id),
            'organization' => \App\Modules\Tenancy\Models\Organization::withoutGlobalScopes()->find($this->subject_id),
        };
    }
}
