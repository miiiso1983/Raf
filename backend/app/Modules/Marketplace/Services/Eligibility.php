<?php

namespace App\Modules\Marketplace\Services;

use App\Modules\Academy\Services\Academy;
use App\Modules\Marketplace\Models\Task;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\Memo;
use App\Modules\Workers\Models\WorkerProfile;
use Illuminate\Support\Facades\DB;

/**
 * Server-side eligibility (REQ-ASG-007). Returns null when the worker may take the task,
 * otherwise a stable reason code that the client can explain.
 */
class Eligibility
{
    public function __construct(private Settings $settings) {}

    public function reason(Task $task, WorkerProfile $worker, bool $checkCutoff = true): ?string
    {
        if ($worker->verification_status !== 'verified') {
            return 'not_verified';
        }
        // ADR-068: store-review demo workers and demo companies only ever see each other.
        $demoOrg = Memo::get()->remember("org.demo.{$task->organization_id}", fn () => (bool) DB::table('organizations')->where('id', $task->organization_id)->value('is_demo'));
        if ($demoOrg !== (bool) $worker->is_demo) {
            return 'not_available';
        }
        if (! $worker->is_accepting) {
            return 'not_accepting';
        }
        // Temporary restriction from a risk case a person confirmed (BR-RSK-02); never from a signal alone.
        $restricted = Memo::get()->remember("user.restricted.{$worker->user_id}", fn () => DB::table('users')->where('id', $worker->user_id)->value('restricted_until'));
        if ($restricted && now()->lessThan($restricted)) {
            return 'account_restricted';
        }
        if ($checkCutoff && $task->starts_at->copy()->subMinutes((int) $this->settings->get('booking.cutoff_before_start_min', $task->organization_id))->isPast()) {
            return 'too_late';
        }
        $required = $task->required_skills ?? [];
        if ($required) {
            $has = count(array_intersect($required, self::workerSkills($worker->id)));
            if ($has < count($required)) {
                return 'skills_missing';
            }
        }
        if ($worker->experience_years < $task->min_experience_years) {
            return 'experience_insufficient';
        }
        if ($task->min_rating !== null) {
            // New workers without ratings are eligible unless the requester opted out (REQ-MAT-005).
            if ($worker->rating_avg === null ? ! $task->allow_unrated : (float) $worker->rating_avg < (float) $task->min_rating) {
                return 'rating_insufficient';
            }
        }
        if ($task->max_distance_m !== null && $this->distanceM($task, $worker) > $task->max_distance_m) {
            return 'too_far';
        }
        // Training required by the task, and the orientation course when the platform requires it (REQ-ACD-002/003).
        if ($task->exists && app(Academy::class)->missingFor($task->id, $worker->id)) {
            return 'training_required';
        }
        $orgMember = Memo::get()->remember("member.{$task->organization_id}.{$worker->user_id}", fn () => DB::table('organization_memberships')->where(['organization_id' => $task->organization_id, 'user_id' => $worker->user_id, 'status' => 'active'])->exists());
        if ($orgMember) {
            return 'conflict_of_interest';   // REQ-TEN-006: members cannot work their own organization's tasks
        }

        return null;
    }

    /** The worker's skill keys, read once per request. */
    public static function workerSkills(int $workerId): array
    {
        return Memo::get()->remember("worker.skills.$workerId", fn () => DB::table('worker_skills as ws')->join('skills as s', 's.id', '=', 'ws.skill_id')
            ->where('ws.worker_profile_id', $workerId)->pluck('s.key')->all());
    }

    /** Straight-line distance between the worker's private home point and the task (never exposed exactly). */
    public function distanceM(Task $task, WorkerProfile $worker): int
    {
        return (int) DB::selectOne(
            'SELECT ROUND(ST_Distance_Sphere(w.home_location, t.location)) AS d FROM worker_profiles w, tasks t WHERE w.id = ? AND t.id = ?',
            [$worker->id, $task->id],
        )->d;
    }
}
