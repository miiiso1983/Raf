<?php
/**
 * Query budget for core reads (Phase 7 performance, REQ-NFR-003). Runs each read in-process on the smoke dataset and
 * prints the number of SQL queries and the wall time. A read over its budget usually means an N+1 loop.
 * Run: php scripts/perf/query_profile.php            (exit 1 when a read exceeds its query budget)
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__, 2).'/backend';
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['cache.default' => 'array']);

$org = DB::table('organizations')->leftJoin('tasks', 'tasks.organization_id', '=', 'organizations.id')
    ->select('organizations.id', 'organizations.ulid', DB::raw('count(tasks.id) c'))->groupBy('organizations.id', 'organizations.ulid')->orderByDesc('c')->first();
$owner = DB::table('organization_memberships')->where('organization_id', $org->id)->orderBy('id')->value('user_id');
$worker = DB::table('worker_profiles')->leftJoin('assignments', 'assignments.worker_profile_id', '=', 'worker_profiles.id')
    ->select('worker_profiles.user_id', DB::raw('count(assignments.id) c'))->groupBy('worker_profiles.user_id')->orderByDesc('c')->value('user_id');
$staff = DB::table('platform_staff_roles')->orderBy('id')->value('user_id');
$tok = fn ($id, $ab = ['app']) => App\Models\User::find($id)->createToken('perf', $ab)->plainTextToken;
$o = $tok($owner);
$w = $tok($worker);
$a = $tok($staff, ['app', 'admin']);
$task = DB::table('tasks')->where('organization_id', $org->id)->orderByDesc('booked_count')->value('ulid');
$O = '/api/v1/organizations/'.$org->ulid;

// [label, token, context, path, query budget]
$reads = [
    ['worker feed', $w, 'worker', '/api/v1/tasks/feed', 25],
    ['worker bookings', $w, 'worker', '/api/v1/me/assignments', 25],
    ['worker earnings', $w, 'worker', '/api/v1/me/receivables', 25],
    ['worker passport', $w, 'worker', '/api/v1/me/passport', 30],
    ['worker conversations', $w, 'worker', '/api/v1/conversations', 25],
    ['worker notifications', $w, 'worker', '/api/v1/me/notifications', 15],
    ['org tasks', $o, 'org:'.$org->ulid, $O.'/tasks', 25],
    ['org task detail', $o, 'org:'.$org->ulid, $O.'/tasks/'.$task, 30],
    ['org task assignments', $o, 'org:'.$org->ulid, $O.'/tasks/'.$task.'/assignments', 25],
    ['org receivables', $o, 'org:'.$org->ulid, $O.'/receivables', 25],
    ['org invoices', $o, 'org:'.$org->ulid, $O.'/invoices', 20],
    ['org approvals', $o, 'org:'.$org->ulid, $O.'/approvals', 25],
    ['org reports', $o, 'org:'.$org->ulid, $O.'/reports/kpis', 30],
    ['org disputes', $o, 'org:'.$org->ulid, $O.'/disputes', 25],
    ['admin disputes', $a, null, '/api/v1/admin/disputes', 25],
    ['admin risk', $a, null, '/api/v1/admin/risk/signals', 25],
    ['admin verification queue', $a, null, '/api/v1/admin/verification/cases', 25],
];
$over = 0;
printf("%-26s %6s %8s %7s  %s\n", 'read', 'status', 'queries', 'ms', 'budget');
foreach ($reads as [$label, $token, $ctx, $path, $budget]) {
    $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token];
    if ($ctx) {
        $server['HTTP_X_RAFGO_CONTEXT'] = $ctx;
    }
    $app['auth']->forgetGuards();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $t0 = hrtime(true);
    $req = Request::create($path, 'GET', [], [], [], $server);
    $res = $kernel->handle($req);
    $ms = (hrtime(true) - $t0) / 1e6;
    $n = count(DB::getQueryLog());
    DB::disableQueryLog();
    $kernel->terminate($req, $res);
    $flag = $n > $budget ? '  OVER' : '';
    $over += $n > $budget ? 1 : 0;
    printf("%-26s %6d %8d %7.1f  %d%s\n", $label, $res->getStatusCode(), $n, $ms, $budget, $flag);
}
exit($over ? 1 : 0);
