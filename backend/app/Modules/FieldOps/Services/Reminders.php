<?php

namespace App\Modules\FieldOps\Services;

use App\Modules\FieldOps\Support\WorkNotices;
use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Settings\Services\Settings;
use Illuminate\Support\Facades\DB;

/** Reminds a worker before a booking starts (ADR-075): by default one day before, then two hours before. */
class Reminders
{
    public function __construct(private Settings $settings, private WorkNotices $notices) {}

    /** @return int reminders sent */
    public function run(): int
    {
        $first = (int) $this->settings->get('attendance.reminder_first_min');
        $second = (int) $this->settings->get('attendance.reminder_second_min');

        // Closest first, so a late run sends only the reminder that still makes sense.
        return $this->send($second, 'work.reminder_soon') + $this->send($first, 'work.reminder');
    }

    private function send(int $minutes, string $type): int
    {
        if ($minutes <= 0) {
            return 0;
        }
        $sent = 0;
        $rows = DB::table('assignments as a')->join('task_slots as s', 's.current_assignment_id', '=', 'a.id')->join('tasks as t', 't.id', '=', 'a.task_id')
            ->where('a.status', 'active')->where('s.execution_status', 'booked')->whereNull('a.on_the_way_at')
            ->where('a.starts_at', '>', now())->where('a.starts_at', '<=', now()->addMinutes($minutes))
            ->where(fn ($q) => $q->whereNull('a.reminded_before_min')->orWhere('a.reminded_before_min', '>', $minutes))
            // Someone who booked after this reminder was due has just seen the time.
            ->whereRaw('a.booked_at <= DATE_SUB(a.starts_at, INTERVAL ? MINUTE)', [$minutes])
            ->get(['a.id', 'a.starts_at', 't.title']);
        foreach ($rows as $r) {
            $sent += DB::transaction(function () use ($r, $minutes, $type) {
                // Claiming the row first keeps two overlapping runs from reminding twice.
                $claimed = Assignment::whereKey($r->id)->where('status', 'active')
                    ->where(fn ($q) => $q->whereNull('reminded_before_min')->orWhere('reminded_before_min', '>', $minutes))
                    ->update(['reminded_before_min' => $minutes]);
                if ($claimed) {
                    $a = Assignment::findOrFail($r->id);
                    $when = $a->starts_at->copy()->setTimezone('Asia/Baghdad')->format('d/m H:i');
                    $this->notices->toWorker($a, $type, ['name' => "{$r->title} ({$when})", 'starts_at' => $a->starts_at->toIso8601String()], "$type:{$a->ulid}");
                }

                return $claimed;
            });
        }

        return $sent;
    }
}
