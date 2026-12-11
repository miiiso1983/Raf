<?php

namespace Tests\Feature\Phase5;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** REQ-APR-001…005, AT-41 (multi-level), AT-42 (bulk), WF-03/WF-13. */
class ApprovalsTest extends TestCase
{
    use EnterpriseHelpers, RefreshDatabase;

    /** Two sequential steps: operations manager (any), then finance (all) above 100,000 IQD. */
    private function twoStepWorkflow(string $org, string $owner): void
    {
        $this->api($owner, $org, 'POST', '/approval-workflows', [
            'name' => 'Big tasks', 'conditions' => ['min_amount_iqd' => 40000],
            'steps' => [
                ['mode' => 'any', 'roles' => ['operations_manager'], 'expiry_hours' => 4],
                ['mode' => 'all', 'roles' => ['accountant'], 'min_amount_iqd' => 100000, 'expiry_hours' => 4],
            ],
        ])->assertCreated()->assertJsonPath('steps.1.mode', 'all');
    }

    public function test_multi_level_approval_publishes_only_after_the_last_step(): void
    {
        [$org, $owner] = $this->verifiedOrg();
        [$ops] = $this->member($org, 'operations_manager');
        [$acc1] = $this->member($org, 'accountant');
        [$acc2] = $this->member($org, 'accountant');
        [$requester] = $this->member($org, 'regional_manager');
        $this->twoStepWorkflow($org, $owner);

        // Below the workflow threshold: publishes directly.
        $small = $this->draft($org, $requester, ['pay_per_worker_iqd' => 20000]);
        $this->api($requester, $org, 'POST', "/tasks/$small/publish")->assertOk()->assertJsonPath('posting_status', 'published')->assertJsonPath('approval', null);

        // 4 × 30,000 = 120,000: both steps apply (REQ-APR-005).
        $task = $this->draft($org, $requester, ['pay_per_worker_iqd' => 30000, 'required_workers' => 4]);
        $res = $this->api($requester, $org, 'POST', "/tasks/$task/publish")->assertOk()
            ->assertJsonPath('posting_status', 'internal_approval_pending')->assertJsonPath('approval.current_step', 1);
        $req = $res->json('approval.id');
        // Not visible on the marketplace and not editable while pending.
        [$w] = $this->verifiedWorker();
        $this->as($w, 'worker')->getJson("/api/v1/tasks/$task")->assertNotFound();
        $this->api($requester, $org, 'PATCH', "/tasks/$task", ['title' => 'changed'])->assertStatus(409);

        // The requester cannot approve; an accountant cannot act on step 1.
        $this->api($requester, $org, 'POST', "/approvals/$req/decision", ['decision' => 'approve'])->assertStatus(403)->assertJsonPath('code', 'approvals.self_approval');
        $this->api($acc1, $org, 'POST', "/approvals/$req/decision", ['decision' => 'approve'])->assertStatus(403)->assertJsonPath('code', 'approvals.not_approver');
        $this->api($ops, $org, 'GET', '/approvals')->assertOk()->assertJsonPath('counts.inbox', 1)->assertJsonPath('data.0.can_decide', true);

        $this->api($ops, $org, 'POST', "/approvals/$req/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('current_step', 2)->assertJsonPath('task_status', 'internal_approval_pending');
        $this->api($ops, $org, 'GET', '/approvals')->assertJsonPath('counts.inbox', 0);
        // Parallel "all" step: one accountant is not enough.
        $this->api($acc1, $org, 'POST', "/approvals/$req/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'pending');
        $this->api($acc1, $org, 'POST', "/approvals/$req/decision", ['decision' => 'approve'])->assertStatus(409)->assertJsonPath('code', 'approvals.already_decided');
        $this->api($acc2, $org, 'POST', "/approvals/$req/decision", ['decision' => 'approve'])->assertOk()
            ->assertJsonPath('status', 'approved')->assertJsonPath('task_status', 'published');
        $this->assertSame('published', DB::table('tasks')->where('ulid', $task)->value('posting_status'));
        $this->as($w, 'worker')->getJson("/api/v1/tasks/$task")->assertOk();

        $detail = $this->api($requester, $org, 'GET', "/approvals/$req")->assertOk();
        $this->assertSame(['approve', 'approve', 'approve'], array_column($detail->json('decisions'), 'decision'));
        $this->assertSame(1, DB::table('user_notifications')->where('type', 'approval.approved')->count());
        $this->assertTrue(DB::table('audit_events')->where('action', 'approval.approve')->exists());
    }

    public function test_reject_and_return_need_a_reason_and_step_skips_by_amount(): void
    {
        [$org, $owner] = $this->verifiedOrg();
        [$ops] = $this->member($org, 'operations_manager');
        [$requester] = $this->member($org, 'regional_manager');
        $this->twoStepWorkflow($org, $owner);

        // 2 × 25,000 = 50,000: the accountant step (≥100,000) is skipped, so one approval publishes.
        $task = $this->draft($org, $requester, ['required_workers' => 2]);
        $req = $this->api($requester, $org, 'POST', "/tasks/$task/publish")->json('approval.id');
        $this->api($ops, $org, 'POST', "/approvals/$req/decision", ['decision' => 'return'])->assertStatus(422)->assertJsonPath('code', 'approvals.reason_required');
        $this->api($ops, $org, 'POST', "/approvals/$req/decision", ['decision' => 'return', 'reason' => 'Use the Karrada branch'])->assertOk()
            ->assertJsonPath('status', 'returned')->assertJsonPath('task_status', 'draft');
        // Returned: editable again and resubmittable; a new request starts.
        $this->api($requester, $org, 'PATCH', "/tasks/$task", ['title' => 'Fixed'])->assertOk();
        $req2 = $this->api($requester, $org, 'POST', "/tasks/$task/publish")->assertJsonPath('posting_status', 'internal_approval_pending')->json('approval.id');
        $this->assertNotSame($req, $req2);
        $this->api($ops, $org, 'POST', "/approvals/$req2/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('task_status', 'published');

        $other = $this->draft($org, $requester, ['required_workers' => 2]);
        $req3 = $this->api($requester, $org, 'POST', "/tasks/$other/publish")->json('approval.id');
        $this->api($ops, $org, 'POST', "/approvals/$req3/decision", ['decision' => 'reject', 'reason' => 'Not in plan'])->assertOk()->assertJsonPath('task_status', 'rejected');
        $this->assertSame('rejected', DB::table('tasks')->where('ulid', $other)->value('posting_status'));
        $this->api($ops, $org, 'POST', "/approvals/$req3/decision", ['decision' => 'approve'])->assertStatus(409)->assertJsonPath('code', 'approvals.not_pending');
    }

    public function test_bulk_approval_delegation_escalation_and_expiry(): void
    {
        [$org, $owner] = $this->verifiedOrg();
        [$ops, , $opsId] = $this->member($org, 'operations_manager');
        [$deputy] = $this->member($org, 'supervisor');
        [$requester] = $this->member($org, 'regional_manager');
        $this->api($owner, $org, 'POST', '/approval-workflows', ['name' => 'All tasks', 'steps' => [['mode' => 'any', 'roles' => ['operations_manager'], 'expiry_hours' => 2]]])->assertCreated();

        $ids = [];
        foreach (range(1, 3) as $i) {
            $t = $this->draft($org, $requester, ['title' => "Store visit $i"]);
            $ids[] = $this->api($requester, $org, 'POST', "/tasks/$t/publish")->json('approval.id');
        }
        // AT-42: one bulk call; a request the caller cannot decide fails on its own without blocking the rest.
        $foreign = $this->draft($org, $ops);
        $own = $this->api($ops, $org, 'POST', "/tasks/$foreign/publish")->assertJsonPath('posting_status', 'internal_approval_pending')->json('approval.id');
        $bulk = $this->api($ops, $org, 'POST', '/approvals/bulk', ['ids' => [$ids[0], $ids[1], $own], 'decision' => 'approve'])->assertOk()
            ->assertJsonPath('succeeded', 2)->assertJsonPath('failed', 1);
        $this->assertSame('approvals.self_approval', $bulk->json('results.2.error'));
        // The operations manager's own task went to the fallback approvers (owner/admin), never to themselves.
        $this->api($owner, $org, 'POST', "/approvals/$own/decision", ['decision' => 'approve'])->assertOk();

        // Delegation: the deputy acts on behalf of the operations manager while it is active.
        $this->api($deputy, $org, 'POST', "/approvals/{$ids[2]}/decision", ['decision' => 'approve'])->assertStatus(403);
        $opsUlid = DB::table('organization_memberships')->where('id', $opsId)->value('ulid');
        $deputyUlid = DB::table('organization_memberships as m')->join('membership_roles as mr', 'mr.membership_id', '=', 'm.id')
            ->join('roles as r', 'r.id', '=', 'mr.role_id')->where('r.key', 'supervisor')->where('m.organization_id', DB::table('organizations')->where('ulid', $org)->value('id'))->value('m.ulid');
        $this->api($ops, $org, 'POST', '/delegations', ['to_member_id' => $deputyUlid, 'starts_at' => now()->subMinute()->toIso8601String(), 'ends_at' => now()->addDay()->toIso8601String()])->assertCreated();
        $this->api($deputy, $org, 'GET', '/approvals')->assertJsonPath('counts.inbox', 1);
        $res = $this->api($deputy, $org, 'POST', "/approvals/{$ids[2]}/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertSame($opsUlid, collect($res->json('decisions'))->firstWhere('decision', 'approve')['on_behalf_of']['id']);

        // Escalation then expiry (hourly sweep).
        $t = $this->draft($org, $requester, ['title' => 'Late one', 'starts_at' => now()->addDays(5)->setTime(9, 0)->toIso8601String(), 'ends_at' => now()->addDays(5)->setTime(12, 0)->toIso8601String()]);
        $late = $this->api($requester, $org, 'POST', "/tasks/$t/publish")->json('approval.id');
        $this->travel(3)->hours();
        $this->artisan('rafgo:approvals:sweep')->expectsOutputToContain('escalated: 1')->assertExitCode(0);
        $this->assertNotNull(DB::table('approval_requests')->where('ulid', $late)->value('escalated_at'));
        $this->api($owner, $org, 'GET', '/approvals')->assertJsonPath('counts.inbox', 1);   // owner added by escalation
        $this->travel(3)->hours();
        $this->artisan('rafgo:approvals:sweep')->expectsOutputToContain('expired: 1')->assertExitCode(0);
        $this->assertSame('expired', DB::table('approval_requests')->where('ulid', $late)->value('status'));
        $this->assertSame('draft', DB::table('tasks')->where('ulid', $t)->value('posting_status'));
    }

    public function test_disabled_workflow_and_editing_rules(): void
    {
        [$org, $owner] = $this->verifiedOrg();
        [$ops] = $this->member($org, 'operations_manager');
        [$requester] = $this->member($org, 'regional_manager');
        $wf = $this->api($owner, $org, 'POST', '/approval-workflows', ['name' => 'All', 'steps' => [['mode' => 'any', 'roles' => ['operations_manager']]]])->json('id');
        $this->api($ops, $org, 'POST', '/approval-workflows', ['name' => 'x', 'steps' => [['mode' => 'any', 'roles' => ['operations_manager']]]])->assertStatus(403);

        $t = $this->draft($org, $requester);
        $req = $this->api($requester, $org, 'POST', "/tasks/$t/publish")->json('approval.id');
        $this->api($owner, $org, 'PATCH', "/approval-workflows/$wf", ['steps' => [['mode' => 'all', 'roles' => ['company_admin']]]])->assertStatus(409)->assertJsonPath('code', 'approvals.workflow_in_use');
        $this->api($requester, $org, 'POST', "/approvals/$req/cancel")->assertOk()->assertJsonPath('status', 'withdrawn');
        $this->assertSame('draft', DB::table('tasks')->where('ulid', $t)->value('posting_status'));

        // REQ-APR-003: disabled → publishing goes straight through.
        $this->api($owner, $org, 'PATCH', "/approval-workflows/$wf", ['is_enabled' => false])->assertOk()->assertJsonPath('is_enabled', false);
        $this->api($requester, $org, 'POST', "/tasks/$t/publish")->assertOk()->assertJsonPath('posting_status', 'published');

        // Cancelling a task that waits for approval closes the request.
        $this->api($owner, $org, 'PATCH', "/approval-workflows/$wf", ['is_enabled' => true])->assertOk();
        $t2 = $this->draft($org, $requester);
        $req2 = $this->api($requester, $org, 'POST', "/tasks/$t2/publish")->json('approval.id');
        $this->api($owner, $org, 'POST', "/tasks/$t2/cancel", ['reason' => 'No longer needed'])->assertOk();
        $this->assertSame('withdrawn', DB::table('approval_requests')->where('ulid', $req2)->value('status'));
    }
}
