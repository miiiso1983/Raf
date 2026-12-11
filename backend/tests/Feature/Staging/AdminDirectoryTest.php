<?php

namespace Tests\Feature\Staging;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Admin directory: registered companies and promoters (owner request, 2026-12-11). */
class AdminDirectoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Mail::fake();
    }

    public function test_companies_and_promoters_are_listed_searchable_and_permissioned(): void
    {
        [$orgId, $owner, $ownerToken] = $this->createOrg();
        $this->createBranch($orgId, $ownerToken);
        [$worker, $workerToken] = $this->loginViaOtp('07701119900');
        $this->as($workerToken)->putJson('/api/v1/me/worker-profile', [
            'first_name' => 'علي', 'father_name' => 'حسن', 'grandfather_name' => 'كاظم', 'family_name' => 'الربيعي',
            'birth_date' => '1999-05-01', 'gender' => 'male', 'governorate_code' => 'BGD', 'home_location' => ['lat' => 33.31, 'lng' => 44.36],
            'transport_mode' => 'motorbike', 'experience_years' => 2, 'skills' => [], 'preferred_areas' => [['governorate_code' => 'BGD']],
        ])->assertSuccessful();
        [$bare] = $this->loginViaOtp('07701119911');
        // Signed up as a company but has not created it yet: not a promoter.
        $this->postJson('/api/v1/auth/register', ['full_name' => 'صاحب شركة', 'username' => 'boss_co', 'email' => 'boss@co.iq', 'phone' => '07701119922',
            'password' => 'Secret123', 'password_confirmation' => 'Secret123', 'account_type' => 'company'])->assertStatus(202);
        $this->assertDatabaseHas('users', ['username' => 'boss_co', 'signup_type' => 'company']);
        [$staff, $admin] = $this->platformStaff('super_admin');
        [, $marketing] = $this->platformStaff('platform_marketing_manager');

        $this->as($marketing)->getJson('/api/v1/admin/organizations')->assertForbidden();
        $this->as($marketing)->getJson('/api/v1/admin/promoters')->assertForbidden();
        $this->as($ownerToken)->getJson('/api/v1/admin/organizations')->assertNotFound(); // non-staff never learn admin routes exist

        $list = $this->as($admin)->getJson('/api/v1/admin/organizations')->assertOk();
        $list->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $orgId)->assertJsonPath('data.0.branches_count', 1)
            ->assertJsonPath('data.0.members_count', 1)->assertJsonPath('data.0.governorate.code', 'BGD');
        $this->assertStringContainsString('****', $list->json('data.0.owner.phone'));
        $this->as($admin)->getJson('/api/v1/admin/organizations?q=nothing-like-this')->assertOk()->assertJsonPath('meta.total', 0);
        $this->as($admin)->getJson("/api/v1/admin/organizations/{$orgId}")->assertOk()
            ->assertJsonPath('members.0.phone', $owner->phone_e164)->assertJsonCount(1, 'branches')->assertJsonPath('tasks.total', 0);

        // Promoters: the worker with a profile and the bare account; never the company owner or platform staff.
        $ids = collect($this->as($admin)->getJson('/api/v1/admin/promoters')->assertOk()->json('data'))->pluck('id');
        $this->assertEqualsCanonicalizing([$worker->ulid, $bare->ulid], $ids->all());
        $this->assertNotContains($owner->ulid, $ids);
        $this->assertNotContains($staff->ulid, $ids);
        $this->as($admin)->getJson('/api/v1/admin/promoters?q=الربيعي')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.name', 'علي حسن كاظم الربيعي')->assertJsonPath('data.0.verification_status', 'profile_incomplete');
        $this->as($admin)->getJson('/api/v1/admin/promoters?q=19911')->assertOk()->assertJsonPath('data.0.id', $bare->ulid);
        $this->as($admin)->getJson('/api/v1/admin/promoters?status=no_profile')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.verification_status', 'no_profile');
        $this->as($admin)->getJson("/api/v1/admin/promoters/{$worker->ulid}")->assertOk()
            ->assertJsonPath('phone', '+9647701119900')->assertJsonPath('profile.transport_mode', 'motorbike');
        $this->as($admin)->getJson("/api/v1/admin/promoters/{$owner->ulid}")->assertNotFound();
        $this->assertSame(0, DB::table('audit_events')->where('action', 'like', 'admin.directory%')->count());
    }
}
