<?php

namespace Tests\Feature\Phase6;

use App\Modules\Finance\Services\PaymentTrack;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\Memo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Phase4\FinanceHelpers;
use Tests\TestCase;

/** REQ-RAT-004 (ADR-072): workers see the company's rating and payment record before they book. */
class PaymentTrackTest extends TestCase
{
    use FinanceHelpers, RefreshDatabase;

    private function track(int $orgId): array
    {
        Cache::forget("org.payment_track.$orgId");
        Memo::get()->forget('org.payment_track');

        return app(PaymentTrack::class)->forOrganization($orgId);
    }

    /** Copies the real receivable's row so each scenario is a ledger row of the same company. */
    private function receivable(object $base, Carbon $approved, Carbon $due, string $status, array $over = []): int
    {
        $assignment = (array) DB::table('assignments')->find($base->assignment_id);
        unset($assignment['id'], $assignment['active_slot_key'], $assignment['active_task_worker_key']);   // the last two are generated columns
        $assignment = ['ulid' => (string) Str::ulid(), 'status' => 'cancelled'] + $assignment;
        $row = $over + ['ulid' => (string) Str::ulid(), 'assignment_id' => DB::table('assignments')->insertGetId($assignment), 'status' => $status,
            'created_at' => $approved, 'due_at' => $due, 'dispute_open' => false] + (array) $base;
        unset($row['id']);

        return DB::table('worker_receivables')->insertGetId($row);
    }

    private function record(int $rid, Carbon $at, int $userId, ?Carbon $confirmedAt, string $paidOn = '2020-01-01'): void
    {
        $pid = DB::table('direct_payment_records')->insertGetId(['ulid' => (string) Str::ulid(), 'receivable_id' => $rid, 'recorded_by_user_id' => $userId,
            'amount_iqd' => 25000, 'method' => 'cash', 'paid_on' => $paidOn, 'idempotency_key' => (string) Str::uuid(), 'created_at' => $at]);
        if ($confirmedAt) {
            DB::table('payment_confirmations')->insert(['ulid' => (string) Str::ulid(), 'receivable_id' => $rid, 'direct_payment_record_id' => $pid, 'worker_user_id' => $userId,
                'confirmed_amount_iqd' => 25000, 'outcome' => 'confirmed_full', 'idempotency_key' => (string) Str::uuid(), 'created_at' => $confirmedAt]);
        }
    }

    public function test_record_counts_facts_only_and_needs_a_minimum_sample(): void
    {
        $c = $this->approvedWork();
        $base = DB::table('worker_receivables')->first();
        $org = (int) $base->organization_id;
        $user = (int) DB::table('worker_profiles')->where('id', $base->worker_profile_id)->value('user_id');
        $none = fn (int $n) => ['sample' => $n, 'on_time_pct' => null, 'typical_days' => null];
        $this->assertSame($none(0), $this->track($org), 'work that is not due yet says nothing');

        // Real flow: the company pays today; it counts only once the worker confirms.
        $this->pay($c, 25000)->assertCreated();
        $this->assertSame($none(0), $this->track($org));
        $this->workerApi($c, 'POST', "/me/receivables/{$c['receivable']}/confirmations", ['outcome' => 'confirmed_full'])->assertCreated();
        $this->assertSame($none(1), $this->track($org));

        // Recorded after 2 days and on time; the worker confirmed 9 days later, which is not the company's delay.
        $day = now()->subDays(40);
        $this->record($this->receivable($base, $day, $day->copy()->addDays(5), 'paid'), $day->copy()->addDays(2), $user, $day->copy()->addDays(11));
        // Recorded after 6 days, one day late, with a backdated paid_on that must not help.
        $this->record($this->receivable($base, $day, $day->copy()->addDays(5), 'paid'), $day->copy()->addDays(6), $user, $day->copy()->addDays(6));
        $this->assertSame(['sample' => 3, 'on_time_pct' => 66, 'typical_days' => 2], $this->track($org));

        // Not counted: open dispute, waiting for the worker's answer, outside the window.
        $this->receivable($base, $day, $day->copy()->addDay(), 'payment_pending', ['dispute_open' => true]);
        $this->record($this->receivable($base, $day, $day->copy()->addDay(), 'receipt_confirmation_pending'), $day, $user, null);
        $this->receivable($base, now()->subDays(181), now()->subDays(180), 'payment_pending');
        $this->assertSame(3, $this->track($org)['sample']);

        // Unpaid past the due date and written off both count as not paid on time, and can remove the "usual" time.
        $this->receivable($base, $day, $day->copy()->addDay(), 'payment_pending');
        $this->receivable($base, $day, $day->copy()->addDay(), 'written_off');
        $this->receivable($base, $day, $day->copy()->addDay(), 'partially_paid');
        $this->assertSame(['sample' => 6, 'on_time_pct' => 33, 'typical_days' => null], $this->track($org));

        app(Settings::class)->set('trust.payment_min_sample', 7, 'test');
        $this->assertSame($none(6), $this->track($org));
    }

    public function test_a_worker_who_says_not_received_makes_an_overdue_record_count_as_unpaid(): void
    {
        $c = $this->approvedWork();
        $org = (int) DB::table('worker_receivables')->value('organization_id');
        $payment = $this->pay($c, 25000)->assertCreated()->json('payment_id');
        $this->travel(3)->days();
        $this->assertSame(0, $this->track($org)['sample']);
        $this->workerApi($c, 'POST', "/me/receivables/{$c['receivable']}/confirmations", ['outcome' => 'not_received', 'payment_id' => $payment])->assertCreated();
        $this->assertSame(1, $this->track($org)['sample']);
    }

    public function test_feed_and_task_show_rating_and_payment_record(): void
    {
        [$org, $owner] = $this->verifiedOrg();
        [$worker] = $this->verifiedWorker();
        $task = $this->publishedTask($org, $owner);
        $empty = ['average' => null, 'count' => 0];
        $this->as($worker, 'worker')->getJson("/api/v1/tasks/{$task}")->assertOk()->assertJsonPath('organization.rating', $empty)
            ->assertJsonPath('organization.payment', ['sample' => 0, 'on_time_pct' => null, 'typical_days' => null]);
        DB::table('organizations')->where('ulid', $org)->update(['rating_avg' => 4.5, 'rating_count' => 8]);
        $this->as($worker, 'worker')->getJson('/api/v1/tasks/feed')->assertOk()->assertJsonPath('data.0.organization.rating', ['average' => 4.5, 'count' => 8])
            ->assertJsonPath('data.0.organization.payment.sample', 0);
    }

    public function test_migration_adds_the_settings_to_an_already_seeded_server(): void
    {
        DB::table('settings')->whereIn('key', ['trust.payment_window_days', 'trust.payment_min_sample'])->delete();
        app(Settings::class)->set('ratings.window_days', 9, 'owner changed it');
        (require app_path('Modules/Settings/Database/Migrations/2026_12_25_000300_add_payment_track_settings.php'))->up();
        $this->assertSame(3, app(Settings::class)->get('trust.payment_min_sample'));
        $this->assertSame(9, app(Settings::class)->get('ratings.window_days'));
    }
}
