<?php

namespace App\Modules\Enterprise\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Enterprise\Models\ApprovalRequest;
use App\Modules\Enterprise\Models\ApprovalWorkflow;
use App\Modules\Enterprise\Models\Delegation;
use App\Modules\Marketplace\Models\Task;
use App\Modules\Marketplace\Services\Tasks;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\OrganizationMembership;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Internal approval engine (REQ-APR-001…005, WF-03, WF-13, AT-41, AT-42).
 *
 * A workflow (enabled per organization, REQ-APR-003) matches a task by amount, branch, campaign and service type.
 * Its steps run in sequence; a step is "any" (one approver is enough) or "all" (parallel: every approver resolved
 * when the step starts must approve). Steps with a minimum amount are skipped for smaller tasks. Approvers come from
 * a role (organization-wide or holders covering the task's branch) or an explicit list. The requester is never an
 * approver of their own request (REQ-APR-004), not even through a delegation. A step past its deadline is escalated
 * once (escalation approvers are added and the clock restarts); past the second deadline the request expires.
 * A task needing approval stays `internal_approval_pending` and publishes only when the last step approves (REQ-APR-005).
 * Reject ends the task (posting `rejected`); return sends it back to draft for correction and resubmission. Both need a reason.
 */
class Approvals
{
    public const ESCALATION_ROLES = ['company_owner', 'company_admin'];

    public function __construct(private readonly AuditLogger $audit, private readonly Notifier $notifier) {}

    public function workflowFor(Task $task): ?ApprovalWorkflow
    {
        $amount = $this->amount($task);
        foreach (ApprovalWorkflow::where(['organization_id' => $task->organization_id, 'subject_type' => 'task', 'is_enabled' => true])->orderBy('priority')->orderBy('id')->get() as $w) {
            $c = $w->conditions ?? [];
            if (isset($c['min_amount_iqd']) && $amount < (int) $c['min_amount_iqd']) {
                continue;
            }
            if (! empty($c['branch_ids']) && ! in_array((int) $task->branch_id, array_map('intval', $c['branch_ids']), true)) {
                continue;
            }
            if (! empty($c['campaign_only']) && ! $task->campaign_id) {
                continue;
            }
            if (! empty($c['service_type_ids']) && ! in_array((int) $task->service_type_id, array_map('intval', $c['service_type_ids']), true)) {
                continue;
            }

            return $w;
        }

        return null;
    }

    /** Called by Tasks::publish inside its transaction (task row locked). Returns null when no approval is needed. */
    public function submit(Task $task, OrganizationMembership $by): ?ApprovalRequest
    {
        $w = $this->workflowFor($task);
        if (! $w) {
            return null;
        }
        $amount = $this->amount($task);
        if (! DB::table('approval_steps')->where('workflow_id', $w->id)->where(fn ($q) => $q->whereNull('min_amount_iqd')->orWhere('min_amount_iqd', '<=', $amount))->exists()) {
            return null;   // every step is above this task's amount
        }
        try {
            $req = ApprovalRequest::create([
                'organization_id' => $task->organization_id, 'subject_type' => 'task', 'subject_id' => $task->id, 'subject_version' => (int) $task->lock_version,
                'workflow_id' => $w->id, 'status' => 'pending', 'amount_iqd' => $amount, 'branch_id' => $task->branch_id, 'requested_by_membership_id' => $by->id,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw DomainError::make('approvals.already_pending', 409);
        }
        $this->startStep($req, 1);
        $this->audit->record('approval.requested', $req, null, ['task' => $task->ulid, 'workflow' => $w->name, 'amount_iqd' => $amount]);

        return $req->fresh();
    }

    /**
     * @param  string  $decision  approve | reject | return
     * @return array{request: ApprovalRequest, task_status: string}
     */
    public function decide(ApprovalRequest $r, OrganizationMembership $by, string $decision, ?string $reason): array
    {
        if ($decision !== 'approve' && blank($reason)) {
            throw DomainError::make('approvals.reason_required', 422);
        }

        return DB::transaction(function () use ($r, $by, $decision, $reason) {
            $task = Task::withoutGlobalScope('tenant')->whereKey($r->subject_id)->lockForUpdate()->firstOrFail();
            $req = ApprovalRequest::whereKey($r->id)->lockForUpdate()->firstOrFail();
            if ($req->status !== 'pending') {
                throw DomainError::make('approvals.not_pending', 409, [], ['status' => $req->status]);
            }
            $onBehalf = $this->actingFor($req, $by);
            $step = $req->current_step;
            try {
                DB::table('approval_decisions')->insert([
                    'approval_request_id' => $req->id, 'step_sequence' => $step, 'membership_id' => $by->id,
                    'on_behalf_of_membership_id' => $onBehalf, 'decision' => $decision, 'reason' => $reason, 'created_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw DomainError::make('approvals.already_decided', 409);
            }
            $this->audit->record("approval.$decision", $req, ['status' => 'pending', 'step' => $step], ['by' => $by->id, 'on_behalf_of' => $onBehalf, 'reason' => $reason]);

            if ($decision !== 'approve') {
                $this->close($req, $task, $decision === 'reject' ? 'rejected' : 'returned', $reason);

                return ['request' => $req->fresh(), 'task_status' => $decision === 'reject' ? 'rejected' : 'draft'];
            }
            $mode = DB::table('approval_steps')->where(['workflow_id' => $req->workflow_id, 'sequence' => $step])->value('mode');
            if ($mode === 'all') {
                $voted = DB::table('approval_decisions')->where(['approval_request_id' => $req->id, 'step_sequence' => $step, 'decision' => 'approve'])
                    ->selectRaw('COALESCE(on_behalf_of_membership_id, membership_id) AS m')->pluck('m')->map(fn ($v) => (int) $v)->all();
                if (array_diff(array_map('intval', $req->step_approvers ?? []), $voted)) {
                    $req->increment('lock_version');

                    return ['request' => $req->fresh(), 'task_status' => $task->posting_status];
                }
            }
            if ($this->startStep($req, $step + 1)) {
                return ['request' => $req->fresh(), 'task_status' => $task->posting_status];
            }
            // Last step approved: publish now (REQ-APR-005). Credit, budget and start-time checks run again; if one fails
            // the whole decision rolls back and the approver sees why.
            $req->update(['status' => 'approved', 'decided_at' => now(), 'current_step' => null, 'step_approvers' => null, 'step_due_at' => null, 'lock_version' => $req->lock_version + 1]);
            app(Tasks::class)->publish($task, null, approved: true);
            $this->notifyRequester($req, 'approval.approved', $task);

            return ['request' => $req->fresh(), 'task_status' => 'published'];
        }, 3);
    }

    /** @return array<int, array{id:string, ok:bool, error?:string, task_status?:string}> (AT-42) */
    public function bulk(array $ulids, OrganizationMembership $by, string $decision, ?string $reason): array
    {
        $out = [];
        foreach ($ulids as $ulid) {
            $req = ApprovalRequest::where(['ulid' => $ulid, 'organization_id' => $by->organization_id])->first();
            if (! $req) {
                $out[] = ['id' => $ulid, 'ok' => false, 'error' => 'not_found'];

                continue;
            }
            try {
                $res = $this->decide($req, $by, $decision, $reason);
                $out[] = ['id' => $ulid, 'ok' => true, 'status' => $res['request']->status, 'task_status' => $res['task_status']];
            } catch (DomainError $e) {
                $out[] = ['id' => $ulid, 'ok' => false, 'error' => $e->errorCode, 'message' => $e->getMessage()];
            }
        }

        return $out;
    }

    public function cancelRequest(ApprovalRequest $r, OrganizationMembership $by, ?string $reason): ApprovalRequest
    {
        return DB::transaction(function () use ($r, $by, $reason) {
            $task = Task::withoutGlobalScope('tenant')->whereKey($r->subject_id)->lockForUpdate()->firstOrFail();
            $req = ApprovalRequest::whereKey($r->id)->lockForUpdate()->firstOrFail();
            if ($req->status !== 'pending') {
                throw DomainError::make('approvals.not_pending', 409);
            }
            DB::table('approval_decisions')->insert(['approval_request_id' => $req->id, 'step_sequence' => $req->current_step, 'membership_id' => $by->id, 'decision' => 'withdrawn', 'reason' => $reason, 'created_at' => now()]);
            $this->close($req, $task, 'withdrawn', $reason, notify: false);

            return $req->fresh();
        });
    }

    /** Hourly: escalate overdue steps once, then expire; expire requests whose task can no longer start in time. */
    public function sweep(): array
    {
        $n = ['escalated' => 0, 'expired' => 0];
        $due = ApprovalRequest::where('status', 'pending')->where('step_due_at', '<', now())->pluck('id');
        $late = ApprovalRequest::where('approval_requests.status', 'pending')->join('tasks as t', 't.id', '=', 'approval_requests.subject_id')
            ->where('approval_requests.subject_type', 'task')->where('t.starts_at', '<', now())->pluck('approval_requests.id');
        foreach ($due->merge($late)->unique() as $id) {
            DB::transaction(function () use ($id, $late, &$n) {
                $req = ApprovalRequest::whereKey($id)->first();
                $task = Task::withoutGlobalScope('tenant')->whereKey($req->subject_id)->lockForUpdate()->first();
                $req = ApprovalRequest::whereKey($id)->lockForUpdate()->first();
                if ($req->status !== 'pending') {
                    return;
                }
                if (! $late->contains($id) && ! $req->escalated_at) {
                    $this->escalate($req);
                    $n['escalated']++;

                    return;
                }
                DB::table('approval_decisions')->insert(['approval_request_id' => $req->id, 'step_sequence' => $req->current_step, 'decision' => 'expired', 'created_at' => now()]);
                $this->close($req, $task, 'expired', null);
                $n['expired']++;
            });
        }

        return $n;
    }

    /** Pending requests this membership can act on now, directly or through an active delegation. */
    public function inboxQuery(OrganizationMembership $m)
    {
        $for = array_merge([$m->id], $this->delegatorsOf($m));

        return ApprovalRequest::where(['organization_id' => $m->organization_id, 'status' => 'pending'])
            ->where('requested_by_membership_id', '!=', $m->id)
            ->where(function ($q) use ($for) {
                foreach ($for as $id) {
                    $q->orWhereJsonContains('step_approvers', $id);
                }
            })
            ->whereNotExists(fn ($q) => $q->from('approval_decisions as d')->whereColumn('d.approval_request_id', 'approval_requests.id')
                ->whereColumn('d.step_sequence', 'approval_requests.current_step')->where('d.decision', 'approve')->where('d.membership_id', $m->id));
    }

    public function canAct(ApprovalRequest $r, OrganizationMembership $m): bool
    {
        try {
            $this->actingFor($r, $m);

            return $r->status === 'pending';
        } catch (DomainError) {
            return false;
        }
    }

    public function present(ApprovalRequest $r, ?OrganizationMembership $viewer = null, bool $detail = false): array
    {
        $task = DB::table('tasks')->where('id', $r->subject_id)->first(['ulid', 'title', 'starts_at', 'ends_at', 'required_workers', 'pay_per_worker_iqd', 'posting_status', 'branch_id', 'campaign_id']);
        $w = DB::table('approval_workflows')->where('id', $r->workflow_id)->first(['name']);
        $steps = DB::table('approval_steps')->where('workflow_id', $r->workflow_id)->orderBy('sequence')->get();
        $out = [
            'id' => $r->ulid, 'status' => $r->status, 'amount_iqd' => (int) $r->amount_iqd, 'workflow' => $w?->name,
            'current_step' => $r->current_step, 'steps_total' => $steps->count(), 'step_due_at' => $r->step_due_at?->toIso8601String(),
            'escalated' => (bool) $r->escalated_at, 'reason' => $r->reason, 'created_at' => $r->created_at?->toIso8601String(), 'decided_at' => $r->decided_at?->toIso8601String(),
            'requested_by' => $this->memberName((int) $r->requested_by_membership_id),
            'task' => $task ? ['id' => $task->ulid, 'title' => $task->title, 'starts_at' => Carbon::parse($task->starts_at, 'UTC')->toIso8601String(),
                'ends_at' => Carbon::parse($task->ends_at, 'UTC')->toIso8601String(), 'required_workers' => (int) $task->required_workers,
                'pay_per_worker_iqd' => (int) $task->pay_per_worker_iqd, 'posting_status' => $task->posting_status,
                'campaign' => $task->campaign_id ? DB::table('campaigns')->where('id', $task->campaign_id)->value('name') : null] : null,
            'can_decide' => $viewer ? $this->canAct($r, $viewer) : false,
        ];
        if ($detail) {
            $out['steps'] = $steps->map(fn ($s) => ['sequence' => (int) $s->sequence, 'mode' => $s->mode, 'min_amount_iqd' => $s->min_amount_iqd !== null ? (int) $s->min_amount_iqd : null,
                'expiry_hours' => (int) $s->expiry_hours, 'skipped' => $s->min_amount_iqd !== null && (int) $r->amount_iqd < (int) $s->min_amount_iqd])->all();
            $out['approvers'] = array_map(fn ($id) => $this->memberName((int) $id), $r->step_approvers ?? []);
            $out['decisions'] = DB::table('approval_decisions')->where('approval_request_id', $r->id)->orderBy('id')->get()
                ->map(fn ($d) => ['step' => $d->step_sequence !== null ? (int) $d->step_sequence : null, 'decision' => $d->decision, 'reason' => $d->reason,
                    'by' => $d->membership_id ? $this->memberName((int) $d->membership_id) : null,
                    'on_behalf_of' => $d->on_behalf_of_membership_id ? $this->memberName((int) $d->on_behalf_of_membership_id) : null,
                    'at' => Carbon::parse($d->created_at)->toIso8601String()])->all();
        }

        return $out;
    }

    public function memberName(int $membershipId): array
    {
        $m = DB::table('organization_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.id', $membershipId)
            ->first(['m.ulid', DB::raw('COALESCE(u.full_name_ar, u.full_name_en) AS name'), 'm.title']);

        return ['id' => $m?->ulid, 'name' => $m?->name, 'title' => $m?->title];
    }

    // ---------------------------------------------------------------------------------------------

    private function amount(Task $task): int
    {
        return (int) $task->pay_per_worker_iqd * (int) $task->required_workers;
    }

    /** Moves to the first applicable step at or after $from. Returns false when no step is left. */
    private function startStep(ApprovalRequest $req, int $from): bool
    {
        $step = DB::table('approval_steps')->where('workflow_id', $req->workflow_id)->where('sequence', '>=', $from)
            ->where(fn ($q) => $q->whereNull('min_amount_iqd')->orWhere('min_amount_iqd', '<=', $req->amount_iqd))->orderBy('sequence')->first();
        if (! $step) {
            return false;
        }
        $approvers = $this->resolve(json_decode($step->approver_rule, true), $req);
        if (! $approvers) {   // nobody but the requester holds the role: fall back to the escalation approvers, then owners/admins
            $approvers = $this->resolve(json_decode($step->escalate_to_rule ?? 'null', true) ?? ['roles' => self::ESCALATION_ROLES, 'scope' => 'organization'], $req)
                ?: $this->resolve(['roles' => self::ESCALATION_ROLES, 'scope' => 'organization'], $req);
        }
        if (! $approvers) {
            throw DomainError::make('approvals.no_approver', 422);
        }
        $req->update(['current_step' => $step->sequence, 'step_approvers' => $approvers, 'step_due_at' => now()->addHours((int) $step->expiry_hours),
            'escalated_at' => null, 'lock_version' => $req->lock_version + 1]);
        $this->notifyApprovers($req->fresh(), $approvers);

        return true;
    }

    private function escalate(ApprovalRequest $req): void
    {
        $step = DB::table('approval_steps')->where(['workflow_id' => $req->workflow_id, 'sequence' => $req->current_step])->first();
        $rule = json_decode($step->escalate_to_rule ?? 'null', true) ?? ['roles' => self::ESCALATION_ROLES, 'scope' => 'organization'];
        $extra = array_values(array_diff($this->resolve($rule, $req), $req->step_approvers ?? []));
        // In an "all" step the original approvers still have to vote; escalation adds people who can also act.
        $req->update(['step_approvers' => array_values(array_unique(array_merge($req->step_approvers ?? [], $extra))),
            'escalated_at' => now(), 'step_due_at' => now()->addHours((int) $step->expiry_hours), 'lock_version' => $req->lock_version + 1]);
        DB::table('approval_decisions')->insert(['approval_request_id' => $req->id, 'step_sequence' => $req->current_step, 'decision' => 'escalated', 'created_at' => now()]);
        $this->audit->record('approval.escalated', $req, null, ['step' => $req->current_step, 'added' => $extra]);
        $this->notifyApprovers($req->fresh(), $extra ?: ($req->step_approvers ?? []));
    }

    /** @return int[] active membership ids, requester excluded */
    private function resolve(?array $rule, ApprovalRequest $req): array
    {
        if (! $rule) {
            return [];
        }
        $ids = [];
        if (! empty($rule['membership_ids'])) {
            $ids = DB::table('organization_memberships')->where(['organization_id' => $req->organization_id, 'status' => 'active'])
                ->whereIn('id', $rule['membership_ids'])->pluck('id')->all();
        }
        $roles = $rule['roles'] ?? (isset($rule['role']) ? [$rule['role']] : []);
        if ($roles) {
            $branchId = $req->branch_id;
            $regionId = $branchId ? DB::table('branches')->where('id', $branchId)->value('region_id') : null;
            $ids = array_merge($ids, DB::table('membership_roles as mr')->join('roles as r', 'r.id', '=', 'mr.role_id')
                ->join('organization_memberships as m', 'm.id', '=', 'mr.membership_id')
                ->where(['m.organization_id' => $req->organization_id, 'm.status' => 'active'])->whereNull('mr.revoked_at')->whereIn('r.key', $roles)
                ->where(function ($q) use ($rule, $branchId, $regionId) {
                    $q->where('mr.scope_type', 'organization');
                    if (($rule['scope'] ?? 'organization') === 'branch' && $branchId) {
                        $q->orWhere(fn ($x) => $x->where(['mr.scope_type' => 'branch', 'mr.scope_id' => $branchId]));
                        if ($regionId) {
                            $q->orWhere(fn ($x) => $x->where(['mr.scope_type' => 'region', 'mr.scope_id' => $regionId]));
                        }
                    }
                })->pluck('m.id')->all());
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return array_values(array_diff($ids, [(int) $req->requested_by_membership_id]));   // REQ-APR-004
    }

    /** Returns the membership acted for (null = self) or throws. */
    private function actingFor(ApprovalRequest $req, OrganizationMembership $m): ?int
    {
        if ((int) $req->requested_by_membership_id === $m->id) {
            throw DomainError::make('approvals.self_approval', 403);
        }
        $approvers = array_map('intval', $req->step_approvers ?? []);
        if (in_array($m->id, $approvers, true)) {
            return null;
        }
        foreach ($this->delegatorsOf($m) as $from) {
            if (in_array($from, $approvers, true) && $from !== (int) $req->requested_by_membership_id) {
                return $from;
            }
        }
        throw DomainError::make('approvals.not_approver', 403);
    }

    /** @return int[] memberships that delegated their approvals to $m right now */
    private function delegatorsOf(OrganizationMembership $m): array
    {
        return Delegation::where(['to_membership_id' => $m->id, 'organization_id' => $m->organization_id])->whereNull('revoked_at')
            ->where('starts_at', '<=', now())->where('ends_at', '>', now())->pluck('from_membership_id')->map(fn ($v) => (int) $v)->all();
    }

    private function close(ApprovalRequest $req, Task $task, string $status, ?string $reason, bool $notify = true): void
    {
        $req->update(['status' => $status, 'reason' => $reason, 'decided_at' => now(), 'step_due_at' => null, 'lock_version' => $req->lock_version + 1]);
        if ($task->posting_status === 'internal_approval_pending') {
            // TASK_LIFECYCLE §2: rejected is terminal; returned, withdrawn and expired go back to draft for correction.
            $to = $status === 'rejected' ? 'rejected' : 'draft';
            DB::table('tasks')->where('id', $task->id)->update(['posting_status' => $to, 'updated_at' => now()]);
            $this->audit->record('task.approval_'.$status, $task, ['posting_status' => 'internal_approval_pending'], ['posting_status' => $to, 'reason' => $reason]);
        }
        if ($notify) {
            $this->notifyRequester($req, 'approval.'.$status, $task, $reason);
        }
    }

    private function notifyApprovers(ApprovalRequest $req, array $membershipIds): void
    {
        $title = DB::table('tasks')->where('id', $req->subject_id)->value('title');
        foreach (DB::table('organization_memberships')->whereIn('id', $membershipIds)->pluck('user_id') as $userId) {
            $this->notifier->notify((int) $userId, 'approvals', 'approval.requested', ['request_id' => $req->ulid, 'title' => $title],
                "approval:{$req->ulid}:{$req->current_step}:".($req->escalated_at ? 'e' : 'n'));
        }
    }

    private function notifyRequester(ApprovalRequest $req, string $type, Task $task, ?string $reason = null): void
    {
        $userId = DB::table('organization_memberships')->where('id', $req->requested_by_membership_id)->value('user_id');
        if ($userId) {
            $this->notifier->notify((int) $userId, 'approvals', $type, ['request_id' => $req->ulid, 'task_id' => $task->ulid, 'title' => $task->title, 'reason' => $reason], "$type:{$req->ulid}");
        }
    }
}
