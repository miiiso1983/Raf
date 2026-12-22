<?php

namespace App\Modules\FieldOps\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\Authorizer;
use App\Modules\FieldOps\Services\Attendance;
use App\Modules\FieldOps\Services\Extensions;
use App\Modules\FieldOps\Services\TodayBoard;
use App\Modules\FieldOps\Services\Work;
use App\Modules\FieldOps\Support\WorkPresenter;
use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Marketplace\Models\Task;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Requester side of field work: site approval, attendance exceptions, review, no-shows, extensions (Phase 3). */
class RequesterWorkController extends Controller
{
    public function __construct(private TenantContext $ctx, private Authorizer $authz, private WorkPresenter $presenter) {}

    public function show(Organization $organization, string $task, string $assignment): JsonResponse
    {
        [$t, $a] = $this->resolve($task, $assignment, 'tasks.view');

        return response()->json($this->presenter->present($a, requester: true));
    }

    /** GET /organizations/{org}/today — the company's home page: attendance, review queue and overdue pay (REQ-ASG-012). */
    public function today(Organization $organization, TodayBoard $board): JsonResponse
    {
        $m = $this->ctx->membership();
        if (! $this->authz->membershipHasAny($m, 'tasks.view')) {
            throw DomainError::make('auth.forbidden', 403, ['permission' => 'tasks.view']);
        }

        return response()->json($board->for($m));
    }

    /** GET /organizations/{org}/work/review-queue — submitted work waiting for this company's review, oldest first. */
    public function reviewQueue(Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.view');
        $rows = DB::table('task_slots as s')
            ->join('tasks as t', 't.id', '=', 's.task_id')
            ->join('assignments as a', fn ($j) => $j->on('a.task_slot_id', '=', 's.id')->whereNull('a.cancelled_at'))
            ->join('worker_profiles as w', 'w.id', '=', 'a.worker_profile_id')
            ->where('t.organization_id', $organization->id)
            ->where('s.review_status', 'under_review')
            ->orderBy('a.submitted_at')->limit(100)
            ->get(['a.ulid as assignment_id', 't.ulid as task_id', 't.title', 'a.submitted_at', 'w.first_name', 'w.family_name',
                DB::raw('(select count(*) from task_evidence e where e.assignment_id = a.id and e.superseded_by_id is null) as photos')]);

        return response()->json(['data' => $rows->map(fn ($r) => [
            'assignment_id' => $r->assignment_id, 'task_id' => $r->task_id, 'title' => $r->title,
            'worker' => trim($r->first_name.' '.$r->family_name), 'submitted_at' => $r->submitted_at ? Carbon::parse($r->submitted_at)->toIso8601String() : null,
            'photos' => (int) $r->photos,
        ])->values()]);
    }

    public function qr(Organization $organization, string $task, Attendance $attendance): JsonResponse
    {
        $t = Task::where('ulid', $task)->first() ?? throw DomainError::make('resource.not_found', 404);
        $this->authz->authorizeMembership($this->ctx->membership(), 'attendance.site_approve', $t->branch_id);

        return response()->json($attendance->qrToken($t));
    }

    public function siteApprove(Organization $organization, string $task, string $assignment, Attendance $attendance): JsonResponse
    {
        [, $a] = $this->resolve($task, $assignment, 'attendance.site_approve');

        return response()->json($attendance->siteApprove($a));
    }

    public function supervisorCheckIn(Request $request, Organization $organization, string $task, string $assignment, Attendance $attendance): JsonResponse
    {
        [, $a] = $this->resolve($task, $assignment, 'attendance.exception_approve');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']])['reason'];

        return response()->json($attendance->supervisorCheckIn($a, $reason), 201);
    }

    public function approve(Request $request, Organization $organization, string $task, string $assignment, Work $work): JsonResponse
    {
        [, $a] = $this->resolve($task, $assignment, 'work.review');
        $data = $request->validate(['review_version' => ['required', 'integer'], 'note' => ['nullable', 'string', 'max:1000']]);

        return response()->json($work->approve($a, $data['review_version'], $data['note'] ?? null));
    }

    public function requestCorrection(Request $request, Organization $organization, string $task, string $assignment, Work $work): JsonResponse
    {
        [, $a] = $this->resolve($task, $assignment, 'work.review');
        $data = $request->validate([
            'review_version' => ['required', 'integer'], 'items' => ['required', 'array', 'min:1', 'max:30'], 'items.*' => ['string', 'max:60'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        return response()->json($work->requestCorrection($a, $data['review_version'], $data['items'], $data['reason']));
    }

    public function reject(Request $request, Organization $organization, string $task, string $assignment, Work $work): JsonResponse
    {
        [, $a] = $this->resolve($task, $assignment, 'work.review');
        $data = $request->validate(['review_version' => ['required', 'integer'], 'reason' => ['required', 'string', 'min:5', 'max:1000']]);

        return response()->json($work->reject($a, $data['review_version'], $data['reason']));
    }

    public function resolveNoShow(Request $request, Organization $organization, string $task, string $assignment, Work $work): JsonResponse
    {
        [, $a] = $this->resolve($task, $assignment, 'attendance.exception_approve');
        $data = $request->validate(['confirm' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:500']]);

        return response()->json($work->resolveNoShow($a, $data['confirm'], $data['note'] ?? null));
    }

    public function proposeExtension(Request $request, Organization $organization, string $task, string $assignment, Extensions $extensions): JsonResponse
    {
        [, $a] = $this->resolve($task, $assignment, 'extensions.approve');
        $data = $request->validate(['additional_minutes' => ['required', 'integer', 'between:15,480'], 'additional_pay_iqd' => ['required', 'integer', 'between:0,100000000']]);

        return response()->json($extensions->propose($a, 'requester', $data['additional_minutes'], $data['additional_pay_iqd']), 201);
    }

    public function decideExtension(Request $request, Organization $organization, string $task, string $assignment, string $extension, Extensions $extensions): JsonResponse
    {
        [, $a] = $this->resolve($task, $assignment, 'extensions.approve');
        $accept = $request->validate(['accept' => ['required', 'boolean']])['accept'];

        return response()->json($extensions->decide($a, $extension, 'requester', $accept));
    }

    /** @return array{0: Task, 1: Assignment} */
    private function resolve(string $task, string $assignment, string $permission): array
    {
        $t = Task::where('ulid', $task)->first() ?? throw DomainError::make('resource.not_found', 404);   // tenant-scoped
        $this->authz->authorizeMembership($this->ctx->membership(), $permission, $t->branch_id);
        $a = Assignment::where(['ulid' => $assignment, 'task_id' => $t->id])->first() ?? throw DomainError::make('resource.not_found', 404);

        return [$t, $a];
    }
}
