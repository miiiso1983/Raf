<?php
/**
 * Cross-tenant access probe (Phase 7 security audit, REQ-NFR-002, SECURITY_POLICY §3).
 *
 * Calls every API route in-process as an outsider and reports any 2xx answer:
 *  1. organization routes as the owner of another organization, with the victim's child ids under the attacker's own organization;
 *  2. organization routes with the victim's organization id in the path (membership check);
 *  3. admin routes as a non-staff user;
 *  4. worker and shared routes as another worker, with the victim worker's ids.
 *
 * Needs the smoke dataset (run scripts/smoke/business.mjs and admin.mjs first). It writes to that database: never point it at real data.
 * Run: php scripts/security/idor_probe.php            (exit 1 when an unexpected 2xx is found)
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

$root = dirname(__DIR__, 2).'/backend';
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (app()->environment('production')) {
    fwrite(STDERR, "Refusing to run in production.\n");
    exit(2);
}
config(['cache.default' => 'array']);

function call(string $method, string $uri, ?string $token, ?string $ctx, array $body = []): array
{
    global $kernel, $app;
    $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => (string) Str::uuid(), 'REMOTE_ADDR' => '10.9.'.random_int(0, 250).'.'.random_int(1, 250)];
    if ($token) {
        $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
    }
    if ($ctx) {
        $server['HTTP_X_RAFGO_CONTEXT'] = $ctx;
    }
    $req = Request::create('/'.ltrim($uri, '/'), $method, [], [], [], $server, $method === 'GET' ? null : json_encode((object) $body));
    $app['auth']->forgetGuards();
    app('cache')->store('array')->flush();
    $res = $kernel->handle($req);
    $kernel->terminate($req, $res);

    return [$res->getStatusCode(), substr((string) $res->getContent(), 0, 160)];
}

function token(int $userId, array $abilities = ['app']): string
{
    return App\Models\User::find($userId)->createToken('idor-probe', $abilities)->plainTextToken;
}

// ---- Actors ----
$victimOrg = DB::table('organizations')->leftJoin('tasks', 'tasks.organization_id', '=', 'organizations.id')
    ->select('organizations.id', 'organizations.ulid', DB::raw('count(tasks.id) c'))->groupBy('organizations.id', 'organizations.ulid')->orderByDesc('c')->first();
$victimWorker = DB::table('worker_profiles')->leftJoin('assignments', 'assignments.worker_profile_id', '=', 'worker_profiles.id')
    ->select('worker_profiles.id', 'worker_profiles.user_id', DB::raw('count(assignments.id) c'))->groupBy('worker_profiles.id', 'worker_profiles.user_id')->orderByDesc('c')->first();

$phone = '+96477'.random_int(10000000, 99999999);
$attackerId = DB::table('users')->insertGetId(['ulid' => (string) Str::ulid(), 'phone_e164' => $phone, 'phone_verified_at' => now(), 'full_name_ar' => 'مختبر', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
$attacker = token($attackerId);
[$st, $body] = call('POST', '/api/v1/organizations', $attacker, null, ['type' => 'fmcg_company', 'legal_name' => 'Probe Co', 'trade_name' => ['ar' => 'شركة اختبار']]);
$attackerOrg = DB::table('organization_memberships')->where('user_id', $attackerId)->join('organizations', 'organizations.id', '=', 'organization_memberships.organization_id')->value('organizations.ulid');
if (! $attackerOrg) {
    fwrite(STDERR, "Could not create the attacker organization: $st $body\n");
    exit(2);
}
// A second, verified worker.
$w2User = DB::table('users')->insertGetId(['ulid' => (string) Str::ulid(), 'phone_e164' => '+96478'.random_int(10000000, 99999999), 'phone_verified_at' => now(), 'full_name_ar' => 'عامل اختبار', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
$w2 = token($w2User);
call('PUT', '/api/v1/me/worker-profile', $w2, 'worker', ['first_name' => 'سامر', 'father_name' => 'علي', 'grandfather_name' => 'حسن', 'family_name' => 'الكعبي', 'birth_date' => '1998-01-01', 'governorate_code' => 'BGD', 'gender' => 'male']);
DB::table('worker_profiles')->where('user_id', $w2User)->update(['verification_status' => 'verified']);

// ---- Victim ids per route parameter ----
$tables = [
    'organization' => ['organizations'], 'task' => ['tasks'], 'assignment' => ['assignments'], 'dispute' => ['disputes'], 'course' => ['courses'],
    'receivable' => ['worker_receivables'], 'conversation' => ['conversations'], 'case' => ['risk_cases', 'verification_cases'], 'offer' => ['offers'],
    'invoice' => ['invoices'], 'lead' => ['crm_leads'], 'location' => ['retail_locations'], 'approval' => ['approval_requests'], 'campaign' => ['campaigns'],
    'worker' => ['worker_profiles'], 'template' => ['sop_templates'], 'rule' => ['commission_rules'], 'item' => ['portfolio_items'],
    'key' => ['api_keys', 'catalog_api_keys'], 'extension' => ['extension_requests'], 'budget' => ['budgets'], 'member' => ['organization_memberships'],
    'product' => ['products'], 'schedule' => ['task_schedules', 'recurring_schedules', 'schedules'], 'application' => ['applications', 'task_applications'],
    'lesson' => ['course_lessons', 'lessons'], 'writeOff' => ['receivable_write_offs'], 'program' => ['referral_programs'], 'reward' => ['referral_rewards'],
    'referral' => ['referrals'], 'claim' => ['retail_claims', 'claims', 'location_claims'], 'signal' => ['risk_signals'], 'document' => ['verification_documents', 'documents'],
    'evidence' => ['task_evidence'], 'event' => ['dispute_events'], 'message' => ['messages'], 'invitation' => ['invitations', 'organization_invitations'],
    'device' => ['devices', 'user_devices'], 'notification' => ['user_notifications'], 'workflow' => ['approval_workflows'], 'branch' => ['branches'],
    'delegation' => ['approval_delegations', 'delegations'], 'import' => ['imports', 'import_jobs'], 'payment' => ['direct_payment_records'],
];
$schema = DB::connection()->getSchemaBuilder();
$victim = [];
foreach ($tables as $param => $candidates) {
    foreach ($candidates as $t) {
        if (! $schema->hasTable($t)) {
            continue;
        }
        $cols = $schema->getColumnListing($t);
        $q = DB::table($t);
        if ($t === 'organizations') {
            $q->where('id', $victimOrg->id);
        } elseif (in_array('organization_id', $cols, true)) {
            $q->where('organization_id', $victimOrg->id);
        } elseif (in_array('worker_profile_id', $cols, true)) {
            $q->where('worker_profile_id', $victimWorker->id);
        } elseif ($t === 'worker_profiles') {
            $q->where('id', $victimWorker->id);
        } elseif (in_array('user_id', $cols, true)) {
            $q->where('user_id', $victimWorker->user_id);
        }
        // Anything the attackers (created just now) do not own is a victim row.
        $row = $q->orderByDesc('id')->first() ?? DB::table($t)->orderByDesc('id')->first();
        if ($row) {
            $victim[$param] = $row->ulid ?? $row->code ?? $row->id;
            break;
        }
    }
}
$victim['code'] = DB::table('certificates')->value('code') ?? 'X';
$victim['org'] = $victimOrg->ulid;
$victim['scope'] = $victimOrg->ulid;
$victim['kind'] = 'tasks';

// ---- Probe ----
$expectedPublic = [
    // Deliberately reachable by any signed-in user (reviewed): published market tasks, published academy content, public certificate check,
    // own-scope lists where the victim id is ignored, and the caller's own context/notifications.
    'POST api/v1/me/notifications/{notification}/read',  // update is filtered by the caller's user id: no effect on others
    'GET api/v1/retail-locations/{location}',            // shared retail directory (MDP §23); verified store data is not tenant data
    'GET api/v1/public/certificates/{code}',            // public verification; holder name is abbreviated
    'DELETE api/v1/organizations/{organization}/favorites/{worker}', // removes the worker from the caller's own favorites only (idempotent)
    'GET api/v1/organizations/{organization}/imports/templates/{kind}', // {kind} is a template name, not another tenant's id
];
$missingParams = [];
$found = [];
$counts = ['calls' => 0, 'skipped' => 0];
foreach (Route::getRoutes() as $route) {
    $uri = $route->uri();
    if (! str_starts_with($uri, 'api/v1/') || in_array('signed', $route->gatherMiddleware(), true)) {
        continue;
    }
    preg_match_all('/\{(\w+)\??\}/', $uri, $m);
    $params = $m[1];
    if (! $params) {
        continue; // nothing to point at another tenant
    }
    foreach ($route->methods() as $method) {
        if ($method === 'HEAD') {
            continue;
        }
        $runs = [];
        if (str_starts_with($uri, 'api/v1/organizations/{organization}')) {
            $runs[] = ['own org + victim children', $attacker, 'org:'.$attackerOrg, ['organization' => $attackerOrg]];
            $runs[] = ['victim org in path', $attacker, 'org:'.$attackerOrg, []];
        } elseif (str_starts_with($uri, 'api/v1/admin/')) {
            $runs[] = ['non-staff on admin', $attacker, null, []];
        } else {
            $runs[] = ['other worker', $w2, 'worker', []];
        }
        foreach ($runs as [$label, $tok, $ctx, $override]) {
            $path = $uri;
            $missing = false;
            foreach ($params as $p) {
                $v = $override[$p] ?? $victim[$p] ?? null;
                if ($v === null) {
                    $missingParams[$p] = true;
                    $missing = true;
                    break;
                }
                $path = preg_replace('/\{'.$p.'\??\}/', (string) $v, $path);
            }
            if ($missing) {
                $counts['skipped']++;
                continue;
            }
            // Own-org runs only matter when a child id belongs to the victim.
            if ($label === 'own org + victim children' && count($params) === 1) {
                continue;
            }
            [$st, $body] = call($method, $path, $tok, $ctx);
            $counts['calls']++;
            if ($st >= 200 && $st < 300 && ! in_array("$method $uri", $expectedPublic, true)) {
                $found[] = sprintf('%-6s %-70s %s → %d %s', $method, $uri, $label, $st, $body);
            }
        }
    }
}
echo "IDOR probe: {$counts['calls']} calls, {$counts['skipped']} skipped (no victim row for: ".implode(', ', array_keys($missingParams))."), ".count($found)." unexpected 2xx\n";
foreach ($found as $f) {
    echo '  '.$f."\n";
}
exit($found ? 1 : 0);
