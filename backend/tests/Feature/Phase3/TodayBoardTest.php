<?php

namespace Tests\Feature\Phase3;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Phase4\FinanceHelpers;
use Tests\TestCase;

/** The company's home page: who arrived, who is late, what waits for review, overdue pay (REQ-ASG-012, REQ-ATT-005, REQ-REV-002). */
class TodayBoardTest extends TestCase
{
    use FinanceHelpers, RefreshDatabase;

    private function today(array $c, ?string $token = null): TestResponse
    {
        return $this->as($token ?? $c['token'], 'org:'.$c['org'])->getJson("/api/v1/organizations/{$c['org']}/today")->assertOk();
    }

    /** A member with one role, optionally limited to a branch; returns the token. */
    private function member(array $c, string $role, ?string $branch = null): string
    {
        [$user, $token] = $this->loginViaOtp();
        $grant = ['role' => $role, 'scope_type' => $branch ? 'branch' : 'organization'] + ($branch ? ['scope_id' => $branch] : []);
        $this->as($c['token'], 'org:'.$c['org'])->postJson("/api/v1/organizations/{$c['org']}/invitations", ['phone' => $user->phone_e164, 'grants' => [$grant]])->assertCreated();
        $this->as($token)->postJson('/api/v1/invitations/'.$this->as($token)->getJson('/api/v1/me/invitations')->json('data.0.id').'/accept')->assertOk();

        return $token;
    }

    /** Covers REQ-ATT-005. One booking moves from upcoming to late, then to a no-show the company must decide. */
    public function test_booking_moves_from_upcoming_to_late_to_no_show(): void
    {
        $c = $this->bookedWork(['required_workers' => 2]);
        $this->today($c)->assertJsonPath('attendance.total', 0)->assertJsonPath('tasks.total', 0);   // the task is in two days

        $this->travelTo($c['starts']->copy()->addMinutes(9));   // inside the 10-minute grace
        $this->today($c)->assertJsonPath('attendance.upcoming', 1)->assertJsonPath('attendance.late', 0)->assertJsonPath('attendance.data.0.late_minutes', null)
            ->assertJsonPath('tasks.total', 1)->assertJsonPath('tasks.open_slots', 1);

        $this->travelTo($c['starts']->copy()->addMinutes(20));
        $r = $this->today($c)->assertJsonPath('attendance.late', 1)->assertJsonPath('attendance.data.0.state', 'late')->assertJsonPath('attendance.data.0.late_minutes', 20);
        $this->assertStringStartsWith('+964', $r->json('attendance.data.0.worker.phone'));

        $this->travelTo($c['starts']->copy()->addMinutes(31));
        $this->artisan('rafgo:marketplace:tick')->assertSuccessful();
        $this->today($c)->assertJsonPath('attendance.late', 0)->assertJsonPath('attendance.no_show', 1)->assertJsonPath('attendance.data.0.state', 'no_show');

        // Undecided, it stays on the page the next day; once confirmed it leaves with its day.
        $this->travel(1)->days();
        $this->today($c)->assertJsonPath('attendance.data.0.state', 'no_show')->assertJsonPath('tasks.total', 0);
        $this->requester($c, 'POST', '/no-show', ['confirm' => true])->assertOk();
        $this->today($c)->assertJsonPath('attendance.total', 0);
    }

    /** Covers REQ-REV-002. Late arrival keeps its delay; submitted work shows with its automatic-approval time. */
    public function test_arrival_then_review_queue(): void
    {
        $c = $this->bookedWork();
        $this->travelTo($c['starts']->copy()->addMinutes(15));
        $this->checkIn($c)->assertCreated();
        $this->today($c)->assertJsonPath('attendance.arrived', 1)->assertJsonPath('attendance.data.0.state', 'on_site')
            ->assertJsonPath('attendance.data.0.late_minutes', 15)->assertJsonPath('review.total', 0);

        $this->as($c['worker'], 'worker')->postJson("/api/v1/me/assignments/{$c['assignment']}/submit", ['answers' => []])->assertOk();
        $r = $this->today($c)->assertJsonPath('attendance.data.0.state', 'submitted')->assertJsonPath('attendance.arrived', 1)
            ->assertJsonPath('review.total', 1)->assertJsonPath('review.data.0.assignment_id', $c['assignment'])->assertJsonPath('review.data.0.task_id', $c['task']);
        $this->assertEqualsWithDelta(now()->addHours(24)->timestamp, strtotime($r->json('review.data.0.review_due_at')), 5);

        $this->travel(1)->days();   // still waiting tomorrow
        $this->today($c)->assertJsonPath('attendance.total', 0)->assertJsonPath('review.total', 1);
    }

