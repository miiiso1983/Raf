<?php

namespace Tests\Feature\Phase2;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Scenarios: AT-15 AT-16 AT-17 AT-37 AT-39
 *
 * Real races: fixtures are committed to MySQL, then a multi-worker PHP server receives truly parallel
 * HTTP requests (curl_multi). No test transaction is wrapped around the requests, so row locks,
 * generated unique keys and the booked_count CHECK constraint are what keep the data correct.
 *
 * @group concurrency
 */
class ConcurrencyTest extends TestCase
{
    use MarketplaceHelpers;

    private const PORT = 8765;

    /** @var resource|null */
    private $server;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh', ['--seed' => true]);
        $this->startServer();
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        $this->artisan('migrate:fresh');
        RefreshDatabaseState::$migrated = false;   // later RefreshDatabase classes rebuild a clean schema
        parent::tearDown();
    }

    /** Covers REQ-ASG-004, REQ-ASG-005. 50 workers race for 5 places. */
    public function test_fifty_workers_racing_for_five_places_never_overbook(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $task = $this->publishedTask($org, $token, ['required_workers' => 5]);
        $workers = [];
        for ($i = 0; $i < 50; $i++) {
            $workers[] = $this->verifiedWorker(33.3128 + $i * 0.0001)[0];
        }
        $hash = $this->as($workers[0], 'worker')->getJson("/api/v1/tasks/{$task}/terms")->json('terms_hash');

        $codes = $this->parallel(array_map(fn ($w) => [$w, "/api/v1/tasks/{$task}/bookings", ['terms_hash' => $hash]], $workers));

        $this->assertSame(5, count(array_filter($codes, fn ($c) => $c === 201)), json_encode(array_count_values($codes)));
        $this->assertEmpty(array_filter($codes, fn ($c) => ! in_array($c, [201, 409, 422], true)), json_encode(array_count_values($codes)));
        $taskId = DB::table('tasks')->where('ulid', $task)->value('id');
        $this->assertSame(5, (int) DB::table('tasks')->where('id', $taskId)->value('booked_count'));
        $this->assertSame('filled', DB::table('tasks')->where('id', $taskId)->value('posting_status'));
        $this->assertSame(5, DB::table('assignments')->where('task_id', $taskId)->where('status', 'active')->count());
        $this->assertSame(5, DB::table('assignments')->where('task_id', $taskId)->where('status', 'active')->distinct()->count('task_slot_id'));
        $this->assertSame(5, DB::table('task_slots')->where('task_id', $taskId)->where('execution_status', 'booked')->count());
        $this->assertSame(5, DB::table('task_terms_snapshots')->count());
    }

    /** Covers REQ-ASG-005, REQ-ASG-013. One worker fires ten parallel bookings with different idempotency keys. */
    public function test_one_worker_parallel_double_booking_creates_one_assignment(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $task = $this->publishedTask($org, $token, ['required_workers' => 5]);
        [$w] = $this->verifiedWorker();
        $hash = $this->as($w, 'worker')->getJson("/api/v1/tasks/{$task}/terms")->json('terms_hash');

        $codes = $this->parallel(array_fill(0, 10, [$w, "/api/v1/tasks/{$task}/bookings", ['terms_hash' => $hash]]));

        $this->assertSame(1, count(array_filter($codes, fn ($c) => $c === 201)), json_encode(array_count_values($codes)));
        $this->assertEmpty(array_filter($codes, fn ($c) => ! in_array($c, [201, 409], true)), json_encode(array_count_values($codes)));
        $this->assertSame(1, DB::table('assignments')->where('status', 'active')->count());
        $this->assertSame(1, (int) DB::table('tasks')->where('ulid', $task)->value('booked_count'));
    }

    /** Covers REQ-ASG-005, REQ-ASG-006. One worker races to book eight overlapping tasks at once. */
    public function test_parallel_bookings_of_overlapping_tasks_leave_no_schedule_overlap(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $tasks = [];
        for ($i = 0; $i < 8; $i++) {
            $tasks[] = $this->publishedTask($org, $token, ['title' => 'مهمة '.$i]);
        }
        [$w] = $this->verifiedWorker();
        $requests = [];
        foreach ($tasks as $t) {
            $requests[] = [$w, "/api/v1/tasks/{$t}/bookings", ['terms_hash' => $this->as($w, 'worker')->getJson("/api/v1/tasks/{$t}/terms")->json('terms_hash')]];
        }

        $codes = $this->parallel($requests);

        $this->assertSame(1, count(array_filter($codes, fn ($c) => $c === 201)), json_encode(array_count_values($codes)));
        $this->assertEmpty(array_filter($codes, fn ($c) => ! in_array($c, [201, 409], true)), json_encode(array_count_values($codes)));
        $this->assertSame(1, DB::table('assignments')->where('status', 'active')->count());
        $this->assertSame(1, (int) DB::table('tasks')->sum('booked_count'));
    }

    /** Covers REQ-BIL-005, REQ-BIL-006 (AT-39). Ten bookings race for a credit limit that fits three commissions. */
    public function test_parallel_bookings_never_exceed_the_credit_limit(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $tasks = [];
        for ($i = 0; $i < 10; $i++) {
            $tasks[] = $this->publishedTask($org, $token, ['title' => 'مهمة '.$i, 'starts_at' => now()->addDays(2 + $i)->setTime(9, 0)->toIso8601String(), 'ends_at' => now()->addDays(2 + $i)->setTime(13, 0)->toIso8601String()]);
        }
        $orgId = DB::table('organizations')->where('ulid', $org)->value('id');
        DB::table('credit_limits')->updateOrInsert(['organization_id' => $orgId], ['limit_iqd' => 3 * 3750, 'policy' => 'block_confirm', 'created_at' => now(), 'updated_at' => now()]);
        $requests = [];
        foreach ($tasks as $i => $t) {
            $w = $this->verifiedWorker(33.3128 + $i * 0.0001)[0];
            $requests[] = [$w, "/api/v1/tasks/{$t}/bookings", ['terms_hash' => $this->as($w, 'worker')->getJson("/api/v1/tasks/{$t}/terms")->json('terms_hash')]];
        }

        $codes = $this->parallel($requests);

        $this->assertSame(3, count(array_filter($codes, fn ($c) => $c === 201)), json_encode(array_count_values($codes)));
        $this->assertSame(7, count(array_filter($codes, fn ($c) => $c === 422)), json_encode(array_count_values($codes)));
        $this->assertSame(3, DB::table('assignments')->where('status', 'active')->count());
        $this->assertSame(3 * 3750, (int) DB::table('credit_reservations')->where('status', 'reserved')->sum('amount_iqd'));
    }

    /** Covers REQ-CMP-003 (AT-40): ten parallel bookings against a blocking budget that fits three; the ledger never overspends. */
    public function test_parallel_bookings_never_exceed_a_blocking_budget(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $tasks = [];
        for ($i = 0; $i < 10; $i++) {
            $tasks[] = $this->publishedTask($org, $token, ['title' => 'مهمة '.$i, 'starts_at' => now()->addDays(2 + $i)->setTime(9, 0)->toIso8601String(), 'ends_at' => now()->addDays(2 + $i)->setTime(13, 0)->toIso8601String()]);
        }
        $orgId = DB::table('organizations')->where('ulid', $org)->value('id');
        $membership = DB::table('organization_memberships')->where('organization_id', $orgId)->value('id');
        $budget = DB::table('budgets')->insertGetId(['ulid' => (string) Str::ulid(), 'organization_id' => $orgId, 'name' => 'Tight', 'scope_type' => 'organization',
            'period_start' => now()->toDateString(), 'period_end' => now()->addMonth()->toDateString(), 'allocated_iqd' => 3 * 25000, 'enforcement' => 'block',
            'created_by_membership_id' => $membership, 'created_at' => now(), 'updated_at' => now()]);
        $requests = [];
        foreach ($tasks as $i => $t) {
            $w = $this->verifiedWorker(33.3128 + $i * 0.0001)[0];
            $requests[] = [$w, "/api/v1/tasks/{$t}/bookings", ['terms_hash' => $this->as($w, 'worker')->getJson("/api/v1/tasks/{$t}/terms")->json('terms_hash')]];
        }

        $codes = $this->parallel($requests);

        $this->assertSame(3, count(array_filter($codes, fn ($c) => $c === 201)), json_encode(array_count_values($codes)));
        $this->assertSame(7, count(array_filter($codes, fn ($c) => $c === 422)), json_encode(array_count_values($codes)));
        $this->assertSame(3 * 25000, (int) DB::table('budget_entries')->where(['budget_id' => $budget, 'bucket_to' => 'reserved'])->sum('amount_iqd'));
        $this->assertSame(3, DB::table('assignments')->where('status', 'active')->count());
    }

    /** Covers REQ-BIL-008 (AT-37). Six billing runs for the same month start at the same moment: one invoice per organization, no duplicate lines. */
    public function test_parallel_billing_runs_issue_each_invoice_once(): void
    {
        $orgs = [];
        for ($o = 0; $o < 3; $o++) {
            [$org, $token] = $this->verifiedOrg();
            $orgs[] = $org;
            for ($i = 0; $i < 2; $i++) {
                $task = $this->publishedTask($org, $token);
                [$w] = $this->verifiedWorker(33.3128 + ($o * 2 + $i) * 0.0001);
                $assignment = $this->book($w, $task)->assertCreated()->json('id');
                $a = DB::table('assignments')->where('ulid', $assignment)->first();
                $snap = DB::table('commission_snapshots')->where('assignment_id', $a->id)->first();
                DB::table('commission_records')->insert(['ulid' => (string) Str::ulid(), 'task_slot_id' => $a->task_slot_id, 'assignment_id' => $a->id,
                    'organization_id' => $snap->organization_id, 'kind' => 'task', 'source_key' => 'assignment:'.$a->id, 'base_iqd' => $snap->base_iqd,
                    'rate_pct' => $snap->rate_pct, 'amount_iqd' => $snap->computed_iqd, 'payer_model' => 'requester', 'earned_at' => now()->subMonth(), 'period' => '2026-11', 'created_at' => now()]);
            }
        }
        $env = array_merge(getenv(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'rafgo_test', 'DB_URL' => '', 'CACHE_STORE' => 'array']);
        $procs = [];
        for ($i = 0; $i < 6; $i++) {
            $procs[] = proc_open([PHP_BINARY, base_path('artisan'), 'rafgo:billing:run', '2026-11'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i], base_path(), $env);
        }
        $created = 0;
        foreach ($procs as $i => $p) {
            $out = stream_get_contents($pipes[$i][1]).stream_get_contents($pipes[$i][2]);
            $this->assertSame(0, proc_close($p), $out);
            $created += (int) (json_decode(trim($out), true)['invoices_created'] ?? 0);
        }

        $this->assertSame(3, $created);
        $this->assertSame(3, DB::table('invoices')->count());
        $this->assertSame(6, DB::table('invoice_lines')->count());
        $this->assertSame(0, DB::table('commission_records')->whereNull('invoice_line_id')->count());
        $this->assertSame(['RG-INV-202611-000001', 'RG-INV-202611-000002', 'RG-INV-202611-000003'], DB::table('invoices')->orderBy('number')->pluck('number')->all());
    }

    private function startServer(): void
    {
        $env = array_merge(getenv(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'rafgo_test', 'DB_URL' => '',
            'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'array', 'PHP_CLI_SERVER_WORKERS' => '24',
        ]);
        $cmd = [PHP_BINARY, '-S', '127.0.0.1:'.self::PORT, base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')];
        $this->server = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, public_path(), $env);
        for ($i = 0; $i < 100; $i++) {
            if (@fsockopen('127.0.0.1', self::PORT)) {
                return;
            }
            usleep(100_000);
        }
        $this->fail('PHP server did not start');
    }

    /** @param  list<array{0:string,1:string,2:array}>  $requests  [token, path, body] @return list<int> status codes */
    private function parallel(array $requests): array
    {
        $mh = curl_multi_init();
        $handles = [];
        foreach ($requests as [$token, $path, $body]) {
            $ch = curl_init('http://127.0.0.1:'.self::PORT.$path);
            curl_setopt_array($ch, [
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer '.$token, 'Accept: application/json', 'Content-Type: application/json',
                    'X-RafGo-Context: worker', 'Idempotency-Key: '.Str::uuid(),
                ],
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[] = $ch;
        }
        do {
            curl_multi_exec($mh, $running);
            curl_multi_select($mh, 0.05);
        } while ($running > 0);

        $codes = [];
        foreach ($handles as $ch) {
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($code >= 500 || $code === 0) {
                fwrite(STDERR, "\n{$code}: ".substr((string) curl_multi_getcontent($ch), 0, 600)."\n");
            }
            $codes[] = $code;
            curl_multi_remove_handle($mh, $ch);
        }
        curl_multi_close($mh);

        return $codes;
    }
}
