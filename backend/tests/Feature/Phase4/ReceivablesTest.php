<?php

namespace Tests\Feature\Phase4;

use App\Modules\Finance\Services\Receivables;
use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Marketplace\Models\TaskSlot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Phase 4 worker receivables: AT-30 … AT-33 (REQ-FIN-001…006). */
class ReceivablesTest extends TestCase
{
    use FinanceHelpers, RefreshDatabase;

    /** AT-30 · REQ-FIN-001, REQ-FIN-002, REQ-COM-004: approval creates exactly one receivable (agreed + overtime lines) and earns the commission. */
    public function test_approval_creates_one_receivable_with_overtime_and_commission(): void
    {
        $c = $this->approvedWork(beforeApprove: function ($c) {
            $e = $this->requester($c, 'POST', '/extensions', ['additional_minutes' => 60, 'additional_pay_iqd' => 7500])->assertCreated();
            $this->as($c['worker'], 'worker')->postJson("/api/v1/me/assignments/{$c['assignment']}/extensions/{$e->json('id')}/decision", ['accept' => true])->assertOk();
        });
        $r = $this->orgApi($c, 'GET', "/receivables/{$c['receivable']}")->assertOk();
        $r->assertJsonPath('total_iqd', 32500)->assertJsonPath('status', 'payment_pending')->assertJsonPath('payment_term', 'end_of_day')
            ->assertJsonPath('lines.0.kind', 'agreed')->assertJsonPath('lines.1.kind', 'overtime')->assertJsonPath('lines.1.amount_iqd', 7500);
        // end_of_day: 23:59 Baghdad on the approval day (approval came before end + review window, OD-18)
        $this->assertSame(now()->setTimezone('Asia/Baghdad')->setTime(23, 59)->utc()->toIso8601String(), $r->json('due_at'));

        $com = DB::table('commission_records')->orderBy('id')->get();
        $this->assertSame([['task', 25000, 3750], ['overtime', 7500, 1125]], $com->map(fn ($x) => [$x->kind, (int) $x->base_iqd, (int) $x->amount_iqd])->all());
        $this->assertSame('converted', DB::table('credit_reservations')->value('status'));
        $this->assertSame(1, DB::table('user_notifications')->where('type', 'receivable.created')->count());

        // Exactly once, even if approval logic runs again.
        $a = Assignment::where('ulid', $c['assignment'])->first();
        app(Receivables::class)->onApproved(TaskSlot::find($a->task_slot_id), $a);
        $this->assertSame(1, DB::table('worker_receivables')->count());
        $this->assertSame(2, DB::table('commission_records')->count());

        // The worker sees the same receivable, with the organization's name.
        $this->workerApi($c, 'GET', '/me/receivables')->assertOk()->assertJsonPath('totals.expected_iqd', 32500)->assertJsonPath('data.0.id', $c['receivable']);
    }