    public function test_site_approval_is_listed_as_waiting(): void
    {
        $c = $this->bookedWork(['requires_site_approval' => true]);
        $this->travelTo($c['starts']->copy()->subMinutes(5));
        $this->checkIn($c)->assertCreated();
        $this->today($c)->assertJsonPath('attendance.awaiting_site_approval', 1)->assertJsonPath('attendance.arrived', 1)
            ->assertJsonPath('attendance.data.0.state', 'awaiting_site_approval')->assertJsonPath('attendance.data.0.late_minutes', null);
    }

    /** The day is Baghdad's: a task at 00:30 local time (21:30 UTC the day before) belongs to the local day. */
    public function test_day_follows_baghdad_time(): void
    {
        $night = now('Asia/Baghdad')->addDays(3)->setTime(0, 30);
        $c = $this->bookedWork(['starts_at' => $night->toIso8601String(), 'ends_at' => $night->copy()->addHours(3)->toIso8601String()]);
        $this->travelTo($night->copy()->subMinutes(40));   // 23:50 local
        $this->today($c)->assertJsonPath('date', $night->copy()->subDay()->toDateString())->assertJsonPath('attendance.total', 0);
        $this->travelTo($night->copy()->subMinutes(20));   // 00:10 local
        $this->today($c)->assertJsonPath('date', $night->toDateString())->assertJsonPath('attendance.total', 1);
    }

    public function test_overdue_payments_count_and_amount(): void
    {
        $c = $this->approvedWork(['payment_term' => 'immediate']);
        $this->today($c)->assertJsonPath('overdue_payments', ['count' => 0, 'amount_iqd' => 0, 'oldest_due_at' => null]);
        $this->travel(5)->days();
        $this->artisan('rafgo:finance:daily')->assertSuccessful();
        $this->today($c)->assertJsonPath('overdue_payments.count', 1)->assertJsonPath('overdue_payments.amount_iqd', 25000);
    }

    /** Covers REQ-TEN-004, REQ-RBAC-001. Other companies get 404; roles see only their branches and the parts they may see. */
    public function test_tenant_branch_and_permission_limits(): void
    {
        $c = $this->bookedWork();
        $branch = $this->createBranch($c['org'], $c['token']);
        $manager = $this->member($c, 'store_manager', $branch);
        $accountant = $this->member($c, 'accountant');
        $quality = $this->member($c, 'quality_controller');
        [$other, $otherToken] = $this->verifiedOrg();
        $this->travelTo($c['starts']->copy()->addMinutes(20));

        $this->as($otherToken, 'org:'.$other)->getJson("/api/v1/organizations/{$c['org']}/today")->assertNotFound();
        $this->as($otherToken, 'org:'.$other)->getJson("/api/v1/organizations/{$other}/today")->assertOk()->assertJsonPath('attendance.total', 0);

        $this->today($c, $manager)->assertJsonPath('attendance.total', 0)->assertJsonPath('tasks.total', 0);   // the task has no branch
        DB::table('tasks')->where('ulid', $c['task'])->update(['branch_id' => DB::table('branches')->where('ulid', $branch)->value('id')]);
        $this->assertNotNull($this->today($c, $manager)->assertJsonPath('attendance.total', 1)->json('attendance.data.0.worker.phone'));

        $this->today($c, $accountant)->assertJsonPath('attendance.total', 1)->assertJsonPath('review', null)->assertJsonPath('overdue_payments.count', 0)
            ->assertJsonPath('attendance.data.0.worker.phone', null);
        $this->today($c, $quality)->assertJsonPath('review.total', 0)->assertJsonPath('overdue_payments', null);
    }
}
