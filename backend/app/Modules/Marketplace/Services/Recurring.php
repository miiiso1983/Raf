<?php

namespace App\Modules\Marketplace\Services;

use App\Modules\Marketplace\Models\RecurringSchedule;
use App\Modules\Marketplace\Models\Task;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\OrganizationMembership;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Recurring tasks (REQ-TSK-004): a weekly schedule generates concrete occurrences within a rolling horizon
 * (`tasks.recurring_horizon_days`). Edits apply to future occurrences with no booking and no pending offer.
 */
class Recurring
{
    public function __construct(private Tasks $tasks, private Settings $settings) {}

    public function create(array $template, array $rule, OrganizationMembership $by): RecurringSchedule
    {
        $schedule = RecurringSchedule::create([
            'organization_id' => $by->organization_id, 'template' => $template, 'weekdays' => array_values(array_unique(array_map('intval', $rule['weekdays']))),
            'start_time' => $rule['start_time'], 'end_time' => $rule['end_time'], 'start_date' => $rule['start_date'], 'end_date' => $rule['end_date'],
            'auto_publish' => (bool) ($rule['auto_publish'] ?? false), 'created_by_membership_id' => $by->id, 'status' => 'active',
        ]);
        $this->generate($schedule->fresh());

        return $schedule->fresh();
    }

    /** Creates missing occurrences up to the horizon. Returns the number created. */
    public function generate(RecurringSchedule $s, ?Carbon $now = null): int
    {
        if ($s->status !== 'active') {
            return 0;
        }
        $now ??= Carbon::now('Asia/Baghdad');
        $horizon = (int) $this->settings->get('tasks.recurring_horizon_days', $s->organization_id);
        $from = Carbon::parse($s->start_date->toDateString(), $s->timezone)->max($now->copy()->setTimezone($s->timezone)->startOfDay());
        $until = Carbon::parse($s->end_date->toDateString(), $s->timezone)->min($now->copy()->setTimezone($s->timezone)->addDays($horizon));
        $by = OrganizationMembership::find($s->created_by_membership_id);
        $created = 0;
        for ($day = $from->copy(); $day->lte($until); $day->addDay()) {
            if (! in_array($day->isoWeekday(), $s->weekdays, true)) {
                continue;
            }
            [$start, $end] = $this->window($s, $day);
            if ($start->isPast()) {
                continue;
            }
            $exists = DB::table('tasks')->where(['recurring_schedule_id' => $s->id])->where('starts_at', $start->copy()->utc())->exists();
            if ($exists) {
                continue;
            }
            $task = $this->tasks->createDraft(array_merge($s->template, ['starts_at' => $start->toIso8601String(), 'ends_at' => $end->toIso8601String()]),
                $by, 'recurring_occurrence', ['recurring_schedule_id' => $s->id]);
            if ($s->auto_publish) {
                try {
                    $this->tasks->publish($task);
                } catch (DomainError) {
                    // Stays a draft (e.g. organization not verified); the requester sees it in the task list.
                }
            }
            $created++;
        }
        $s->update(['last_generated_until' => $until->toDateString()]);

        return $created;
    }

    /** Applies template / time changes to future, untouched occurrences only. Returns how many were updated. */
    public function update(RecurringSchedule $s, array $template, ?array $times): int
    {
        $s->update(array_filter(['template' => array_merge($s->template, $template), 'start_time' => $times['start_time'] ?? null, 'end_time' => $times['end_time'] ?? null]));
        $updated = 0;
        $future = Task::where('recurring_schedule_id', $s->id)->where('starts_at', '>', now())->whereIn('posting_status', ['draft', 'published'])
            ->where('booked_count', 0)->get();
        foreach ($future as $task) {
            if (DB::table('offers')->where(['task_id' => $task->id, 'status' => 'pending'])->exists()) {
                continue;
            }
            $changes = $template;
            if ($times) {
                [$start, $end] = $this->window($s->fresh(), $task->starts_at->copy()->setTimezone($s->timezone));
                $changes += ['starts_at' => $start->toIso8601String(), 'ends_at' => $end->toIso8601String()];
            }
            $this->tasks->updateDraft($task, $changes);
            $updated++;
        }

        return $updated;
    }

    public function stop(RecurringSchedule $s): void
    {
        $s->update(['status' => 'cancelled']);
    }

    /** @return array{0: Carbon, 1: Carbon} start and end in the schedule's timezone; an end before the start means overnight. */
    private function window(RecurringSchedule $s, Carbon $day): array
    {
        $start = Carbon::parse($day->toDateString().' '.$s->start_time, $s->timezone);
        $end = Carbon::parse($day->toDateString().' '.$s->end_time, $s->timezone);
        if ($end->lte($start)) {
            $end->addDay();
        }

        return [$start, $end];
    }
}
