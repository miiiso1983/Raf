<?php

namespace App\Modules\Enterprise\Http\Middleware;

use App\Modules\Shared\Support\DomainError;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Organization API keys (REQ-PRD-002): `Bearer <prefix>.<secret>`, constant-time hash compare, scope check. */
class ApiKeyAuth
{
    public function handle(Request $request, Closure $next, string $scope)
    {
        $token = (string) $request->bearerToken();
        [$prefix, $secret] = array_pad(explode('.', $token, 2), 2, '');
        $key = $prefix !== '' ? DB::table('api_keys')->where('prefix', $prefix)->whereNull('revoked_at')->first() : null;
        if (! $key || ! hash_equals($key->secret_hash, hash('sha256', $secret))) {
            throw DomainError::make('auth.unauthenticated', 401);
        }
        if (! in_array($scope, json_decode($key->scopes, true) ?? [], true)) {
            throw DomainError::make('auth.forbidden', 403, ['permission' => $scope]);
        }
        if (! $key->last_used_at || now()->diffInMinutes($key->last_used_at, true) >= 5) {
            DB::table('api_keys')->where('id', $key->id)->update(['last_used_at' => now()]);
        }
        $request->attributes->set('api_org_id', (int) $key->organization_id);

        return $next($request);
    }
}
