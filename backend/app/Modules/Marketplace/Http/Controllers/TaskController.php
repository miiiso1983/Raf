<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Access\Services\Authorizer;
use App\Modules\Marketplace\Models\Application;
use App\Modules\Marketplace\Models\Offer;
use App\Modules\Marketplace\Models\Task;
use App\Modules\Marketplace\Services\Booking;
use App\Modules\Marketplace\Services\Tasks;
use App\Modules\Marketplace\Services\Waitlist;
use App\Modules\Marketplace\Support\TaskPresenter;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Support\TenantContext;
use App\Modules\Workers\Models\WorkerProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Requester side of the task engine, always inside an organization context. */
class TaskController
{
    use Concerns;

    private const CALENDAR_MAX_DAYS = 42;   // six weeks: a full month grid

    private const CALENDAR_MAX_ROWS = 1000;

    public function __construct(private Authorizer $authz, private TenantContext $ctx, private Tasks $tasks, private Booking $booking) {}

    public function index(Request $request, Organization $organization): JsonResponse
    {
        $m = $this->ctx->membership();
        if (! $this->authz->membershipHasAny($m, 'tasks.view')) {
            $this->authz->authorizeMembership($m, 'tasks.view');
        }
        $data = $request->validate([
            'status' => ['nullable', 'string'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
            'campaign_id' => ['nullable', 'string'], 'limit' => ['nullable', 'integer', 'between:1,200'],
        ]);
        $q = Task::query()->withCoordinates()->orderBy('starts_at');
        $allowed = $this->authz->allowedBranchIds($m, 'tasks.view');
        if ($allowed !== null) {
            $q->whereIn('tasks.branch_id', $allowed);   // branch-scoped roles see only their branches' tasks
        }
        if (! empty($data['status'])) {
            $q->whereIn('posting_status', explode(',', $data['status']));
        }
        if (! empty($data['from'])) {
            $q->where('starts_at', '>=', Carbon::parse($data['from'])->utc());
        }
        if (! empty($data['to'])) {
            $q->where('starts_at', '<', Carbon::parse($data['to'])->utc());
        }
        if (! empty($data['campaign_id'])) {
            $q->where('campaign_id', DB::table('campaigns')->where('ulid', $data['campaign_id'])->value('id') ?? 0);
        }

        $tasks = $q->limit($data['limit'] ?? 100)->get();
        TaskPresenter::preload($tasks);

        $applications = DB::table('applications')->whereIn('task_id', $tasks->pluck('id'))->where('status', 'submitted')->groupBy('task_id')->selectRaw('task_id, COUNT(*) n')->pluck('n', 'task_id');

        return response()->json(['data' => $tasks->map(fn ($t) => TaskPresenter::card($t) + ['booked_count' => $t->booked_count, 'applications_count' => (int) ($applications[$t->id] ?? 0)])]);
    }

    public function store(Request $request, Organization $organization): JsonResponse
    {
        $data = $request->validate($this->taskRules(true) + [
            'type' => ['nullable', 'in:single,route'],
            'route_stops' => ['required_if:type,route', 'array', 'min:2', 'max:30'],
            'route_stops.*.retail_location_id' => ['required', 'string'],
            'route_stops.*.planned_duration_min' => ['required', 'integer', 'between:5,480'],
        ]);
        $this->assertDuration($data);
        $branchId = isset($data['branch_id']) ? DB::table('branches')->where(['ulid' => $data['branch_id'], 'organization_id' => $organization->id])->value('id') : null;
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.create_draft', $branchId);

        $links = [];
        if (($data['type'] ?? 'single') === 'route') {
            if ((int) $data['required_workers'] !== 1) {
                throw DomainError::make('tasks.route_single_worker', 422);
            }
            $links['route_id'] = $this->createRoute($organization->id, $data['route_stops']);
            $data['retail_location_id'] = $data['route_stops'][0]['retail_location_id'];
        }
        $task = $this->tasks->createDraft($data, $this->ctx->membership(), $data['type'] ?? 'single', $links);

        return response()->json(TaskPresenter::full($task), 201);
    }

    public function show(Organization $organization, string $task): JsonResponse
    {
        $t = $this->orgTask($task);
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.view', $t->branch_id);

        return response()->json(TaskPresenter::full($t));
    }

    public function update(Request $request, Organization $organization, string $task): JsonResponse
    {
        $t = $this->orgTask($task);
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.create_draft', $t->branch_id);
        $data = $request->validate($this->taskRules(false));
        $start = $data['starts_at'] ?? $t->starts_at->toIso8601String();
        $end = $data['ends_at'] ?? $t->ends_at->toIso8601String();
        if (strtotime($end) <= strtotime($start)) {
            throw ValidationException::withMessages(['ends_at' => [__('validation.after', ['attribute' => 'ends_at', 'date' => 'starts_at'])]]);
        }
        $this->assertDuration(['starts_at' => $start, 'ends_at' => $end]);

        return response()->json(TaskPresenter::full($this->tasks->updateDraft($t, $data)));
    }

    public function publish(Organization $organization, string $task): JsonResponse
    {
        $t = $this->orgTask($task);
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.publish', $t->branch_id);
        $r = $this->tasks->publish($t, $this->ctx->membership());

        return response()->json(TaskPresenter::full($r['task']) + ['warnings' => $r['warnings'], 'approval' => $r['approval'] ?? null]);
    }

    public function cancel(Request $request, Organization $organization, string $task): JsonResponse
    {
        $t = $this->orgTask($task);
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.cancel', $t->branch_id);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];

        return response()->json(TaskPresenter::full($this->booking->cancelTask($t, $reason)));
    }

    public function duplicate(Request $request, Organization $organization, string $task): JsonResponse
    {
        $t = $this->orgTask($task);
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.create_draft', $t->branch_id);
        $data = $request->validate(['starts_at' => ['nullable', 'date', 'after:now'], 'ends_at' => ['nullable', 'required_with:starts_at', 'date', 'after:starts_at']]);

        return response()->json(TaskPresenter::full($this->tasks->duplicate($t, $this->ctx->membership(), $data['starts_at'] ?? null, $data['ends_at'] ?? null)), 201);
    }

    /** Applicants ranked by match score; new workers carry the neutral prior (REQ-MAT-005). No phones here. */
    public function applications(Organization $organization, string $task): JsonResponse
    {
        $t = $this->orgTask($task);
        $this->authz->authorizeMembership($this->ctx->membership(), 'applications.select', $t->branch_id);
        $rows = DB::table('applications as a')->join('worker_profiles as w', 'w.id', '=', 'a.worker_profile_id')
            ->where('a.task_id', $t->id)->whereIn('a.status', ['submitted', 'selected'])->orderByDesc('a.match_score')->orderBy('a.id')
            ->get(['a.ulid as application_id', 'a.status', 'a.note', 'a.match_score', 'a.created_at', 'w.*']);

        return response()->json(['data' => $rows->map(fn ($r) => [
            'id' => $r->application_id, 'status' => $r->status, 'note' => $r->note, 'match_score' => (float) $r->match_score, 'created_at' => $r->created_at,
            'worker' => TaskPresenter::workerPublic($r),
        ])]);
    }

    public function select(Organization $organization, string $task, string $application): JsonResponse
    {
        $t = $this->orgTask($task);
        $this->authz->authorizeMembership($this->ctx->membership(), 'applications.select', $t->branch_id);
        $app = Application::where(['task_id' => $t->id, 'ulid' => $application])->firstOrFail();
        $offer = $this->booking->select($t, $app, $this->ctx->membership());

        return response()->json(['offer_id' => $offer->ulid, 'expires_at' => $offer->expires_at->toIso8601String()], 201);
    }

    public function rejectApplication(Organization $organization, string $task, string $application): JsonResponse
    {
        $t = $this->orgTask($task);
        $this->authz->authorizeMembership($this->ctx->membership(), 'applications.select', $t->branch_id);
        $app = Application::where(['task_id' => $t->id, 'ulid' => $application, 'status' => 'submitted'])->firstOrFail();
        $app->update(['status' => 'rejected']);

        return response()->json(['status' => 'rejected']);
    }

    public function offer(Request $request, Organization $organization, string $task): JsonResponse
    {
        $t = $this->orgTask($task);
        $this->authz->authorizeMembership($this->ctx->membership(), 'applications.select', $t->branch_id);
        $workerId = $request->validate(['worker_id' => ['required', 'string']])['worker_id'];
        $worker = WorkerProfile::where('ulid', $workerId)->first() ?? throw DomainError::make('resource.not_found', 404);
        $offer = $this->booking->offerDirect($t, $worker, $this->ctx->membership());

        return response()->json(['offer_id' => $offer->ulid, 'expires_at' => $offer->expires_at->toIso8601String()], 201);
    }

    public function revokeOffer(Organization $organization, string $task, string $offer): JsonResponse
    {
        $t = $this->orgTask($task);
        $this->authz->authorizeMembership($this->ctx->membership(), 'applications.select', $t->branch_id);
        $this->booking->revokeOffer(Offer::where(['task_id' => $t->id, 'ulid' => $offer])->firstOrFail());

        return response()->json(['status' => 'revoked']);
    }

    /** Requester calendar: tasks between from/to (REQ-ASG-012). */
    public function calendar(Request $request, Organization $organization): JsonResponse
    {
        $request->merge(['limit' => 200]);

        return $this->index($request, $organization);
    }

    /** The task's waiting list in queue order; same audience and same masked worker view as the applicants (REQ-ASG-008). */
    public function waitlist(Organization $organization, string $task, Waitlist $waitlist): JsonResponse
    {
        $t = $this->orgTask($task);
        $this->authz->authorizeMembership($this->ctx->membership(), 'applications.select', $t->branch_id);

        return response()->json(['data' => $waitlist->forTask($t)]);
    }

    /**
     * Confirmed bookings that touch the given Baghdad days (REQ-ASG-012). Selected by overlap, so a night shift shows on
     * both of its days. Branch-scoped members see their branches only.
     */
    public function bookings(Request $request, Organization $organization): JsonResponse
    {
        $m = $this->ctx->membership();
        if (! $this->authz->membershipHasAny($m, 'tasks.view')) {
            $this->authz->authorizeMembership($m, 'tasks.view');
        }
        $data = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $from = Carbon::parse($data['from'], 'Asia/Baghdad')->utc();
        $to = Carbon::parse($data['to'], 'Asia/Baghdad')->addDay()->utc();
        if ($from->diffInDays($to) > self::CALENDAR_MAX_DAYS) {
            throw ValidationException::withMessages(['to' => [__('validation.max.numeric', ['attribute' => 'to', 'max' => self::CALENDAR_MAX_DAYS])]]);
        }
        $q = DB::table('assignments as a')->join('tasks as t', 't.id', '=', 'a.task_id')->join('worker_profiles as w', 'w.id', '=', 'a.worker_profile_id')
            ->join('task_slots as s', 's.id', '=', 'a.task_slot_id')
            ->leftJoin('retail_locations as r', 'r.id', '=', 't.retail_location_id')->leftJoin('branches as b', 'b.id', '=', 't.branch_id')
            ->where('t.organization_id', $organization->id)->whereIn('a.status', ['active', 'completed'])
            ->where('a.starts_at', '<', $to)->where('a.ends_at', '>', $from);
        $allowed = $this->authz->allowedBranchIds($m, 'tasks.view');
        if ($allowed !== null) {
            $q->whereIn('t.branch_id', $allowed);
        }
        $rows = $q->orderBy('a.starts_at')->orderBy('a.id')->limit(self::CALENDAR_MAX_ROWS + 1)->get(['a.ulid', 'a.status', 'a.starts_at', 'a.ends_at', 's.execution_status',
            't.ulid as task_id', 't.title', 't.address', 'r.name as retail_name', 'b.name as branch_name', 'w.ulid as worker_id', 'w.first_name', 'w.family_name']);

        return response()->json([
            'data' => $rows->take(self::CALENDAR_MAX_ROWS)->map(fn ($x) => [
                'id' => $x->ulid, 'status' => $x->status, 'execution_status' => $x->execution_status,
                'starts_at' => Carbon::parse($x->starts_at, 'UTC')->toIso8601String(), 'ends_at' => Carbon::parse($x->ends_at, 'UTC')->toIso8601String(),
                'task' => ['id' => $x->task_id, 'title' => $x->title, 'address' => $x->address, 'place' => json_decode($x->retail_name ?? $x->branch_name ?? 'null', true)],
                'worker' => ['id' => $x->worker_id, 'name' => $x->first_name.' '.$x->family_name],
            ]),
            'meta' => ['from' => $data['from'], 'to' => $data['to'], 'truncated' => $rows->count() > self::CALENDAR_MAX_ROWS],
        ]);
    }

    private function createRoute(int $orgId, array $stops): int
    {
        $routeId = DB::table('routes')->insertGetId(['ulid' => (string) Str::ulid(), 'organization_id' => $orgId, 'created_at' => now(), 'updated_at' => now()]);
        foreach (array_values($stops) as $i => $s) {
            $loc = DB::table('retail_locations')->where('ulid', $s['retail_location_id'])->whereNull('merged_into_id')->value('id') ?? throw DomainError::make('tasks.invalid_location', 422);
            DB::table('route_stops')->insert(['route_id' => $routeId, 'sequence' => $i + 1, 'retail_location_id' => $loc, 'planned_duration_min' => $s['planned_duration_min']]);
        }

        return $routeId;
    }
}
