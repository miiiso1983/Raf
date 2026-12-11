<?php

namespace Tests\Feature\Phase5;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Phase4\FinanceHelpers;

trait EnterpriseHelpers
{
    use FinanceHelpers;

    /** Adds an active member with one role grant; returns [token, membershipUlid, membershipId]. */
    protected function member(string $org, string $roleKey, string $scopeType = 'organization', ?int $scopeId = null): array
    {
        [$user, $token] = $this->loginViaOtp();
        $orgId = DB::table('organizations')->where('ulid', $org)->value('id');
        $ulid = (string) Str::ulid();
        $id = DB::table('organization_memberships')->insertGetId(['ulid' => $ulid, 'organization_id' => $orgId, 'user_id' => $user->id, 'status' => 'active',
            'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('users')->where('id', $user->id)->update(['full_name_ar' => 'عضو '.$roleKey]);
        DB::table('membership_roles')->insert(['membership_id' => $id, 'role_id' => DB::table('roles')->whereNull('organization_id')->where(['scope_type' => 'organization', 'key' => $roleKey])->value('id'),
            'scope_type' => $scopeType, 'scope_id' => $scopeId, 'granted_at' => now()]);

        return [$token, $ulid, $id];
    }

    protected function api(string $token, string $org, string $method, string $path, array $body = [])
    {
        return $this->as($token, 'org:'.$org)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->json($method, "/api/v1/organizations/{$org}{$path}", $body);
    }

    protected function draft(string $org, string $token, array $over = []): string
    {
        return $this->api($token, $org, 'POST', '/tasks', $this->taskPayload($over))->assertCreated()->json('id');
    }
}
