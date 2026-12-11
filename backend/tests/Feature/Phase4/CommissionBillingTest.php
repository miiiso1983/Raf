<?php

namespace Tests\Feature\Phase4;

use App\Modules\Finance\Services\Billing;
use App\Modules\Finance\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Phase 4 platform revenue: AT-34 … AT-39 (REQ-COM-*, REQ-BIL-*). */
class CommissionBillingTest extends TestCase
{
    use FinanceHelpers, RefreshDatabase;

    private function rule(string $admin, array $body): string
    {
        return $this->as($admin)->postJson('/api/v1/admin/finance/commission-rules', $body + ['name' => 'rule '.Str::random(4)])->assertCreated()->json('id');
    }

    /** REQ-COM-005: integer IQD, exact decimal maths, half-up to 1 IQD or 250 IQD (OD-08). */
    public function test_money_rounding_has_no_float(): void
    {
        $this->assertSame(3750, Money::percent(25000, '15.0000'));
        $this->assertSame(1852, Money::percent(12345, '15.0000'));   // 1851.75 → 1852
        $this->assertSame(1750, Money::percent(12345, '15.0000', 250));   // 1851.75 → nearest 250 = 1750
        $this->assertSame(1750, Money::percent(11500, '15.0000', 250));   // 1725 → 1750 (half-up)
        $this->assertSame(1, Money::percent(10, '5.0000'));               // 0.5 → 1
        $this->assertSame(0, Money::percent(9, '5.0000'));                // 0.45 → 0

        $offenders = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path('Modules/Finance'))) as $f) {
            if ($f->isFile() && preg_match('/\(float\)|\bfloat\b|\bdouble\b|floatval\(/', file_get_contents($f))) {
                $offenders[] = $f->getFilename();
            }
        }
        $this->assertSame([], $offenders, 'No floating point in money code (FINANCIAL_RULES §2)');
    }

    /** AT-34, AT-35 · REQ-COM-001, REQ-COM-002, REQ-COM-003: precedence, two-person activation, snapshot per booking never changed by later rules. */
    public function test_rules_precedence_and_snapshot(): void
    {
        [, $fm1] = $this->platformStaff('finance_manager');
        [, $fm2] = $this->platformStaff('finance_manager');
        [$org, $token] = $this->verifiedOrg();

        $orgRule = $this->rule($fm1, ['rule_type' => 'organization', 'calc' => 'percentage', 'rate_pct' => 10, 'organization_id' => $org]);
        $this->as($fm1)->postJson("/api/v1/admin/finance/commission-rules/{$orgRule}/activate")->assertForbidden()->assertJsonPath('code', 'finance.second_approver_required');
        $this->as($fm2)->postJson("/api/v1/admin/finance/commission-rules/{$orgRule}/activate")->assertOk()->assertJsonPath('status', 'active');
        // A service rule at 8% ranks below the organization rule (precedence beats the lower amount).
        $svc = $this->rule($fm1, ['rule_type' => 'service', 'calc' => 'percentage', 'rate_pct' => 8, 'service_type' => 'shelf_merchandising']);
        $this->as($fm2)->postJson("/api/v1/admin/finance/commission-rules/{$svc}/activate")->assertOk();

        $c1 = $this->bookedWork();   // another organization: only the service rule matches
        $this->assertSame(['service', 2000], $this->snap($c1['assignment']));

        $t2 = $this->publishedTask($org, $token);
        [$w2] = $this->verifiedWorker();
        $a2 = $this->book($w2, $t2)->assertCreated()->json('id');
        $this->assertSame(['organization', 2500], $this->snap($a2));

        // A promotion activated after that booking applies to new bookings only (AT-35).
        $promo = $this->rule($fm1, ['rule_type' => 'promotional', 'calc' => 'fixed', 'fixed_iqd' => 1000, 'organization_id' => $org]);
        $this->as($fm2)->postJson("/api/v1/admin/finance/commission-rules/{$promo}/activate")->assertOk();
        $t3 = $this->publishedTask($org, $token);
        [$w3] = $this->verifiedWorker();
        $a3 = $this->book($w3, $t3)->assertCreated()->json('id');
        $this->assertSame(['promotional', 1000], $this->snap($a3));
        $this->assertSame(['organization', 2500], $this->snap($a2));

        // Exemption beats everything and produces no commission record on approval.
        $ex = $this->rule($fm1, ['rule_type' => 'exemption', 'organization_id' => $org]);
        $this->as($fm2)->postJson("/api/v1/admin/finance/commission-rules/{$ex}/activate")->assertOk();
        $c4 = $this->bookedFor($org, $token);
        $this->as($fm1)->postJson("/api/v1/admin/finance/commission-rules/{$promo}/retire")->assertOk()->assertJsonPath('status', 'retired');
        $this->approvedWork(c: $c4);
        $this->assertSame(['exemption', 0], $this->snap($c4['assignment']));
        $this->assertSame(0, DB::table('commission_records')->count());
    }

    /** Volume tiers use approved slots in the trailing 30 days. */
    public function test_volume_tier(): void
    {
        [, $fm1] = $this->platformStaff('finance_manager');
        [, $fm2] = $this->platformStaff('finance_manager');
        $tier = $this->rule($fm1, ['rule_type' => 'volume_tier', 'calc' => 'tiers', 'tiers' => [['min_slots' => 1, 'rate_pct' => 12], ['min_slots' => 50, 'rate_pct' => 10]]]);
        $this->as($fm2)->postJson("/api/v1/admin/finance/commission-rules/{$tier}/activate")->assertOk();
        [$org, $token] = $this->verifiedOrg();
        $first = $this->approvedWork(c: $this->bookedFor($org, $token));
        $this->assertSame(['default', 3750], $this->snap($first['assignment']));   // no volume yet → platform default 15%
        $next = $this->bookedFor($org, $token);
        $this->assertSame(['volume_tier', 3000], $this->snap($next['assignment']));   // 1 approved slot → 12%
    }

    /** AT-36, AT-37, AT-38 · REQ-BIL-001, REQ-BIL-002, REQ-BIL-003, REQ-BIL-004, REQ-BIL-008, REQ-BIL-009, REQ-BIL-010 (tax off): monthly invoice, rerun is a no-op, credit note, collection, ageing, statement, documents. */
    public function test_monthly_invoice_collections_and_ageing(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $this->approvedWork(c: $this->bookedFor($org, $token));
        $this->travelBack();
        $this->approvedWork(c: $this->bookedFor($org, $token));
        $period = now()->setTimezone('Asia/Baghdad')->format('Y-m');
        $this->assertSame('billing.period_open', rescue(fn () => app(Billing::class)->run($period), fn ($e) => $e->errorCode, false));

        $this->travelTo(now()->addMonthNoOverflow()->startOfMonth()->addDay());
        [, $fm] = $this->platformStaff('finance_manager');
        $run = $this->as($fm)->postJson('/api/v1/admin/finance/billing-runs', ['period' => $period])->assertCreated();
        $number = 'RG-INV-'.str_replace('-', '', $period).'-000001';
        $run->assertJsonPath('invoices_created', 1)->assertJsonPath('lines_created', 2)->assertJsonPath('invoices.0', $number);
        $this->as($fm)->postJson('/api/v1/admin/finance/billing-runs', ['period' => $period])->assertCreated()->assertJsonPath('invoices_created', 0);
        $this->assertSame(0, app(Billing::class)->run($period)['invoices_created']);
        $this->assertSame(1, DB::table('invoices')->count());
        $this->assertSame(2, DB::table('invoice_lines')->count());
        $this->assertSame((int) DB::table('commission_records')->sum('amount_iqd'), (int) DB::table('invoices')->value('total_iqd'));

        // Requester sees it; printable document and statement CSV behind signed links.
        $c = ['org' => $org, 'token' => $token];
        $inv = $this->orgApi($c, 'GET', '/invoices')->assertOk()->assertJsonPath('data.0.number', $number)->assertJsonPath('data.0.total_iqd', 7500)->json('data.0.id');
        $detail = $this->orgApi($c, 'GET', "/invoices/{$inv}")->assertOk()->assertJsonCount(2, 'lines');
        $html = $this->get(substr($detail->json('print_url'), strpos($detail->json('print_url'), '/api/')))->assertOk();
        $this->assertStringContainsString($number, $html->getContent());
        $this->assertStringContainsString('7,500', $html->getContent());
        $this->get("/api/v1/documents/invoices/{$inv}")->assertForbidden();   // no signature, no document

        // Credit note never edits the invoice; collection allocates oldest first; ageing and statement agree.
        $this->as($fm)->postJson("/api/v1/admin/finance/invoices/{$inv}/credit-notes", ['amount_iqd' => 500, 'reason' => 'خصم ترويجي متفق عليه'])->assertCreated()
            ->assertJsonPath('invoice.credited_iqd', 500)->assertJsonPath('invoice.open_iqd', 7000)->assertJsonPath('invoice.total_iqd', 7500);
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $this->as($fm)->withHeaders($key)->postJson('/api/v1/admin/finance/collections', ['organization_id' => $org, 'amount_iqd' => 5000, 'method' => 'bank_transfer', 'received_on' => now()->toDateString(), 'reference' => 'TRX-1'])
            ->assertCreated()->assertJsonPath('allocations.0.amount_iqd', 5000)->assertJsonPath('unallocated_iqd', 0);
        $this->assertSame('partially_paid', DB::table('invoices')->value('status'));
        $this->assertSame(2000, $this->as($fm)->getJson('/api/v1/admin/finance/aging')->assertOk()->json('totals.current'));
        DB::table('invoices')->update(['due_date' => now()->subDays(40)->toDateString()]);   // 40 days past due
        $aging = $this->as($fm)->getJson('/api/v1/admin/finance/aging')->assertOk();
        $this->assertSame(2000, $aging->json('totals.d31_60'));
        $this->assertSame(2000, $aging->json('totals.total'));
        $st = $this->orgApi($c, 'GET', '/statement?from='.now()->subYear()->toDateString().'&to='.now()->toDateString())->assertOk();
        $this->assertSame(2000, $st->json('closing_balance_iqd'));
        $this->assertSame(['invoice', 'credit_note', 'collection'], array_column($st->json('entries'), 'type'));
        $csv = $this->get(substr($st->json('csv_url'), strpos($st->json('csv_url'), '/api/')))->assertOk();
        $this->assertStringContainsString('closing_balance', $csv->streamedContent());

        // Overview keeps the two ledgers apart (REQ-BIL-009).
        $o = $this->as($fm)->getJson('/api/v1/admin/finance/overview?period='.$period)->assertOk();
        $this->assertSame(50000, $o->json('worker_wages.approved_iqd'));
        $this->assertSame(7500, $o->json('platform_revenue.commission_earned_iqd'));
        $this->assertSame('paid_directly_between_parties', $o->json('worker_wages.note'));

        // Requester cannot reach admin finance.
        $this->as($token)->getJson('/api/v1/admin/finance/overview')->assertNotFound();   // admin area is hidden from non-staff
    }

    /** AT-39 · REQ-BIL-005, REQ-BIL-006, REQ-BIL-007: over the limit, publishing and booking stop; releasing a reservation frees credit; settlement continues. */
    public function test_credit_limit_blocks_publish_and_booking(): void
    {
        [$org, $token] = $this->verifiedOrg();
        [, $fm] = $this->platformStaff('finance_manager');
        $this->as($fm)->putJson("/api/v1/admin/finance/credit-limits/{$org}", ['limit_iqd' => 5000, 'policy' => 'block_publish_and_confirm', 'reason' => 'pilot limit'])->assertOk()
            ->assertJsonPath('available_iqd', 5000);
        $id = $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/tasks", $this->taskPayload(['required_workers' => 2]))->assertCreated()->json('id');
        $this->as($token, 'org:'.$org)->postJson("/api/v1/organizations/{$org}/tasks/{$id}/publish")->assertStatus(422)
            ->assertJsonPath('code', 'credit.limit_exceeded')->assertJsonPath('required_iqd', 7500);

        $this->as($fm)->putJson("/api/v1/admin/finance/credit-limits/{$org}", ['limit_iqd' => 5000, 'policy' => 'block_confirm', 'reason' => 'allow publishing'])->assertOk();
        $this->as($token, 'org:'.$org)->postJson("/api/v1/organizations/{$org}/tasks/{$id}/publish")->assertOk();
        [$w1] = $this->verifiedWorker();
        [$w2] = $this->verifiedWorker();
        $a1 = $this->book($w1, $id)->assertCreated()->json('id');
        $this->book($w2, $id)->assertStatus(422)->assertJsonPath('code', 'credit.limit_exceeded')->assertJsonPath('available_iqd', 1250);
        $this->assertSame(1, DB::table('assignments')->count());   // the failed booking rolled back completely
        $this->as($token, 'org:'.$org)->getJson("/api/v1/organizations/{$org}/finance/summary")->assertOk()->assertJsonPath('credit.reserved_iqd', 3750);

        // The first worker cancels → reservation released → the second can book.
        $this->as($w1, 'worker')->withHeaders($this->key())->postJson("/api/v1/me/assignments/{$a1}/cancel", ['reason' => 'ظرف طارئ'])->assertOk();
        $this->book($w2, $id)->assertCreated();
        $this->assertSame(['released', 'reserved'], DB::table('credit_reservations')->orderBy('id')->pluck('status')->all());

        // History is kept and audited.
        $this->assertSame(2, DB::table('credit_limit_history')->where('organization_id', DB::table('organizations')->where('ulid', $org)->value('id'))->count());
        $this->assertSame(2, DB::table('audit_events')->where('action', 'finance.credit_limit_set')->count());
    }

    private function snap(string $assignment): array
    {
        $s = DB::table('commission_snapshots as s')->join('assignments as a', 'a.id', '=', 's.assignment_id')->where('a.ulid', $assignment)->first();

        return [$s->rule_type, (int) $s->computed_iqd];
    }

    private function bookedFor(string $org, string $token): array
    {
        $task = $this->publishedTask($org, $token);
        [$w] = $this->verifiedWorker();
        $assignment = $this->book($w, $task)->assertCreated()->json('id');
        $starts = Carbon::parse(DB::table('tasks')->where('ulid', $task)->value('starts_at'), 'UTC');

        return compact('org', 'token', 'task', 'assignment', 'starts') + ['worker' => $w];
    }
}
