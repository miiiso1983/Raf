<?php

namespace Tests\Feature\Phase5;

use App\Modules\Enterprise\Services\Budgets;
use App\Modules\Finance\Services\Receivables;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** REQ-CMP-002/003, AT-40: reserved → approved → paid without double counting; releases; blocking; scopes. */
class BudgetsTest extends TestCase
{
    use EnterpriseHelpers, RefreshDatabase;

    private function budget(array $c, array $over = []): string
    {
        return $this->orgApi($c, 'POST', '/budgets', array_merge([
            'name' => 'Q1', 'scope_type' => 'organization', 'period_start' => now()->subDay()->toDateString(), 'period_end' => now()->addMonth()->toDateString(),
            'allocated_iqd' => 100000,
        ], $over))->assertCreated()->json('id');
    }

    private function figures(array $c, string $id): array
    {
        return $this->orgApi($c, 'GET', "/budgets/$id")->assertOk()->json();
    }

    public function test_budget_lifecycle_reserved_approved_paid_without_double_counting(): void
    {
        $c = null;
        $budgetId = null;
        $c = $this->approvedWork([], function ($ctx) use (&$budgetId) {
            // The booking existed before the budget: nothing is reserved retroactively.
            $budgetId = $this->budget($ctx);
            $this->assertSame(0, $this->figures($ctx, $budgetId)['reserved_iqd']);
        });
        $this->assertSame(0, $this->figures($c, $budgetId)['committed_iqd']);

        // A fresh task under the budget: booking reserves the agreed pay.
        [$org, $token] = [$c['org'], $c['token']];
        $task = $this->publishedTask($org, $token, ['pay_per_worker_iqd' => 30000]);
        [$w] = $this->verifiedWorker();
        $assignment = $this->book($w, $task)->assertCreated()->json('id');
        $f = $this->figures($c, $budgetId);
        $this->assertSame([30000, 0, 0, 70000], [$f['reserved_iqd'], $f['approved_iqd'], $f['paid_iqd'], $f['available_iqd']]);

        // Approval with overtime: reservation moves to approved, overtime adds on top.
        $c2 = $this->approvedWork([], function ($ctx) {
            $e = $this->requester($ctx, 'POST', '/extensions', ['additional_minutes' => 60, 'additional_pay_iqd' => 5000])->assertCreated();
            $this->as($ctx['worker'], 'worker')->postJson("/api/v1/me/assignments/{$ctx['assignment']}/extensions/{$e->json('id')}/decision", ['accept' => true])->assertOk();
        }, ['org' => $org, 'token' => $token, 'task' => $task, 'w' => $w, 'worker' => $w, 'assignment' => $assignment,
            'starts' => Carbon::parse(DB::table('tasks')->where('ulid', $task)->value('starts_at'), 'UTC')]);
        $f = $this->figures($c, $budgetId);
        $this->assertSame([0, 35000, 0, 65000], [$f['reserved_iqd'], $f['approved_iqd'], $f['paid_iqd'], $f['available_iqd']]);

        // Paid only once the worker confirms receipt in full; repeated hooks never add twice.
        $this->pay($c2, 35000)->assertCreated();
        $this->assertSame(35000, $this->figures($c, $budgetId)['approved_iqd']);
        $this->workerApi($c2, 'POST', "/me/receivables/{$c2['receivable']}/confirmations", ['outcome' => 'confirmed_full'])->assertSuccessful();
        $f = $this->figures($c, $budgetId);
        $this->assertSame([0, 0, 35000, 65000], [$f['reserved_iqd'], $f['approved_iqd'], $f['paid_iqd'], $f['available_iqd']]);
        $rid = DB::table('worker_receivables')->where('ulid', $c2['receivable'])->value('id');
        app(Receivables::class)->recompute($rid);
        app(Budgets::class)->paid((int) DB::table('assignments')->where('ulid', $assignment)->value('id'), $rid);
        $this->assertSame(35000, $this->figures($c, $budgetId)['paid_iqd']);
        $this->assertCount(4, $this->figures($c, $budgetId)['entries']);   // reserved, →approved, overtime, →paid
    }

