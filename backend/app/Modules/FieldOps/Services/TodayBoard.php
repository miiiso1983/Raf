<?php

namespace App\Modules\FieldOps\Services;

use App\Modules\Access\Services\Authorizer;
use App\Modules\Settings\Services\Settings;
use App\Modules\Tenancy\Models\OrganizationMembership;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The company's working day (Baghdad time): who arrived, who is late, what waits for review and which worker pay is overdue.
 * Read only. Each part follows the member's own permission and branches; a part they may not see is null, not zero.
 */
class TodayBoard
{
    private const TIMEZONE = 'Asia/Baghdad';

    private const MAX_ROWS = 200;

    private const REVIEW_ROWS = 8;

    /** Attendance states in the order the company should look at them. */
    private const ORDER = ['no_show', 'late', 'awaiting_site_approval', 'on_site', 'upcoming', 'submitted', 'no_show_confirmed'];

    public function __construct(private Authorizer $authz, private Settings $settings) {}

    public function for(OrganizationMembership $m): array
    {
        $day = now(self::TIMEZONE)->startOfDay();
        $from = $day->copy()->utc();
        $to = $day->copy()->addDay()->utc();
        $rows = $this->attendance($m, $from, $to);
        $states = $rows->countBy('state');
        $n = fn (string ...$s) => (int) collect($s)->sum(fn ($k) => $states[$k] ?? 0);

        return [
            'date' => $day->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'tasks' => $this->tasks($m, $from, $to),
            'attendance' => [
                'total' => $rows->count(),
                'arrived' => $n('awaiting_site_approval', 'on_site', 'submitted'),
                'late' => $n('late'),
                'no_show' => $n('no_show', 'no_show_confirmed'),
                'upcoming' => $n('upcoming'),
                'awaiting_site_approval' => $n('awaiting_site_approval'),
                'data' => $rows->take(self::MAX_ROWS)->values()->all(),
            ],
            'review' => $this->review($m),
            'overdue_payments' => $this->overduePayments($m),
        ];
    }

    /** Today's bookings, plus no-shows of earlier days that still wait for the company's decision. */
    private function attendance(OrganizationMembership $m, Carbon $from, Carbon $to): Collection
    {
        // "Late" means the same here as in the worker's reliability score.
        $grace = (int) $this->settings->get('reliability.late_grace_min', $m->organization_id);
        $contact = $this->authz->allowedBranchIds($m, 'worker.contact.view');

        $q = DB::table('assignments as a')->join('tasks as t', 't.id', '=', 'a.task_id')->join('task_slots as s', 's.id', '=', 'a.task_slot_id')
            ->join('worker_profiles as w', 'w.id', '=', 'a.worker_profile_id')->join('users as u', 'u.id', '=', 'w.user_id')
            ->leftJoin('branches as b', 'b.id', '=', 't.branch_id')->leftJoin('retail_locations as r', 'r.id', '=', 't.retail_location_id')
            ->whereIn('a.status', ['active', 'completed', 'no_show'])
            ->where(fn ($w) => $w->where(fn ($d) => $d->where('a.starts_at', '<', $to)->where('a.ends_at', '>', $from))
                ->orWhere(fn ($d) => $d->where('a.starts_at', '<', $to)->where('a.status', 'active')->where('s.execution_status', 'no_show')));

        return $this->scope($q, $m, 'tasks.view')->orderBy('a.starts_at')->orderBy('a.id')
            ->get(['a.ulid', 'a.status', 'a.starts_at', 'a.ends_at', 'a.arrived_at', 's.execution_status', 't.ulid as task_id', 't.title', 't.address', 't.branch_id',
                'b.name as branch_name', 'r.name as retail_name', 'w.first_name', 'w.family_name', 'u.phone_e164'])
            ->map(function ($r) use ($grace, $contact) {
                $starts = Carbon::parse($r->starts_at);
                $arrived = $r->arrived_at ? Carbon::parse($r->arrived_at) : null;
                $state = $this->state($r, $starts->copy()->addMinutes($grace));
                $lateBy = (int) floor($starts->diffInMinutes($arrived ?? now(), false));

                return [
                    'assignment_id' => $r->ulid, 'task_id' => $r->task_id, 'title' => $r->title, 'state' => $state,
                    'starts_at' => $starts->toIso8601String(), 'ends_at' => Carbon::parse($r->ends_at)->toIso8601String(), 'arrived_at' => $arrived?->toIso8601String(),
                    'late_minutes' => ($state === 'late' || $arrived) && $lateBy > $grace ? $lateBy : null,
                    'place' => json_decode((string) ($r->retail_name ?? $r->branch_name), true), 'address' => $r->address,
                    'worker' => ['name' => trim($r->first_name.' '.$r->family_name),
                        'phone' => $r->status !== 'no_show' && ($contact === null || in_array($r->branch_id, $contact)) ? $r->phone_e164 : null],
                ];
            })
            ->sortBy(fn ($r) => array_search($r['state'], self::ORDER, true))->values();   // stable: start time stays the second key
    }

