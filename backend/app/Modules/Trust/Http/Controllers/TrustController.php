<?php

namespace App\Modules\Trust\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\Authorizer;
use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Marketplace\Models\Task;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Support\TenantContext;
use App\Modules\Trust\Services\DisputeCenter;
use App\Modules\Trust\Services\Ratings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Ratings and disputes for the two parties of a booking: the worker (ctx worker) and the organization (ctx organization). */
class TrustController extends Controller
{
    public function __construct(private TenantContext $ctx, private Authorizer $authz, private Ratings $ratings, private DisputeCenter $disputes) {}

    // ---- Ratings (REQ-RAT-001, AT-43) ----

    public function workerRating(Request $request, string $assignment): JsonResponse
    {
        $ctx = $this->ratingContext($this->mine($request, $assignment)->id);

        return response()->json($this->ratings->forAssignment($ctx, 'worker'));
    }

    public function workerRate(Request $request, string $assignment): JsonResponse
    {
        $ctx = $this->ratingContext($this->mine($request, $assignment)->id);
        $d = $this->rateRules($request);
        $this->ratings->submit($ctx, 'worker', $request->user()->id, $d['scores'], $d['comment'] ?? null);

        return response()->json($this->ratings->forAssignment($ctx, 'worker'), 201);
    }

    public function orgRating(Organization $organization, string $task, string $assignment): JsonResponse
    {
        [, $a] = $this->orgAssignment($task, $assignment, 'tasks.view');

        return response()->json($this->ratings->forAssignment($this->ratingContext($a->id), 'requester'));
    }

    public function orgRate(Request $request, Organization $organization, string $task, string $assignment): JsonResponse
    {
        [, $a] = $this->orgAssignment($task, $assignment, 'ratings.submit');
        $ctx = $this->ratingContext($a->id);
        $d = $this->rateRules($request);
        $this->ratings->submit($ctx, 'requester', $request->user()->id, $d['scores'], $d['comment'] ?? null);

        return response()->json($this->ratings->forAssignment($ctx, 'requester'), 201);
    }

    public function myRatings(Request $request): JsonResponse
    {
        $w = $this->worker($request);
        $rows = DB::table('ratings')->where(['worker_profile_id' => $w->id, 'rater_type' => 'requester'])->whereNotNull('revealed_at')->orderByDesc('id')->limit(100)->get();

        return response()->json([
            'average' => $w->rating_avg !== null ? (float) $w->rating_avg : null, 'count' => (int) $w->rating_count,
            'criteria' => $this->ratings->breakdown('requester', 'worker_profile_id', $w->id),
            'data' => $rows->map(fn ($r) => $this->ratings->present($r, 'worker') + [
                'assignment_id' => DB::table('assignments')->where('id', $r->assignment_id)->value('ulid'),
                'task' => DB::table('tasks')->where('id', DB::table('assignments')->where('id', $r->assignment_id)->value('task_id'))->value('title'),
            ])->all(),
        ]);
    }

    public function orgRatings(Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.view');
        $org = DB::table('organizations')->find($organization->id);

        return response()->json(['average' => $org->rating_avg !== null ? (float) $org->rating_avg : null, 'count' => (int) $org->rating_count,
            'criteria' => $this->ratings->breakdown('worker', 'organization_id', $organization->id)]);
    }

    // ---- Disputes, worker side ----