    public function test_blocking_budget_stops_publish_and_booking_and_releases_on_cancel(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $c = ['org' => $org, 'token' => $token];
        $branch = $this->createBranch($org, $token, 33.3120, 44.4200);
        $id = $this->budget($c, ['scope_type' => 'branch', 'scope_id' => $branch, 'allocated_iqd' => 60000]);
        $this->orgApi($c, 'POST', '/budgets', ['name' => 'bad', 'scope_type' => 'branch', 'scope_id' => 'nope', 'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(), 'allocated_iqd' => 1])
            ->assertStatus(422)->assertJsonPath('code', 'budget.invalid_scope');

        // 3 × 25,000 = 75,000 > 60,000 → publish blocked (REQ-TSK-007).
        $big = $this->api($token, $org, 'POST', '/tasks', $this->taskPayload(['branch_id' => $branch, 'location' => null, 'required_workers' => 3]))->assertCreated()->json('id');
        $this->api($token, $org, 'POST', "/tasks/$big/publish")->assertStatus(422)->assertJsonPath('code', 'budget.insufficient')->assertJsonPath('required_iqd', 75000);
        // Tasks outside the branch are not affected.
        $this->publishedTask($org, $token, ['required_workers' => 3]);

        $t = $this->api($token, $org, 'POST', '/tasks', $this->taskPayload(['branch_id' => $branch, 'location' => null, 'required_workers' => 2]))->json('id');
        $this->api($token, $org, 'POST', "/tasks/$t/publish")->assertOk();
        [$w1] = $this->verifiedWorker();
        [$w2] = $this->verifiedWorker();
        $this->book($w1, $t)->assertCreated();
        // Allocation lowered under the committed amount is refused; lowering to exactly committed works and then blocks booking.
        $lv = $this->figures($c, $id)['lock_version'];
        $this->orgApi($c, 'PATCH', "/budgets/$id", ['allocated_iqd' => 20000, 'lock_version' => $lv])->assertStatus(422)->assertJsonPath('code', 'budget.below_committed');
        $this->orgApi($c, 'PATCH', "/budgets/$id", ['allocated_iqd' => 25000, 'lock_version' => $lv])->assertOk();
        $this->orgApi($c, 'PATCH', "/budgets/$id", ['allocated_iqd' => 25000, 'lock_version' => $lv])->assertStatus(409);
        $this->book($w2, $t)->assertStatus(422)->assertJsonPath('code', 'budget.insufficient');
        $this->assertSame(1, (int) DB::table('tasks')->where('ulid', $t)->value('booked_count'));   // whole booking rolled back

        // Cancelling the task releases the reservation.
        $this->api($token, $org, 'POST', "/tasks/$t/cancel", ['reason' => 'Plan changed'])->assertOk();
        $f = $this->figures($c, $id);
        $this->assertSame([0, 25000], [$f['reserved_iqd'], $f['released_iqd']]);

        // A warn-only budget never blocks.
        $lv = $f['lock_version'];
        $this->orgApi($c, 'PATCH', "/budgets/$id", ['allocated_iqd' => 0, 'enforcement' => 'warn', 'lock_version' => $lv])->assertOk();
        $this->api($token, $org, 'POST', "/tasks/$big/publish")->assertOk();
        $this->orgApi($c, 'GET', '/budgets')->assertOk()->assertJsonPath('data.0.enforcement', 'warn');
    }

    public function test_budget_permissions(): void
    {
        [$org, $token] = $this->verifiedOrg();
        [$viewer] = $this->member($org, 'viewer');
        [$sv] = $this->member($org, 'supervisor');
        $id = $this->budget(['org' => $org, 'token' => $token]);
        $this->api($viewer, $org, 'GET', "/budgets/$id")->assertOk();
        $this->api($viewer, $org, 'POST', '/budgets', ['name' => 'x'])->assertStatus(403);
        $this->api($sv, $org, 'GET', '/budgets')->assertStatus(403);
    }
}
