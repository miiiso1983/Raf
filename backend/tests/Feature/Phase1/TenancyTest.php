<?php

namespace Tests\Feature\Phase1;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Scenarios: REQ-ACC-004 REQ-ACC-005 REQ-RBAC-001 REQ-RBAC-002 REQ-RBAC-004 REQ-RBAC-005 AT-02 AT-03 AT-46 AT-47 AT-52 */
class TenancyTest extends TestCase
{
    use RefreshDatabase;

    /** Covers REQ-TEN-002. */
    public function test_creator_becomes_owner_and_sees_org_context(): void
    {
        [$org, , $token] = $this->createOrg();
        $me = $this->as($token)->getJson('/api/v1/me')->assertOk()->json();
        $ctx = collect($me['contexts'])->firstWhere('key', 'org:'.$org);
        $this->assertNotNull($ctx);
        $this->assertSame('company_owner', $ctx['roles'][0]['role']);
        $this->assertContains('tasks.publish', $ctx['permissions']);
        $this->assertDatabaseHas('audit_events', ['action' => 'organization.created']);
    }

    public function test_branches_store_geo_point_and_list(): void
    {
        [$org, , $token] = $this->createOrg('retail_chain');
        $this->createBranch($org, $token, 33.3, 44.4);
        $list = $this->as($token)->getJson("/api/v1/organizations/{$org}/branches")->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertEqualsWithDelta(33.3, $list[0]['location']['lat'], 0.000001);
        $this->assertEqualsWithDelta(44.4, $list[0]['location']['lng'], 0.000001);
    }