    public function myDisputes(Request $request): JsonResponse
    {
        $w = $this->worker($request);
        $rows = DB::table('disputes')->where('worker_profile_id', $w->id)->orderByDesc('id')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn ($d) => $this->disputes->present($d, 'worker'))->all()]);
    }

    public function workerOpen(Request $request): JsonResponse
    {
        $w = $this->worker($request);
        $d = $this->openRules($request);
        $subject = $this->subject($d, workerId: $w->id);

        return response()->json($this->disputes->present($this->disputes->open($request->user(), 'worker', $d['type'], $subject, $d['reason'], $d['claim_amount_iqd'] ?? null), 'worker', true), 201);
    }

    public function workerShow(Request $request, string $dispute): JsonResponse
    {
        return response()->json($this->disputes->present($this->partyDispute($request, $dispute, 'worker'), 'worker', true));
    }

    public function workerMessage(Request $request, string $dispute): JsonResponse
    {
        $d = $this->partyDispute($request, $dispute, 'worker');
        [$body, $file] = $this->messageRules($request);
        $this->disputes->message($d, $request->user(), 'worker', $body, $file);

        return response()->json($this->disputes->present(DB::table('disputes')->find($d->id), 'worker', true), 201);
    }

    public function workerAppeal(Request $request, string $dispute): JsonResponse
    {
        $d = $this->partyDispute($request, $dispute, 'worker');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']])['reason'];

        return response()->json($this->disputes->present($this->disputes->appeal($d, $request->user(), 'worker', $reason), 'worker', true), 201);
    }

    // ---- Disputes, organization side ----

    public function orgDisputes(Request $request, Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'disputes.manage');
        $q = DB::table('disputes')->where('organization_id', $organization->id)->orderByDesc('id');
        if ($request->filled('status')) {
            $request->string('status') == 'open' ? $q->whereIn('status', DisputeCenter::OPEN) : $q->where('status', $request->string('status'));
        }

        return response()->json(['data' => $q->limit(200)->get()->map(fn ($d) => $this->disputes->present($d, 'requester'))->all()]);
    }

    public function orgOpen(Request $request, Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'disputes.manage');
        $d = $this->openRules($request);
        if ($d['type'] === 'payment') {
            throw DomainError::make('dispute.payment_worker_only', 422);
        }
        $subject = $this->subject($d, orgId: $organization->id);

        return response()->json($this->disputes->present($this->disputes->open($request->user(), 'requester', $d['type'], $subject, $d['reason'], $d['claim_amount_iqd'] ?? null), 'requester', true), 201);
    }

    public function orgShow(Request $request, Organization $organization, string $dispute): JsonResponse
    {
        return response()->json($this->disputes->present($this->orgDispute($organization, $dispute), 'requester', true));
    }

    public function orgMessage(Request $request, Organization $organization, string $dispute): JsonResponse
    {
        $d = $this->orgDispute($organization, $dispute);
        [$body, $file] = $this->messageRules($request);
        $this->disputes->message($d, $request->user(), 'requester', $body, $file);

        return response()->json($this->disputes->present(DB::table('disputes')->find($d->id), 'requester', true), 201);
    }

    public function orgAppeal(Request $request, Organization $organization, string $dispute): JsonResponse
    {
        $d = $this->orgDispute($organization, $dispute);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']])['reason'];

        return response()->json($this->disputes->present($this->disputes->appeal($d, $request->user(), 'requester', $reason), 'requester', true), 201);
    }

    /** Private evidence behind a short signature (the signature is the grant, like task evidence). */
    public function file(string $event)
    {
        $e = DB::table('dispute_events')->where('ulid', $event)->whereNotNull('file_path')->first() ?? abort(404);

        return Storage::disk('local')->response($e->file_path, null, ['Content-Type' => $e->file_mime, 'Cache-Control' => 'private, max-age=300', 'X-Content-Type-Options' => 'nosniff']);
    }

    // ---- helpers ----

    private function rateRules(Request $request): array
    {
        return $request->validate(['scores' => ['required', 'array'], 'scores.*' => ['integer', 'between:1,5'], 'comment' => ['nullable', 'string', 'max:1000']]);
    }

    private function openRules(Request $request): array
    {
        return $request->validate([
            'type' => ['required', Rule::in(DisputeCenter::TYPES)], 'assignment_id' => ['required_unless:type,payment', 'nullable', 'string', 'size:26'],
            'rating_id' => ['required_if:type,rating_appeal', 'nullable', 'string', 'size:26'], 'receivable_id' => ['required_if:type,payment', 'nullable', 'string', 'size:26'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'], 'claim_amount_iqd' => ['nullable', 'integer', 'min:1', 'max:100000000'],
        ]);
    }

    /** @return array{0: string, 1: ?UploadedFile} */
    private function messageRules(Request $request): array
    {
        $d = $request->validate(['body' => ['required_without:file', 'nullable', 'string', 'max:2000'],
            'file' => ['nullable', 'file', 'max:10240', 'mimetypes:image/jpeg,image/png,image/webp,application/pdf']]);

        return [$d['body'] ?? '', $request->file('file')];
    }

    private function subject(array $d, ?int $workerId = null, ?int $orgId = null): array
    {
        if ($d['type'] === 'payment') {
            $r = DB::table('worker_receivables')->where(['ulid' => $d['receivable_id'], 'worker_profile_id' => $workerId])->first() ?? throw DomainError::make('resource.not_found', 404);

            return ['receivable_id' => $r->id];
        }
        $q = DB::table('assignments as a')->join('tasks as t', 't.id', '=', 'a.task_id')->where('a.ulid', $d['assignment_id']);
        $workerId ? $q->where('a.worker_profile_id', $workerId) : $q->where('t.organization_id', $orgId);
        $a = $q->first(['a.id', 't.branch_id']) ?? throw DomainError::make('resource.not_found', 404);
        if ($orgId) {
            $this->authz->authorizeMembership($this->ctx->membership(), 'disputes.manage', $a->branch_id);
        }
        $out = ['assignment_id' => $a->id];
        if (! empty($d['rating_id'])) {
            $out['rating_id'] = (int) DB::table('ratings')->where('ulid', $d['rating_id'])->value('id');
        }

        return $out;
    }

    private function partyDispute(Request $request, string $ulid, string $side): object
    {
        $d = DB::table('disputes')->where('ulid', $ulid)->first();
        if (! $d || $this->disputes->sideOf($d, $request->user()) !== $side) {
            throw DomainError::make('resource.not_found', 404);
        }

        return $d;
    }

    private function orgDispute(Organization $org, string $ulid): object
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'disputes.manage');

        return DB::table('disputes')->where(['ulid' => $ulid, 'organization_id' => $org->id])->first() ?? throw DomainError::make('resource.not_found', 404);
    }

    private function ratingContext(int $assignmentId): object
    {
        return $this->ratings->context($assignmentId) ?? throw DomainError::make('rating.not_ready', 409);
    }

    private function worker(Request $request): object
    {
        $w = $request->user()->workerProfile ?? throw DomainError::make('worker.profile_required', 403);

        return DB::table('worker_profiles')->find($w->id);
    }

    private function mine(Request $request, string $ulid): Assignment
    {
        $w = $request->user()->workerProfile ?? throw DomainError::make('worker.profile_required', 403);

        return Assignment::where(['ulid' => $ulid, 'worker_profile_id' => $w->id])->first() ?? throw DomainError::make('resource.not_found', 404);
    }

    private function orgAssignment(string $task, string $assignment, string $permission): array
    {
        $t = Task::where('ulid', $task)->first() ?? throw DomainError::make('resource.not_found', 404);
        $this->authz->authorizeMembership($this->ctx->membership(), $permission, $t->branch_id);
        $a = Assignment::where(['ulid' => $assignment, 'task_id' => $t->id])->first() ?? throw DomainError::make('resource.not_found', 404);

        return [$t, $a];
    }
}
