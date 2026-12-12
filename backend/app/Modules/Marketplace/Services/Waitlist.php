<?php

namespace App\Modules\Marketplace\Services;

use App\Modules\Marketplace\Models\Task;
use App\Modules\Marketplace\Support\TaskPresenter;
use App\Modules\Workers\Models\WorkerProfile;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Reading side of the waiting list (REQ-ASG-008): the queue of one task for the company, and the worker's own history.
 * The stored status only records the last step of the queue, so what people see is worked out from the booking,
 * the timed offer and the task together: waiting, offered, booked, declined, expired, left or closed.
 */
class Waitlist
{
    /** Queue order is the order of joining; leaving and joining again goes to the end. */
    public function forTask(Task $task): array
    {
        $position = 0;

        return $this->entries()->where('e.task_id', $task->id)->join('worker_profiles as w', 'w.id', '=', 'e.worker_profile_id')
            ->orderBy('e.created_at')->orderBy('e.id')->addSelect('w.*')->get()
            ->map(function ($e) use (&$position) {
                $status = $this->status($e);

                return ['worker' => TaskPresenter::workerPublic($e), 'status' => $status, 'position' => $status === 'waiting' ? ++$position : null,
                    'joined_at' => $this->iso($e->joined_at), 'offer_expires_at' => $status === 'offered' ? $this->iso($e->offer_expires_at) : null];
            })->all();
    }

    public function forWorker(WorkerProfile $worker): array
    {
        $rows = $this->entries()->where('e.worker_profile_id', $worker->id)->orderByDesc('e.created_at')->orderByDesc('e.id')->limit(100)->get();
        $tasks = Task::withoutGlobalScope('tenant')->withCoordinates()->whereIn('tasks.id', $rows->pluck('entry_task_id'))->get()->keyBy('id');
        TaskPresenter::preload($tasks);

        return $rows->map(function ($e) use ($tasks) {
            $status = $this->status($e);

            return ['status' => $status, 'joined_at' => $this->iso($e->joined_at),
                'offer' => $status === 'offered' ? ['id' => $e->offer_id, 'kind' => 'waitlist_hold', 'expires_at' => $this->iso($e->offer_expires_at)] : null,
                'task' => TaskPresenter::card($tasks[$e->entry_task_id])];
        })->all();
    }

    private function entries(): Builder
    {
        return DB::table('waitlist_entries as e')->join('tasks as t', 't.id', '=', 'e.task_id')
            ->leftJoin('offers as o', 'o.id', '=', DB::raw("(SELECT MAX(x.id) FROM offers x WHERE x.task_id = e.task_id AND x.worker_profile_id = e.worker_profile_id AND x.kind = 'waitlist_hold')"))
            ->select(['e.task_id as entry_task_id', 'e.status as entry_status', 'e.created_at as joined_at', 't.posting_status', 't.starts_at as task_starts_at',
                'o.ulid as offer_id', 'o.status as offer_status', 'o.expires_at as offer_expires_at'])
            ->selectRaw("EXISTS (SELECT 1 FROM assignments a WHERE a.task_id = e.task_id AND a.worker_profile_id = e.worker_profile_id AND a.status IN ('active', 'completed')) AS has_booking");
    }

    private function status(object $e): string
    {
        if ($e->has_booking) {
            return 'booked';
        }
        $open = in_array($e->posting_status, ['published', 'filled'], true) && Carbon::parse($e->task_starts_at, 'UTC')->isFuture();

        return match ($e->entry_status) {
            'waiting' => $open ? 'waiting' : 'closed',
            'offered' => match (true) {
                $e->offer_status === 'pending' && $open && Carbon::parse($e->offer_expires_at, 'UTC')->isFuture() => 'offered',
                $e->offer_status === 'declined' => 'declined',
                default => 'expired',
            },
            default => $e->entry_status,   // left, expired
        };
    }

    private function iso(?string $utc): ?string
    {
        return $utc ? Carbon::parse($utc, 'UTC')->toIso8601String() : null;
    }
}