    private function state(object $r, Carbon $lateFrom): string
    {
        return match (true) {
            $r->status === 'no_show' => 'no_show_confirmed',
            $r->status === 'completed', $r->execution_status === 'submitted' => 'submitted',
            $r->execution_status === 'no_show' => 'no_show',
            $r->execution_status === 'start_approval_pending' => 'awaiting_site_approval',
            $r->execution_status === 'booked' => now()->gt($lateFrom) ? 'late' : 'upcoming',
            default => 'on_site',
        };
    }

    /** Tasks running today and the places still without a worker. */
    private function tasks(OrganizationMembership $m, Carbon $from, Carbon $to): array
    {
        $today = fn () => $this->scope(DB::table('tasks as t'), $m, 'tasks.view')->where('t.starts_at', '<', $to)->where('t.ends_at', '>', $from);

        return [
            'total' => $today()->whereIn('t.posting_status', ['published', 'filled', 'in_execution', 'completed'])->count(),
            'open_slots' => $today()->join('task_slots as s', 's.task_id', '=', 't.id')->whereIn('t.posting_status', ['published', 'filled', 'in_execution'])
                ->where('t.ends_at', '>', now())->whereIn('s.execution_status', ['open', 'held'])->count(),
        ];
    }

    /** Submitted work of any day, the nearest automatic approval first (REQ-REV-002). */
    private function review(OrganizationMembership $m): ?array
    {
        if (! $this->authz->membershipHasAny($m, 'work.review')) {
            return null;
        }
        $q = $this->scope(DB::table('task_slots as s')->join('tasks as t', 't.id', '=', 's.task_id')->join('assignments as a', 'a.id', '=', 's.current_assignment_id')
            ->join('worker_profiles as w', 'w.id', '=', 'a.worker_profile_id'), $m, 'work.review')->where('s.review_status', 'under_review');

        return [
            'total' => $q->clone()->count(),
            'data' => $q->orderByRaw('s.review_due_at IS NULL')->orderBy('s.review_due_at')->orderBy('s.id')->limit(self::REVIEW_ROWS)
                ->get(['a.ulid', 'a.submitted_at', 's.review_due_at', 't.ulid as task_id', 't.title', 'w.first_name', 'w.family_name'])
                ->map(fn ($r) => [
                    'assignment_id' => $r->ulid, 'task_id' => $r->task_id, 'title' => $r->title, 'worker' => trim($r->first_name.' '.$r->family_name),
                    'submitted_at' => $r->submitted_at ? Carbon::parse($r->submitted_at)->toIso8601String() : null,
                    'review_due_at' => $r->review_due_at ? Carbon::parse($r->review_due_at)->toIso8601String() : null,
                ])->all(),
        ];
    }

    /** Worker pay past its due date, as flagged by the daily finance sweep. */
    private function overduePayments(OrganizationMembership $m): ?array
    {
        if (! $this->authz->membershipHasAny($m, 'receivables.view')) {
            return null;
        }
        $r = $this->scope(DB::table('worker_receivables as r')->join('task_slots as s', 's.id', '=', 'r.task_slot_id')->join('tasks as t', 't.id', '=', 's.task_id'), $m, 'receivables.view')
            ->where('r.overdue', true)->selectRaw('COUNT(*) n, COALESCE(SUM(r.total_iqd - r.confirmed_paid_iqd), 0) amount, MIN(r.due_at) oldest')->first();

        return ['count' => (int) $r->n, 'amount_iqd' => (int) $r->amount, 'oldest_due_at' => $r->oldest ? Carbon::parse($r->oldest)->toIso8601String() : null];
    }

    /** Own organization always; own branches only when the permission was granted per branch or region. */
    private function scope(Builder $q, OrganizationMembership $m, string $permission): Builder
    {
        $branches = $this->authz->allowedBranchIds($m, $permission);

        return $q->where('t.organization_id', $m->organization_id)->when($branches !== null, fn ($w) => $w->whereIn('t.branch_id', $branches));
    }
}
