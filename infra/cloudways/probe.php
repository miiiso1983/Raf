<?php

// Staging diagnosis: replays one GET API request inside the application as the first member of an organization,
// without going through the web server. Prints status and the start of the body. A temporary token is removed after.
// Usage: php probe.php <app_dir> <org_ulid> <path, e.g. /api/v1/organizations/{org}>

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

[$_, $dir, $org, $path] = $argv + [null, null, null, null];
require $dir.'/vendor/autoload.php';
$app = require $dir.'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$orgId = DB::table('organizations')->where('ulid', $org)->value('id');
$userId = DB::table('organization_memberships')->where('organization_id', $orgId)->orderBy('id')->value('user_id');
if (! $userId) {
    exit("organization or member not found\n");
}
$user = App\Models\User::find($userId);
$token = $user->createToken('probe', ['web']);
try {
    $req = Request::create(str_replace('{org}', $org, $path), 'GET', server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token->plainTextToken, 'HTTP_X_RAFGO_CONTEXT' => 'organization:'.$org, 'HTTPS' => 'on']);
    $res = $kernel->handle($req);
    echo 'status '.$res->getStatusCode()."\n".substr((string) $res->getContent(), 0, 1500)."\n";
} catch (Throwable $e) {
    echo 'exception '.get_class($e).': '.$e->getMessage()."\n".$e->getFile().':'.$e->getLine()."\n";
} finally {
    $token->accessToken->delete();
}