    /** AT-31, AT-32 · REQ-FIN-003, REQ-FIN-004, REQ-FIN-005: partial payments, idempotent recording, only the worker's confirmation makes it paid. */
    public function test_partial_payments_and_receipt_confirmation(): void
    {
        $c = $this->approvedWork();
        $key = (string) Str::uuid();
        $p1 = $this->pay($c, 10000, $key)->assertCreated()->json('payment_id');
        $this->pay($c, 10000, $key)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame(1, DB::table('direct_payment_records')->count());
        $this->pay($c, 20000)->assertStatus(422)->assertJsonPath('code', 'payment.exceeds_outstanding')->assertJsonPath('outstanding_iqd', 15000);
        $this->orgApi($c, 'GET', "/receivables/{$c['receivable']}")->assertJsonPath('status', 'partially_paid')->assertJsonPath('confirmed_paid_iqd', 0);

        // Requester can cancel a record before the worker confirms it, never after.
        $p2 = $this->pay($c, 15000)->assertCreated()->json('payment_id');
        $this->orgApi($c, 'GET', "/receivables/{$c['receivable']}")->assertJsonPath('status', 'receipt_confirmation_pending');
        $this->orgApi($c, 'POST', "/receivables/{$c['receivable']}/payments/{$p2}/void", ['reason' => 'recorded twice by mistake'])->assertOk()
            ->assertJsonPath('recorded_paid_iqd', 10000)->assertJsonPath('payments.1.voided', true);
        $this->workerApi($c, 'POST', "/me/receivables/{$c['receivable']}/confirmations", ['outcome' => 'confirmed_full', 'payment_id' => $p1])->assertCreated()
            ->assertJsonPath('confirmed_paid_iqd', 10000)->assertJsonPath('status', 'partially_paid');
        $this->orgApi($c, 'POST', "/receivables/{$c['receivable']}/payments/{$p1}/void", ['reason' => 'trying to undo'])->assertStatus(409)->assertJsonPath('code', 'payment.already_confirmed');

        // Worker received less than recorded → discrepancy notice to the requester, still not paid.
        $p3 = $this->pay($c, 15000)->assertCreated()->json('payment_id');
        $this->workerApi($c, 'POST', "/me/receivables/{$c['receivable']}/confirmations", ['outcome' => 'confirmed_partial', 'payment_id' => $p3, 'amount_iqd' => 12000])
            ->assertCreated()->assertJsonPath('status', 'receipt_confirmation_pending')->assertJsonPath('outstanding_iqd', 3000);
        $this->assertSame(1, DB::table('user_notifications')->where('type', 'payment.discrepancy')->count());
        // The worker confirms the remaining cash they got directly → paid.
        $this->workerApi($c, 'POST', "/me/receivables/{$c['receivable']}/confirmations", ['outcome' => 'confirmed_full', 'amount_iqd' => 3000])->assertCreated()
            ->assertJsonPath('status', 'paid')->assertJsonPath('outstanding_iqd', 0);
        $this->assertNotNull(DB::table('worker_receivables')->value('closed_at'));

        // Another worker cannot see it.
        [$other] = $this->verifiedWorker();
        $this->as($other, 'worker')->getJson("/api/v1/me/receivables/{$c['receivable']}")->assertNotFound();
    }

    /** AT-33 · REQ-FIN-004: the worker disputes; finance resolves with an adjustment; disputed receivables are never overdue. */
    public function test_payment_dispute_and_resolution(): void
    {
        $c = $this->approvedWork();
        $p = $this->pay($c, 25000)->assertCreated()->json('payment_id');
        $this->workerApi($c, 'POST', "/me/receivables/{$c['receivable']}/confirmations", ['outcome' => 'not_received', 'payment_id' => $p])->assertCreated()
            ->assertJsonPath('confirmed_paid_iqd', 0);
        $this->workerApi($c, 'POST', "/me/receivables/{$c['receivable']}/disputes", ['reason' => 'لم أستلم أي مبلغ نقدي', 'claim_amount_iqd' => 25000])->assertCreated()
            ->assertJsonPath('dispute_open', true);
        $this->workerApi($c, 'POST', "/me/receivables/{$c['receivable']}/disputes", ['reason' => 'مرة أخرى لنفس السبب'])->assertStatus(409)->assertJsonPath('code', 'dispute.already_open');

        $this->travel(3)->days();
        $this->assertSame(0, app(Receivables::class)->sweepOverdue());   // disputed → not overdue

        [, $officer] = $this->platformStaff('dispute_officer');
        $d = $this->as($officer)->getJson('/api/v1/admin/finance/disputes')->assertOk()->assertJsonPath('data.0.claim_amount_iqd', 25000)->json('data.0.id');
        $this->as($officer)->postJson("/api/v1/admin/finance/disputes/{$d}/decision", ['note' => 'اتفق الطرفان على خصم 5000', 'adjustment_iqd' => -5000])->assertOk()
            ->assertJsonPath('total_iqd', 20000)->assertJsonPath('dispute_open', false)->assertJsonPath('disputes.0.status', 'resolved');
        $this->assertSame(2, DB::table('user_notifications')->where('type', 'payment.dispute_resolved')->count());

        // Back to normal: overdue now flagged once, both parties told.
        $this->assertSame(1, app(Receivables::class)->sweepOverdue());
        $this->assertSame(2, DB::table('user_notifications')->where('type', 'receivable.overdue')->count());
    }

