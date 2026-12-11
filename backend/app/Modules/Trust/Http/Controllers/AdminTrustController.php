<?php

namespace App\Modules\Trust\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Access\Services\Authorizer;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Trust\Services\DisputeCenter;
use App\Modules\Trust\Services\RiskCenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;

/** Platform Dispute Center (admin.disputes.manage) and Risk Center (admin.risk.manage). */
class AdminTrustController extends Controller
{
    public function __construct(private Authorizer $authz, private DisputeCenter $disputes, private RiskCenter $risk) {}

    // ---- Disputes ----

    public function disputes(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.disputes.manage');
        $q = DB::table('disputes')->orderByRaw("FIELD(status, 'open', 'under_review', 'awaiting_parties', 'resolved', 'closed')")->orderBy('created_at');
        if ($request->filled('status')) {
            $request->string('status') == 'active' ? $q->whereIn('status', DisputeCenter::OPEN) : $q->where('status', $request->string('status'));
        }
        if ($request->filled('type')) {
            $q->where('type', $request->string('type'));
        }
        if ($request->boolean('mine')) {
            $q->where('assigned_to_user_id', $request->user()->id);
        }
        $counts = DB::table('disputes')->whereIn('status', DisputeCenter::OPEN)->groupBy('status')->selectRaw('status, COUNT(*) as n')->pluck('n', 'status');

        return response()->json(['data' => $q->limit(200)->get()->map(fn ($d) => $this->disputes->present($d, 'staff'))->all(), 'counts' => $counts]);
    }

    public function dispute(Request $request, string $dispute): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.disputes.manage');
        $d = $this->find($dispute);
        $officers = DB::table('platform_staff_roles as s')->join('users as u', 'u.id', '=', 's.user_id')->distinct()
            ->get(['u.id', 'u.ulid', DB::raw('COALESCE(u.full_name_ar, u.full_name_en, u.phone_e164) as name')])
            ->filter(fn ($u) => $this->authz->platformCan(User::find($u->id), 'admin.disputes.manage'))
            ->map(fn ($u) => ['id' => $u->ulid, 'name' => $u->name])->values();

