<?php

namespace App\Modules\Enterprise\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\Authorizer;
use App\Modules\Access\Support\PermissionCatalog;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Enterprise\Models\ApprovalRequest;
use App\Modules\Enterprise\Models\ApprovalWorkflow;
use App\Modules\Enterprise\Models\Delegation;
use App\Modules\Enterprise\Services\Approvals;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Unified Approval Center and workflow configuration (REQ-APR-001…005). */
class ApprovalController extends Controller
{
    public function __construct(private TenantContext $ctx, private Authorizer $authz, private Approvals $approvals, private AuditLogger $audit) {}

    /** ?box=inbox (default: what I can decide now) | mine (what I asked for) | all (approvals.configure) */
    public function index(Request $request, Organization $organization): JsonResponse
    {
        $m = $this->ctx->membership();
        $f = $request->validate(['box' => ['nullable', Rule::in(['inbox', 'mine', 'all'])], 'status' => ['nullable', 'string', 'max:20']]);
        $box = $f['box'] ?? 'inbox';
        $q = match ($box) {
            'inbox' => $this->approvals->inboxQuery($m),
            'mine' => ApprovalRequest::where(['organization_id' => $organization->id, 'requested_by_membership_id' => $m->id]),
            'all' => tap(ApprovalRequest::where('organization_id', $organization->id), fn () => $this->authz->authorizeMembership($m, 'approvals.configure')),
        };
        if (! empty($f['status']) && $box !== 'inbox') {
            $q->where('status', $f['status']);
        }
        $page = $q->orderBy('step_due_at')->orderByDesc('id')->paginate(50);

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => $this->approvals->present($r, $m))->all(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()],
            'counts' => ['inbox' => $this->approvals->inboxQuery($m)->count()],
        ]);
    }

    public function show(Organization $organization, string $approval): JsonResponse
    {
        $m = $this->ctx->membership();
        $r = $this->find($organization, $approval);
        if ((int) $r->requested_by_membership_id !== $m->id && ! in_array($m->id, array_map('intval', $r->step_approvers ?? []), true)
            && ! $this->approvals->canAct($r, $m) && ! $this->authz->membershipCan($m, 'approvals.configure')
            && ! DB::table('approval_decisions')->where(['approval_request_id' => $r->id, 'membership_id' => $m->id])->exists()) {
            throw DomainError::make('resource.not_found', 404);
        }

        return response()->json($this->approvals->present($r, $m, true));
    }

    public function decide(Request $request, Organization $organization, string $approval): JsonResponse
    {
        $d = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject', 'return'])], 'reason' => ['nullable', 'string', 'max:500']]);
        $res = $this->approvals->decide($this->find($organization, $approval), $this->ctx->membership(), $d['decision'], $d['reason'] ?? null);

        return response()->json($this->approvals->present($res['request'], $this->ctx->membership(), true) + ['task_status' => $res['task_status']]);
    }

    /** AT-42: one decision for many requests; each item succeeds or fails on its own. */
    public function bulk(Request $request, Organization $organization): JsonResponse
    {
        $d = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:100'], 'ids.*' => ['string', 'distinct'],
            'decision' => ['required', Rule::in(['approve', 'reject', 'return'])], 'reason' => ['nullable', 'string', 'max:500']]);
        $results = $this->approvals->bulk($d['ids'], $this->ctx->membership(), $d['decision'], $d['reason'] ?? null);

        return response()->json(['results' => $results, 'succeeded' => count(array_filter($results, fn ($r) => $r['ok'])), 'failed' => count(array_filter($results, fn ($r) => ! $r['ok']))]);
    }

    public function cancel(Request $request, Organization $organization, string $approval): JsonResponse
    {
        $m = $this->ctx->membership();
        $r = $this->find($organization, $approval);
        if ((int) $r->requested_by_membership_id !== $m->id) {
            $this->authz->authorizeMembership($m, 'tasks.publish', $r->branch_id);
        }
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;

        return response()->json($this->approvals->present($this->approvals->cancelRequest($r, $m, $reason), $m, true));
    }

    // ---- Workflows (approvals.configure) ----------------------------------------------------------

    public function workflows(Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'approvals.configure');

        return response()->json([
            'data' => ApprovalWorkflow::where('organization_id', $organization->id)->orderBy('priority')->orderBy('id')->get()->map(fn ($w) => $this->presentWorkflow($w)),
            'roles' => collect(PermissionCatalog::ORG_ROLES)->map(fn ($r) => ['key' => $r[0], 'name' => ['ar' => $r[1], 'en' => $r[2]]])->values(),
        ]);
    }

    public function storeWorkflow(Request $request, Organization $organization): JsonResponse
    {
        $m = $this->ctx->membership();
        $this->authz->authorizeMembership($m, 'approvals.configure');
        $d = $request->validate($this->workflowRules());

        return DB::transaction(function () use ($d, $organization, $m) {
            $w = ApprovalWorkflow::create(['organization_id' => $organization->id, 'name' => $d['name'], 'is_enabled' => $d['is_enabled'] ?? true,
                'priority' => $d['priority'] ?? 100, 'conditions' => $this->conditions($organization->id, $d['conditions'] ?? []), 'created_by_membership_id' => $m->id]);
            $this->saveSteps($w, $d['steps'], $organization->id);
            $this->audit->record('approval_workflow.created', $w, null, ['name' => $w->name, 'steps' => count($d['steps'])]);

            return response()->json($this->presentWorkflow($w->fresh()), 201);
        });
    }

    public function updateWorkflow(Request $request, Organization $organization, string $workflow): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'approvals.configure');
        $w = ApprovalWorkflow::where(['ulid' => $workflow, 'organization_id' => $organization->id])->firstOrFail();
        $d = $request->validate(collect($this->workflowRules())->map(fn ($r, $k) => str_contains($k, '.') ? $r : array_map(fn ($x) => $x === 'required' ? 'sometimes' : $x, $r))->all());

        return DB::transaction(function () use ($w, $d, $organization) {
            $before = $w->only(['name', 'is_enabled', 'priority', 'conditions']);
            if (isset($d['steps'])) {
                // Pending requests point at step numbers; changing steps under them would move the goalposts.
                if (ApprovalRequest::where(['workflow_id' => $w->id, 'status' => 'pending'])->lockForUpdate()->exists()) {
                    throw DomainError::make('approvals.workflow_in_use', 409);
                }
                DB::table('approval_steps')->where('workflow_id', $w->id)->delete();
                $this->saveSteps($w, $d['steps'], $organization->id);
            }
            $w->update(array_filter([
                'name' => $d['name'] ?? null, 'is_enabled' => $d['is_enabled'] ?? null, 'priority' => $d['priority'] ?? null,
                'conditions' => array_key_exists('conditions', $d) ? $this->conditions($organization->id, $d['conditions'] ?? []) : null,
            ], fn ($v) => $v !== null));
            $this->audit->record('approval_workflow.updated', $w, $before, $w->only(['name', 'is_enabled', 'priority', 'conditions']));

            return response()->json($this->presentWorkflow($w->fresh()));
        });
    }

    // ---- Delegation -------------------------------------------------------------------------------

    public function delegations(Organization $organization): JsonResponse
    {
        $m = $this->ctx->membership();
        $q = Delegation::where('organization_id', $organization->id)->whereNull('revoked_at')->where('ends_at', '>', now());
        if (! $this->authz->membershipCan($m, 'approvals.configure')) {
            $q->where(fn ($x) => $x->where('from_membership_id', $m->id)->orWhere('to_membership_id', $m->id));
        }

        return response()->json(['data' => $q->orderBy('starts_at')->get()->map(fn ($d) => [
            'id' => $d->ulid, 'from' => $this->approvals->memberName((int) $d->from_membership_id), 'to' => $this->approvals->memberName((int) $d->to_membership_id),
            'starts_at' => $d->starts_at->toIso8601String(), 'ends_at' => $d->ends_at->toIso8601String(),
        ])]);
    }

    public function storeDelegation(Request $request, Organization $organization): JsonResponse
    {
        $m = $this->ctx->membership();
        $d = $request->validate(['to_member_id' => ['required', 'string'], 'from_member_id' => ['nullable', 'string'],
            'starts_at' => ['required', 'date'], 'ends_at' => ['required', 'date', 'after:starts_at', 'after:now']]);
        $from = $m->id;
        if (! empty($d['from_member_id'])) {   // delegating for someone else needs approvals.configure
            $this->authz->authorizeMembership($m, 'approvals.configure');
            $from = $this->memberId($organization->id, $d['from_member_id']);
        }
        $to = $this->memberId($organization->id, $d['to_member_id']);
        if ($to === $from) {
            throw DomainError::make('approvals.delegate_self', 422);
        }
        $del = Delegation::create(['organization_id' => $organization->id, 'from_membership_id' => $from, 'to_membership_id' => $to,
            'starts_at' => $d['starts_at'], 'ends_at' => $d['ends_at']]);
        $this->audit->record('approval_delegation.created', $del, null, ['from' => $from, 'to' => $to, 'starts_at' => $d['starts_at'], 'ends_at' => $d['ends_at']]);

        return response()->json(['id' => $del->ulid], 201);
    }

    public function revokeDelegation(Organization $organization, string $delegation): JsonResponse
    {
        $m = $this->ctx->membership();
        $d = Delegation::where(['ulid' => $delegation, 'organization_id' => $organization->id])->firstOrFail();
        if ((int) $d->from_membership_id !== $m->id) {
            $this->authz->authorizeMembership($m, 'approvals.configure');
        }
        $d->update(['revoked_at' => now()]);
        $this->audit->record('approval_delegation.revoked', $d, null, null);

        return response()->json(['revoked' => true]);
    }

    // -----------------------------------------------------------------------------------------------

    private function workflowRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'is_enabled' => ['sometimes', 'boolean'],
            'priority' => ['sometimes', 'integer', 'between:1,1000'],
            'conditions' => ['nullable', 'array'],
            'conditions.min_amount_iqd' => ['nullable', 'integer', 'min:0'],
            'conditions.branch_ids' => ['nullable', 'array'], 'conditions.branch_ids.*' => ['string'],
            'conditions.campaign_only' => ['nullable', 'boolean'],
            'conditions.service_types' => ['nullable', 'array'], 'conditions.service_types.*' => ['string', 'exists:service_types,key'],
            'steps' => ['required', 'array', 'min:1', 'max:10'],
            'steps.*.mode' => ['required', Rule::in(['any', 'all'])],
            'steps.*.roles' => ['nullable', 'array'], 'steps.*.roles.*' => ['string', 'max:60'],
            'steps.*.scope' => ['nullable', Rule::in(['organization', 'branch'])],
            'steps.*.member_ids' => ['nullable', 'array'], 'steps.*.member_ids.*' => ['string'],
            'steps.*.min_amount_iqd' => ['nullable', 'integer', 'min:0'],
            'steps.*.expiry_hours' => ['nullable', 'integer', 'between:1,720'],
            'steps.*.escalate_roles' => ['nullable', 'array'], 'steps.*.escalate_roles.*' => ['string', 'max:60'],
        ];
    }

    private function saveSteps(ApprovalWorkflow $w, array $steps, int $orgId): void
    {
        foreach (array_values($steps) as $i => $s) {
            if (empty($s['roles']) && empty($s['member_ids'])) {
                throw DomainError::make('approvals.step_needs_approvers', 422, ['step' => $i + 1]);
            }
            DB::table('approval_steps')->insert([
                'workflow_id' => $w->id, 'sequence' => $i + 1, 'mode' => $s['mode'],
                'approver_rule' => json_encode(array_filter(['roles' => $s['roles'] ?? null, 'scope' => $s['scope'] ?? 'organization',
                    'membership_ids' => isset($s['member_ids']) ? array_map(fn ($u) => $this->memberId($orgId, $u), $s['member_ids']) : null])),
                'min_amount_iqd' => $s['min_amount_iqd'] ?? null, 'expiry_hours' => $s['expiry_hours'] ?? 24,
                'escalate_to_rule' => ! empty($s['escalate_roles']) ? json_encode(['roles' => $s['escalate_roles'], 'scope' => 'organization']) : null,
            ]);
        }
    }

    private function conditions(int $orgId, array $c): array
    {
        return array_filter([
            'min_amount_iqd' => $c['min_amount_iqd'] ?? null,
            'branch_ids' => ! empty($c['branch_ids']) ? DB::table('branches')->where('organization_id', $orgId)->whereIn('ulid', $c['branch_ids'])->pluck('id')->all() : null,
            'campaign_only' => ! empty($c['campaign_only']) ? true : null,
            'service_type_ids' => ! empty($c['service_types']) ? DB::table('service_types')->whereIn('key', $c['service_types'])->pluck('id')->all() : null,
        ], fn ($v) => $v !== null);
    }

    private function presentWorkflow(ApprovalWorkflow $w): array
    {
        $c = $w->conditions ?? [];

        return [
            'id' => $w->ulid, 'name' => $w->name, 'is_enabled' => (bool) $w->is_enabled, 'priority' => (int) $w->priority,
            'conditions' => [
                'min_amount_iqd' => $c['min_amount_iqd'] ?? null,
                'branch_ids' => DB::table('branches')->whereIn('id', $c['branch_ids'] ?? [])->pluck('ulid')->all(),
                'campaign_only' => (bool) ($c['campaign_only'] ?? false),
                'service_types' => DB::table('service_types')->whereIn('id', $c['service_type_ids'] ?? [])->pluck('key')->all(),
            ],
            'steps' => DB::table('approval_steps')->where('workflow_id', $w->id)->orderBy('sequence')->get()->map(function ($s) {
                $rule = json_decode($s->approver_rule, true);
                $esc = json_decode($s->escalate_to_rule ?? 'null', true);

                return ['sequence' => (int) $s->sequence, 'mode' => $s->mode, 'roles' => $rule['roles'] ?? [], 'scope' => $rule['scope'] ?? 'organization',
                    'member_ids' => DB::table('organization_memberships')->whereIn('id', $rule['membership_ids'] ?? [])->pluck('ulid')->all(),
                    'min_amount_iqd' => $s->min_amount_iqd !== null ? (int) $s->min_amount_iqd : null, 'expiry_hours' => (int) $s->expiry_hours,
                    'escalate_roles' => $esc['roles'] ?? []];
            })->all(),
            'pending' => ApprovalRequest::where(['workflow_id' => $w->id, 'status' => 'pending'])->count(),
        ];
    }

    private function memberId(int $orgId, string $ulid): int
    {
        return (int) (DB::table('organization_memberships')->where(['ulid' => $ulid, 'organization_id' => $orgId, 'status' => 'active'])->value('id')
            ?? throw DomainError::make('approvals.invalid_member', 422));
    }

    private function find(Organization $organization, string $ulid): ApprovalRequest
    {
        return ApprovalRequest::where(['ulid' => $ulid, 'organization_id' => $organization->id])->first() ?? throw DomainError::make('resource.not_found', 404);
    }
}
