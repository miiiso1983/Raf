<?php

namespace App\Modules\FieldOps\Support;

use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Notifications\Services\Notifier;
use Illuminate\Support\Facades\DB;

/** Transactional notices for field work; sent after commit so a rolled-back action never notifies anyone. */
class WorkNotices
{
    public function __construct(private readonly Notifier $notifier) {}

    public function toWorker(Assignment $a, string $type, array $data = [], ?string $dedup = null): void
    {
        $userId = (int) DB::table('worker_profiles')->where('id', $a->worker_profile_id)->value('user_id');
        $this->send($userId, $a, $type, $data, $dedup);
    }

    public function toRequester(Assignment $a, string $type, array $data = [], ?string $dedup = null): void
    {
        $membership = DB::table('tasks')->where('id', $a->task_id)->value('created_by_membership_id');
        $userId = (int) DB::table('organization_memberships')->where('id', $membership)->value('user_id');
        $this->send($userId, $a, $type, $data, $dedup);
    }

    private function send(int $userId, Assignment $a, string $type, array $data, ?string $dedup): void
    {
        $data += ['assignment_id' => $a->ulid, 'task_id' => DB::table('tasks')->where('id', $a->task_id)->value('ulid')];
        $dedup ??= $type.':'.$a->ulid.':'.now()->timestamp;
        DB::afterCommit(fn () => $this->notifier->notify($userId, 'booking', $type, $data, $dedup));
    }
}
