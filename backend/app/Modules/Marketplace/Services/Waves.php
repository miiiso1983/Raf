<?php

namespace App\Modules\Marketplace\Services;

use App\Modules\Marketplace\Models\Task;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Settings\Services\Settings;
use App\Modules\Workers\Models\WorkerProfile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Geographic notification waves (REQ-MAT-003): the radius widens with time since publishing
 * (`matching.waves` = [[minutes, metres|null], …]); urgent tasks move faster (`matching.urgent_wave_factor`).
 * Favorites of the organization are told at publish time. Waves stop when the task is filled.
 * Workers' home points are used server-side only and never leave the database query (REQ-MAT-004).
 */
class Waves
{
    public function __construct(private Settings $settings, private Eligibility $eligibility, private MatchScorer $scorer, private Notifier $notifier) {}

    /** @return int notifications created */
    public function run(?Carbon $now = null): int
    {
        $now ??= Carbon::now();
        $sent = 0;
        $tasks = Task::withoutGlobalScope('tenant')->where('posting_status', 'published')->whereIn('assignment_method', ['instant', 'application'])
            ->where('starts_at', '>', $now)->whereColumn('booked_count', '<', 'required_workers')->get();
        foreach ($tasks as $task) {
            $sent += $this->runTask($task, $now);
        }

        return $sent;
    }

    public function currentWave(Task $task, Carbon $now): array
    {
        $factor = $task->is_urgent ? (float) $this->settings->get('matching.urgent_wave_factor') : 1.0;
        $elapsed = $task->published_at->diffInSeconds($now, false) / 60;
        $index = 0;
        $radius = 0;
        foreach ((array) $this->settings->get('matching.waves') as $i => [$offset, $r]) {
            if ($offset * $factor <= $elapsed) {
                $index = $i;
                $radius = $r;   // null = whole governorate
            }
        }

        return [$index, $radius];
    }

    private function runTask(Task $task, Carbon $now): int
    {
        [$wave, $radius] = $this->currentWave($task, $now);
        $q = DB::table('worker_profiles as w')
            ->crossJoin('tasks as t')->where('t.id', $task->id)
            ->where('w.verification_status', 'verified')->where('w.is_accepting', true)
            ->whereNotExists(fn ($s) => $s->from('matching_events as e')->whereColumn('e.worker_profile_id', 'w.id')->where('e.task_id', $task->id)->where('e.event', 'notified'))
            ->selectRaw('w.id, ROUND(ST_Distance_Sphere(w.home_location, t.location)) AS distance_m');
        $favorites = DB::table('favorite_workers')->where('organization_id', $task->organization_id)->pluck('worker_profile_id')->all();
        $q->where(function ($w) use ($radius, $task, $favorites) {
            $radius === null ? $w->where('w.governorate_id', $task->governorate_id) : $w->whereRaw('ST_Distance_Sphere(w.home_location, t.location) <= ?', [$radius]);
            if ($favorites) {
                $w->orWhereIn('w.id', $favorites);   // "favorites first" (REQ-ASG-009)
            }
        });
        $sent = 0;
        foreach ($q->limit(500)->get() as $row) {
            $worker = WorkerProfile::find($row->id);
            if ($this->eligibility->reason($task, $worker) !== null) {
                continue;
            }
            $score = $this->scorer->score($task, $worker, (int) $row->distance_m)['score'];
            DB::table('matching_events')->insert(['task_id' => $task->id, 'worker_profile_id' => $worker->id, 'event' => 'notified',
                'score' => $score, 'distance_m' => (int) $row->distance_m, 'wave' => $wave, 'created_at' => now()]);
            if ($this->notifier->notify($worker->user_id, 'tasks', 'task.available', ['task_id' => $task->ulid, 'urgent' => $task->is_urgent], "task.available:{$task->ulid}")) {
                $sent++;
            }
        }

        return $sent;
    }
}