    /** Covers REQ-TEN-004. */
    public function test_cross_tenant_access_returns_404_everywhere(): void
    {
        [$orgA, , $tokenA] = $this->createOrg();
        [$orgB, , $tokenB] = $this->createOrg();
        $branchB = $this->createBranch($orgB, $tokenB);

        $this->as($tokenA)->getJson("/api/v1/organizations/{$orgB}")->assertNotFound();
        $this->as($tokenA)->getJson("/api/v1/organizations/{$orgB}/branches")->assertNotFound();
        $this->as($tokenA)->getJson("/api/v1/organizations/{$orgB}/members")->assertNotFound();
        $this->as($tokenA)->patchJson("/api/v1/organizations/{$orgB}", ['legal_name' => 'hijack'])->assertNotFound();
        // Using my own org in the URL but another org's branch id must not leak either.
        $this->as($tokenA)->patchJson("/api/v1/organizations/{$orgA}/branches/{$branchB}", ['address' => 'x'])->assertNotFound();
        // Forged context header pointing at a foreign org.
        $this->as($tokenA, 'org:'.$orgB)->getJson('/api/v1/me')->assertNotFound();
        // Non-existent org is indistinguishable from a foreign one.
        $this->as($tokenA)->getJson('/api/v1/organizations/01JZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
        $this->assertSame(DB::table('organizations')->where('ulid', $orgB)->value('legal_name') === 'hijack', false);
    }

    /** Covers REQ-TEN-003, REQ-RBAC-002. */
    public function test_invitation_scoped_store_manager_sees_only_own_branch(): void
    {
        [$org, , $owner] = $this->createOrg('retail_chain');
        $b1 = $this->createBranch($org, $owner, 33.30, 44.40);
        $b2 = $this->createBranch($org, $owner, 33.31, 44.41);
        $mgrPhone = $this->newPhone();
        $inv = $this->as($owner)->postJson("/api/v1/organizations/{$org}/invitations", [
            'phone' => $mgrPhone, 'grants' => [['role' => 'store_manager', 'scope_type' => 'branch', 'scope_id' => $b1]],
        ])->assertCreated()->json('id');

        [, $mgr] = $this->loginViaOtp($mgrPhone, 'mgr');
        $this->assertSame($inv, $this->as($mgr)->getJson('/api/v1/me/invitations')->json('data.0.id'));
        $this->as($mgr)->postJson("/api/v1/invitations/{$inv}/accept")->assertOk();
        $this->as($mgr)->postJson("/api/v1/invitations/{$inv}/accept")->assertNotFound(); // single use

        $ids = collect($this->as($mgr)->getJson("/api/v1/organizations/{$org}/branches")->assertOk()->json('data'))->pluck('id');
        $this->assertEquals([$b1], $ids->all());
        $this->as($mgr)->patchJson("/api/v1/organizations/{$org}/branches/{$b2}", ['address' => 'x'])->assertForbidden();
        // Per PERMISSIONS_MATRIX, store managers do not hold branches.manage even for their own branch.
        $this->as($mgr)->patchJson("/api/v1/organizations/{$org}/branches/{$b1}", ['address' => 'ok'])->assertForbidden();
        // Scoped role cannot do org-wide actions.
        $this->as($mgr)->patchJson("/api/v1/organizations/{$org}", ['legal_name' => 'x'])->assertForbidden();
        $this->as($mgr)->getJson("/api/v1/organizations/{$org}/members")->assertForbidden();
    }

    public function test_invitation_cannot_be_accepted_by_other_phone(): void
    {
        [$org, , $owner] = $this->createOrg();
        $inv = $this->as($owner)->postJson("/api/v1/organizations/{$org}/invitations", [
            'phone' => $this->newPhone(), 'grants' => [['role' => 'viewer', 'scope_type' => 'organization']],
        ])->json('id');
        [, $intruder] = $this->loginViaOtp();
        $this->as($intruder)->postJson("/api/v1/invitations/{$inv}/accept")->assertNotFound();
    }

    public function test_viewer_permissions_are_denied_server_side(): void
    {
        [$org, , $owner] = $this->createOrg();
        $phone = $this->newPhone();
        $inv = $this->as($owner)->postJson("/api/v1/organizations/{$org}/invitations", ['phone' => $phone, 'grants' => [['role' => 'viewer', 'scope_type' => 'organization']]])->json('id');
        [, $viewer] = $this->loginViaOtp($phone);
        $this->as($viewer)->postJson("/api/v1/invitations/{$inv}/accept")->assertOk();

        $this->as($viewer)->getJson("/api/v1/organizations/{$org}/branches")->assertOk();
        $this->as($viewer)->postJson("/api/v1/organizations/{$org}/branches", ['name' => ['ar' => 'x'], 'location' => ['lat' => 33.3, 'lng' => 44.3], 'governorate_code' => 'BGD'])->assertForbidden();
        $this->as($viewer)->postJson("/api/v1/organizations/{$org}/invitations", ['phone' => $this->newPhone(), 'grants' => [['role' => 'company_admin', 'scope_type' => 'organization']]])->assertForbidden();
        $this->as($viewer)->postJson("/api/v1/organizations/{$org}/verification/submit")->assertForbidden();
    }

    public function test_no_self_escalation_and_last_owner_protected(): void
    {
        [$org, $ownerUser, $owner] = $this->createOrg();
        $phone = $this->newPhone();
        $inv = $this->as($owner)->postJson("/api/v1/organizations/{$org}/invitations", ['phone' => $phone, 'grants' => [['role' => 'company_admin', 'scope_type' => 'organization']]])->json('id');
        [, $admin] = $this->loginViaOtp($phone);
        $this->as($admin)->postJson("/api/v1/invitations/{$inv}/accept")->assertOk();
        $members = collect($this->as($owner)->getJson("/api/v1/organizations/{$org}/members")->json('data'));
        $adminMember = $members->first(fn ($m) => $m['grants'][0]['role'] === 'company_admin')['id'];
        $ownerMember = $members->first(fn ($m) => $m['grants'][0]['role'] === 'company_owner')['id'];

        // Admin cannot make themself owner, nor grant owner to anyone.
        $this->as($admin)->putJson("/api/v1/organizations/{$org}/members/{$adminMember}/grants", ['grants' => [['role' => 'company_owner', 'scope_type' => 'organization']]])->assertForbidden();
        $this->as($admin)->putJson("/api/v1/organizations/{$org}/members/{$ownerMember}/grants", ['grants' => [['role' => 'viewer', 'scope_type' => 'organization']]])->assertStatus(422)->assertJsonPath('code', 'members.last_owner');
        $this->as($owner)->deleteJson("/api/v1/organizations/{$org}/members/{$ownerMember}")->assertStatus(422);
        $this->assertDatabaseHas('audit_events', ['action' => 'roles.granted']);
    }

    /** Covers REQ-ACC-005. */
    public function test_account_switching_between_orgs_and_worker_context(): void
    {
        $owner = $this->loginViaOtp();
        [$orgA] = $this->createOrg('fmcg_company', $owner);
        [$orgB] = $this->createOrg('retailer', $owner);
        $keys = collect($this->as($owner[1])->getJson('/api/v1/me')->json('contexts'))->pluck('key');
        $this->assertTrue($keys->contains('org:'.$orgA) && $keys->contains('org:'.$orgB));
        $this->as($owner[1], 'org:'.$orgA)->getJson('/api/v1/me')->assertOk();
        $this->as($owner[1], 'org:'.$orgB)->getJson('/api/v1/me')->assertOk();
        $this->as($owner[1], 'worker')->getJson('/api/v1/me')->assertOk();
    }
}