        return response()->json($this->disputes->present($d, 'staff', true) + ['officers' => $officers,
            'appeal_original_decider' => $d->appeal_of_id ? DB::table('users')->where('id', DB::table('disputes')->where('id', $d->appeal_of_id)->value('decided_by'))->value('ulid') : null]);
    }

    public function assign(Request $request, string $dispute): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.disputes.manage');
        $to = $request->validate(['assignee' => ['required', 'string', 'size:26']])['assignee'];
        $uid = DB::table('users')->where('ulid', $to)->value('id') ?? throw DomainError::make('resource.not_found', 404);

        return response()->json($this->disputes->present($this->disputes->assign($this->find($dispute), $request->user(), (int) $uid), 'staff', true));
    }

    public function clarify(Request $request, string $dispute): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.disputes.manage');
        $d = $request->validate(['to' => ['required', Rule::in(['worker', 'requester', 'both'])], 'question' => ['required', 'string', 'max:2000']]);

        return response()->json($this->disputes->present($this->disputes->requestClarification($this->find($dispute), $request->user(), $d['to'], $d['question']), 'staff', true));
    }

    public function note(Request $request, string $dispute): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.disputes.manage');
        $d = $request->validate(['body' => ['required', 'string', 'max:2000'], 'internal' => ['boolean']]);
        $dispute = $this->find($dispute);
        ($d['internal'] ?? true) ? $this->disputes->internalNote($dispute, $request->user(), $d['body']) : $this->disputes->message($dispute, $request->user(), 'staff', $d['body']);

        return response()->json($this->disputes->present(DB::table('disputes')->find($dispute->id), 'staff', true), 201);
    }

    public function decide(Request $request, string $dispute): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.disputes.manage');
        $d = $request->validate(['outcome' => ['required', Rule::in(['upheld', 'partially_upheld', 'rejected'])], 'note' => ['required', 'string', 'min:5', 'max:2000'],
            'adjustment_iqd' => ['nullable', 'integer', 'between:-100000000,100000000']]);

        return response()->json($this->disputes->present($this->disputes->decide($this->find($dispute), $request->user(), $d['outcome'], $d['note'], (int) ($d['adjustment_iqd'] ?? 0)), 'staff', true));
    }

    public function enforce(Request $request, string $dispute): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.disputes.manage');
        $note = $request->validate(['note' => ['required', 'string', 'max:2000']])['note'];

        return response()->json($this->disputes->present($this->disputes->enforce($this->find($dispute), $request->user(), $note), 'staff', true));
    }

    public function close(Request $request, string $dispute): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.disputes.manage');

        return response()->json($this->disputes->present($this->disputes->close($this->find($dispute), $request->user()), 'staff', true));
    }

    // ---- Risk Center ----

    public function signals(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.risk.manage');
        $q = DB::table('risk_signals')->orderByDesc('id');
        $q->where('status', $request->input('status', 'open'));
        if ($request->filled('kind')) {
            $q->where('kind', $request->string('kind'));
        }
        if ($request->filled('severity')) {
            $q->where('severity', $request->string('severity'));
        }
        $counts = DB::table('risk_signals')->where('status', 'open')->groupBy('kind')->selectRaw('kind, COUNT(*) as n')->pluck('n', 'kind');

        return response()->json(['data' => $q->limit(200)->get()->map(fn ($s) => $this->risk->presentSignal($s))->all(), 'counts' => $counts, 'kinds' => RiskCenter::KINDS]);
    }

    public function scan(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.risk.manage');

        return response()->json(['created' => $this->risk->scan()]);
    }

    public function dismiss(Request $request, int $signal): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.risk.manage');
        $reason = $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];
        $this->risk->dismissSignal($signal, $request->user(), $reason);

        return response()->json(['status' => 'dismissed']);
    }

    public function cases(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.risk.manage');
        $q = DB::table('risk_cases')->orderByRaw("FIELD(status, 'open', 'investigating', 'confirmed', 'closed')")->orderByDesc('id');
        if ($request->filled('status')) {
            $q->where('status', $request->string('status'));
        }

        return response()->json(['data' => $q->limit(200)->get()->map(fn ($c) => $this->risk->presentCase($c))->all()]);
    }

    public function openCase(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.risk.manage');
        $d = $request->validate(['signal_ids' => ['required', 'array', 'min:1', 'max:50'], 'signal_ids.*' => ['integer'],
            'title' => ['required', 'string', 'max:200'], 'severity' => ['required', Rule::in(['low', 'medium', 'high'])]]);
        $signals = DB::table('risk_signals')->whereIn('id', $d['signal_ids'])->where('status', 'open')->get();
        if ($signals->isEmpty()) {
            throw DomainError::make('risk.invalid_state', 409);
        }
        // A case is about one person or organization; field signals point at the worker behind the booking or photo.
        $subjects = $signals->map(function ($s) {
            $w = $this->risk->workerOf($s->subject_type, (int) $s->subject_id);

            return $w ? "worker_profile:$w" : "{$s->subject_type}:{$s->subject_id}";
        })->unique();
        if ($subjects->count() !== 1) {
            throw DomainError::make('risk.mixed_subjects', 422);
        }
        [$type, $id] = explode(':', $subjects->first());

        return response()->json($this->risk->presentCase($this->risk->openCase($request->user(), $type, (int) $id, $d['title'], $d['severity'], $signals->pluck('id')->all()), true), 201);
    }

    public function showCase(Request $request, string $case): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.risk.manage');

        return response()->json($this->risk->presentCase($this->case($case), true));
    }

    public function caseAction(Request $request, string $case): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.risk.manage');
        $c = $this->case($case);
        $d = $request->validate([
            'action' => ['required', Rule::in(['assign_me', 'note', 'link', 'confirm', 'close', 'lift'])], 'note' => ['nullable', 'string', 'max:2000'],
            'outcome' => ['required_if:action,close', 'nullable', Rule::in(RiskCenter::OUTCOMES)], 'restrict_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'signal_ids' => ['required_if:action,link', 'nullable', 'array'], 'signal_ids.*' => ['integer'],
        ]);
        $note = $d['note'] ?? '';
        if (in_array($d['action'], ['note', 'confirm', 'close', 'lift'], true) && trim($note) === '') {
            throw DomainError::make('validation.failed', 422, [], ['errors' => ['note' => ['required']]]);
        }
        $after = match ($d['action']) {
            'assign_me' => $this->risk->assign($c, $request->user(), $request->user()->id),
            'note' => tap($c, fn () => $this->risk->addNote($c, $request->user(), $note)),
            'link' => tap($c, fn () => $this->risk->linkSignals($c, $d['signal_ids'])),
            'confirm' => $this->risk->confirm($c, $request->user(), $note),
            'close' => $this->risk->close($c, $request->user(), $d['outcome'], $note, $d['restrict_days'] ?? null),
            'lift' => $this->risk->liftRestriction($c, $request->user(), $note),
        };

        return response()->json($this->risk->presentCase(DB::table('risk_cases')->find($after->id), true));
    }

    // ---- Portfolio review (Passport "approved portfolio", REQ-PSP-001) ----

    public function portfolio(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.quality.review');
        $rows = DB::table('portfolio_items as p')->join('worker_profiles as w', 'w.id', '=', 'p.worker_profile_id')
            ->where('p.status', $request->input('status', 'pending'))->orderBy('p.id')->limit(100)
            ->get(['p.*', DB::raw("CONCAT(w.first_name, ' ', w.family_name) as worker")]);

        return response()->json(['data' => $rows->map(fn ($p) => ['id' => $p->ulid, 'worker' => $p->worker, 'title' => $p->title, 'description' => $p->description, 'status' => $p->status,
            'photo_url' => URL::temporarySignedRoute('portfolio.photo', now()->addMinutes(10), ['item' => $p->ulid])])->all()]);
    }

    public function decidePortfolio(Request $request, string $item): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.quality.review');
        $d = $request->validate(['approve' => ['required', 'boolean'], 'reason' => ['required_if:approve,false', 'nullable', 'string', 'max:500']]);
        $n = DB::table('portfolio_items')->where(['ulid' => $item, 'status' => 'pending'])->update([
            'status' => $d['approve'] ? 'approved' : 'rejected', 'reject_reason' => $d['approve'] ? null : $d['reason'],
            'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'updated_at' => now(),
        ]);
        if ($n !== 1) {
            throw DomainError::make('resource.not_found', 404);
        }

        return response()->json(['status' => $d['approve'] ? 'approved' : 'rejected']);
    }

    private function find(string $ulid): object
    {
        return DB::table('disputes')->where('ulid', $ulid)->first() ?? throw DomainError::make('resource.not_found', 404);
    }

    private function case(string $ulid): object
    {
        return DB::table('risk_cases')->where('ulid', $ulid)->first() ?? throw DomainError::make('resource.not_found', 404);
    }
}
