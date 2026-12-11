<?php

namespace App\Modules\Marketplace\Services;

use App\Modules\Marketplace\Models\Task;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\Memo;
use App\Modules\Workers\Models\WorkerProfile;
use Illuminate\Support\Facades\DB;

/**
 * Rule-based match score in [0, 1] (REQ-MAT-001). Weights are policy (`matching.weights`).
 * Workers without ratings get the neutral prior (`matching.new_worker_prior`) so they are not ranked last (REQ-MAT-005).
 */
class MatchScorer
{
    public function __construct(private Settings $settings) {}

    /** @return array{score: float, components: array<string, float>} */
    public function score(Task $task, WorkerProfile $worker, int $distanceM): array
    {
        $radius = max(1, (int) $this->settings->get('matching.feed_radius_m'));
        $prior = (float) $this->settings->get('matching.new_worker_prior');
        $c = [
            'distance' => max(0.0, 1 - $distanceM / $radius),
            'skills' => $this->skills($task, $worker),
            'availability' => $this->availability($task, $worker),
            'rating' => (($worker->rating_avg !== null ? (float) $worker->rating_avg : $prior) / 5),
            'reliability' => $worker->reliability_score !== null ? min(1.0, (float) $worker->reliability_score / 100) : 0.8,
            'experience' => min(1.0, $worker->experience_years / 5),
            'training' => 1.0,   // Academy requirements arrive in Phase 6
        ];

        return ['score' => round(self::combine($c, (array) $this->settings->get('matching.weights')), 4), 'components' => $c];
    }

    /** Weighted average; unknown weight keys are ignored and weights are normalized. */
    public static function combine(array $components, array $weights): float
    {
        $sum = 0.0;
        $total = 0.0;
        foreach ($weights as $k => $w) {
            if (isset($components[$k])) {
                $sum += $components[$k] * (float) $w;
                $total += (float) $w;
            }
        }

        return $total > 0 ? $sum / $total : 0.0;
    }

    private function skills(Task $task, WorkerProfile $worker): float
    {
        $required = $task->required_skills ?? [];
        if (! $required) {
            return 1.0;
        }
        $has = count(array_intersect($required, Eligibility::workerSkills($worker->id)));

        return $has / count($required);
    }

    private function availability(Task $task, WorkerProfile $worker): float
    {
        $rows = Memo::get()->remember("worker.availability.{$worker->id}", fn () => DB::table('worker_availability')->where('worker_profile_id', $worker->id)->get());
        if ($rows->isEmpty()) {
            return 0.5;   // unknown
        }
        $start = $task->starts_at->copy()->setTimezone('Asia/Baghdad');
        $end = $task->ends_at->copy()->setTimezone('Asia/Baghdad');
        $weekday = (int) $start->format('w');   // 0 = Sunday, matches worker_availability.weekday

        return $rows->contains(fn ($r) => (int) $r->weekday === $weekday
            && substr($r->start_time, 0, 5) <= $start->format('H:i') && substr($r->end_time, 0, 5) >= $end->format('H:i')) ? 1.0 : 0.0;
    }
}