    /** REQ-FIN-002 · OD-18: due date per payment term, anchored on min(approval, scheduled end + review window). */
    public function test_due_dates_by_payment_term(): void
    {
        $svc = app(Receivables::class);
        $anchor = Carbon::parse('2026-12-10 10:00', 'Asia/Baghdad')->utc();   // a Thursday
        $due = fn (string $term, ?int $days = null) => $svc->dueAt(['payment_term' => $term, 'payment_term_days' => $days], $anchor)->setTimezone('Asia/Baghdad')->format('Y-m-d H:i');
        $this->assertSame('2026-12-10 12:00', $due('immediate'));
        $this->assertSame('2026-12-10 23:59', $due('end_of_day'));
        $this->assertSame('2026-12-10 23:59', $due('weekly'));        // Thursday is the weekly due day
        $this->assertSame('2026-12-17 23:59', $due('biweekly'));
        $this->assertSame('2026-12-31 23:59', $due('monthly'));
        $this->assertSame('2026-12-17 23:59', $due('custom_days', 7));
        $late = Carbon::parse('2026-12-30 10:00', 'Asia/Baghdad')->utc();
        $this->assertSame('2027-01-31 23:59', $svc->dueAt(['payment_term' => 'monthly'], $late)->setTimezone('Asia/Baghdad')->format('Y-m-d H:i'));

        $end = Carbon::parse('2026-12-01 13:00', 'UTC');
        $this->assertTrue($svc->anchor(Carbon::parse('2026-12-05', 'UTC'), $end, 24)->equalTo($end->copy()->addHours(24)));   // slow approval doesn't delay pay
        $this->assertTrue($svc->anchor(Carbon::parse('2026-12-01 15:00', 'UTC'), $end, 24)->equalTo(Carbon::parse('2026-12-01 15:00', 'UTC')));
    }

    /** BUSINESS_RULES §6: a late requester cancellation becomes a compensation receivable (no commission, OD-07); the reservation is released. */
    public function test_late_requester_cancellation_creates_compensation(): void
    {
        $c = $this->bookedWork();
        $this->travelTo($c['starts']->copy()->subHour());   // < 2 h notice → 50 %
        $this->orgApi($c, 'POST', "/tasks/{$c['task']}/cancel", ['reason' => 'المتجر مغلق اليوم للجرد'])->assertOk();
        $r = DB::table('worker_receivables')->first();
        $this->assertSame(12500, (int) $r->total_iqd);
        $this->assertSame('cancellation_compensation', DB::table('receivable_lines')->value('kind'));
        $this->assertSame(0, DB::table('commission_records')->count());
        $this->assertSame('released', DB::table('credit_reservations')->value('status'));
    }

    /** REQ-FIN-005 (PERMISSIONS_MATRIX): write-off needs two different finance users. */
    public function test_write_off_requires_second_approver(): void
    {
        $c = $this->approvedWork();
        [, $fm1] = $this->platformStaff('finance_manager');
        [, $fm2] = $this->platformStaff('finance_manager');
        $w = $this->as($fm1)->postJson("/api/v1/admin/finance/receivables/{$c['receivable']}/write-offs", ['reason' => 'الجهة الطالبة أغلقت نشاطها'])->assertCreated()->json('id');
        $this->as($fm1)->postJson("/api/v1/admin/finance/write-offs/{$w}/decision", ['approve' => true])->assertForbidden()->assertJsonPath('code', 'finance.second_approver_required');
        $this->as($fm2)->postJson("/api/v1/admin/finance/write-offs/{$w}/decision", ['approve' => true])->assertOk()->assertJsonPath('status', 'written_off')
            ->assertJsonPath('lines.1.kind', 'write_off');
        $this->pay($c, 1000)->assertStatus(409);
    }
}
