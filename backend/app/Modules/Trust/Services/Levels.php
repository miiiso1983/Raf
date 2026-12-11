<?php

namespace App\Modules\Trust\Services;

use App\Modules\Notifications\Services\Notifier;
use App\Modules\Settings\Services\Settings;
use Illuminate\Support\Facades\DB;

/**
 * Professional levels Trainee → Bronze → Silver → Gold → Platinum (REQ-ACD-004, BR-LVL-01); bronze needs the orientation course once published (REQ-ACD-003).
 * Criteria live in the `academy.levels` setting. Levels only go up automatically (ADR-047): a drop in a
 * number never removes a level on its own, in line with "no penalty from an automated signal" (BR-RSK-02).
 */
class Levels
{
    public const ORDER = ['trainee', 'bronze', 'silver', 'gold', 'platinum'];

    public function __construct(private Settings $settings, private Notifier $notifier) {}

    public function facts(int $workerId): array
    {
        $w = DB::table('worker_profiles')->where('id', $workerId)->first(['completed_slots', 'reliability_score']);
        $passed = DB::table('certificates as c')->join('courses as k', 'k.id', '=', 'c.course_id')
            ->where('c.worker_profile_id', $workerId)->whereNull('c.revoked_at')->pluck('k.kind');
        $orientationExists = DB::table('courses')->where(['kind' => 'orientation', 'status' => 'published'])->exists();

        return [
            'tasks' => (int) $w->completed_slots,
            'reliability' => $w->reliability_score !== null ? (float) $w->reliability_score : null,
            'orientation' => ! $orientationExists || $passed->contains('orientation'),
            'pro_courses' => $passed->filter(fn ($k) => $k === 'professional')->count(),
        ];
    }

    /** Highest level whose criteria are met. */
    public function qualifies(array $facts): string
    {
        $level = 'trainee';
        foreach ($this->settings->get('academy.levels') as $name => $c) {
            $ok = $facts['tasks'] >= (int) ($c['tasks'] ?? 0)
                && (! ($c['orientation'] ?? false) || $facts['orientation'])
                && (! isset($c['reliability']) || ($facts['reliability'] !== null && $facts['reliability'] >= (float) $c['reliability']))
                && $facts['pro_courses'] >= (int) ($c['pro_courses'] ?? 0);
            if (! $ok) {
                break;   // levels are cumulative: Silver needs Bronze's criteria too
            }
            $level = $name;
        }

        return $level;
    }

    public function evaluate(int $workerId): string
    {
        return DB::transaction(function () use ($workerId) {
            $w = DB::table('worker_profiles')->where('id', $workerId)->lockForUpdate()->first(['level', 'user_id']);
            $facts = $this->facts($workerId);
            $target = $this->qualifies($facts);
            if (array_search($target, self::ORDER, true) <= array_search($w->level, self::ORDER, true)) {
                return $w->level;
            }
            DB::table('worker_profiles')->where('id', $workerId)->update(['level' => $target]);
            DB::table('worker_level_history')->insert(['worker_profile_id' => $workerId, 'from_level' => $w->level, 'to_level' => $target, 'facts' => json_encode($facts), 'created_at' => now()]);
            $this->notifier->notify((int) $w->user_id, 'academy', 'level.up', ['level' => $target], "level.up:$workerId:$target");

            return $target;
        });
    }

    /** Progress toward the next level, for the Passport. */
    public function next(string $current, array $facts): ?array
    {
        $levels = $this->settings->get('academy.levels');
        $i = array_search($current, self::ORDER, true);
        $name = self::ORDER[$i + 1] ?? null;
        if (! $name || ! isset($levels[$name])) {
            return null;
        }

        return ['level' => $name, 'criteria' => $levels[$name], 'facts' => $facts];
    }
}
