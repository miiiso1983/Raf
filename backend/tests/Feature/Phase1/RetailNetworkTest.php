<?php

namespace Tests\Feature\Phase1;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Scenarios: AT-03 AT-04 AT-05 */
class RetailNetworkTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $over = []): array
    {
        return array_merge(['name' => ['ar' => 'أسواق الرحمة', 'en' => 'Al Rahma Markets'], 'store_type' => 'supermarket',
            'location' => ['lat' => 33.312000, 'lng' => 44.420000], 'governorate_code' => 'BGD', 'district_code' => 'BGD-KRD'], $over);
    }

    /** Covers REQ-RTL-001, REQ-RTL-002, REQ-RTL-003. */
    public function test_org_member_adds_location_with_retail_id(): void
    {
        [$org, , $owner] = $this->createOrg();
        $res = $this->as($owner, 'org:'.$org)->postJson('/api/v1/retail-locations', $this->payload())->assertCreated();
        $this->assertMatchesRegularExpression('/^RG-BGD-[2-9A-HJKMNP-TV-Z]{6}$/', $res->json('retail_code'));
        $res->assertJsonPath('verification_status', 'unverified');
        $this->assertEqualsWithDelta(33.312, $res->json('location.lat'), 1e-6);
        // Lookup by Retail ID works.
        $this->as($owner)->getJson('/api/v1/retail-locations/'.$res->json('retail_code'))->assertOk()->assertJsonPath('id', $res->json('id'));
    }

    /** Covers REQ-RTL-004, REQ-RTL-005. */
    public function test_exact_duplicate_nearby_is_blocked_and_similar_is_suggested(): void
    {
        [$org, , $owner] = $this->createOrg();
        $first = $this->as($owner, 'org:'.$org)->postJson('/api/v1/retail-locations', $this->payload())->assertCreated()->json();

        // Same normalized name, ~10 m away → 409 with existing id.
        $this->as($owner, 'org:'.$org)->postJson('/api/v1/retail-locations', $this->payload(['name' => ['ar' => 'اسواق الرحمه'], 'location' => ['lat' => 33.31209, 'lng' => 44.42000]]))
            ->assertStatus(409)->assertJsonPath('code', 'retail.duplicate')->assertJsonPath('existing.id', $first['id']);

        // Similar name ~50 m away → suggestions, nothing created.
        $res = $this->as($owner, 'org:'.$org)->postJson('/api/v1/retail-locations', $this->payload(['name' => ['ar' => 'اسواق الرحمة الجديدة'], 'location' => ['lat' => 33.31245, 'lng' => 44.42000]]))->assertOk();
        $this->assertSame($first['id'], $res->json('duplicates.0.id'));
        $this->assertSame(1, DB::table('retail_locations')->count());

        // Confirming creates it.
        $this->as($owner, 'org:'.$org)->postJson('/api/v1/retail-locations', $this->payload(['name' => ['ar' => 'اسواق الرحمة الجديدة'], 'location' => ['lat' => 33.31245, 'lng' => 44.42000], 'confirm_new' => true]))->assertCreated();

        // Same name far away (another neighbourhood) is fine.
        $this->as($owner, 'org:'.$org)->postJson('/api/v1/retail-locations', $this->payload(['location' => ['lat' => 33.35, 'lng' => 44.38]]))->assertCreated();
    }

    /** Covers REQ-RTL-003. */
    public function test_worker_can_add_unregistered_market(): void
    {
        [, $token] = $this->loginViaOtp();
        $this->as($token)->putJson('/api/v1/me/worker-profile', [
            'first_name' => 'a', 'father_name' => 'b', 'grandfather_name' => 'c', 'family_name' => 'd', 'birth_date' => '1995-01-01',
            'governorate_code' => 'BGD', 'home_location' => ['lat' => 33.3, 'lng' => 44.4], 'transport_mode' => 'none', 'experience_years' => 0,
        ])->assertCreated();
        $this->as($token, 'worker')->postJson('/api/v1/retail-locations', $this->payload(['name' => ['ar' => 'بقالة أبو علي']]))->assertCreated();
        $this->assertDatabaseHas('retail_locations', ['source' => 'worker', 'verification_status' => 'unverified']);
    }

    /** Covers REQ-RTL-002. */
    public function test_nearby_search(): void
    {
        [$org, , $owner] = $this->createOrg();
        $this->as($owner, 'org:'.$org)->postJson('/api/v1/retail-locations', $this->payload())->assertCreated();
        $this->as($owner, 'org:'.$org)->postJson('/api/v1/retail-locations', $this->payload(['name' => ['ar' => 'هايبر النخيل'], 'location' => ['lat' => 33.40, 'lng' => 44.30]]))->assertCreated();
        $near = $this->as($owner)->getJson('/api/v1/retail-locations?near=33.3121,44.4201&radius_m=500')->assertOk()->json('data');
        $this->assertCount(1, $near);
        $this->assertSame('أسواق الرحمة', $near[0]['name']['ar']);
        $this->assertCount(1, $this->as($owner)->getJson('/api/v1/retail-locations?q='.urlencode('النخيل'))->json('data'));
    }

    /** Covers REQ-RTL-006, REQ-RTL-007. */
    public function test_admin_review_merge_and_claim(): void
    {
        [$org, , $owner] = $this->createOrg('retailer');
        $a = $this->as($owner, 'org:'.$org)->postJson('/api/v1/retail-locations', $this->payload())->json();
        $b = $this->as($owner, 'org:'.$org)->postJson('/api/v1/retail-locations', $this->payload(['name' => ['ar' => 'الرحمة فرع الكرادة'], 'location' => ['lat' => 33.3125, 'lng' => 44.4203], 'confirm_new' => true]))->assertCreated()->json();

        [, $admin] = $this->platformStaff('platform_operations_manager');
        $queue = $this->as($admin)->getJson('/api/v1/admin/retail/queue')->assertOk()->json('data');
        $this->assertCount(2, $queue);
        $this->assertSame($b['id'], collect($queue)->firstWhere('id', $a['id'])['possible_duplicates'][0]['id']);
        $this->as($admin)->postJson('/api/v1/admin/retail/merge', ['survivor_id' => $a['id'], 'merged_id' => $b['id'], 'reason' => 'same store'])->assertOk();
        // Old Retail ID still resolves (to the survivor).
        $this->as($owner)->getJson('/api/v1/retail-locations/'.$b['retail_code'])->assertOk()->assertJsonPath('id', $a['id']);

        $claim = $this->as($owner, 'org:'.$org)->postJson("/api/v1/retail-locations/{$a['id']}/claims", ['evidence_note' => 'Owner licence'])->assertCreated()->json('id');
        $this->as($owner, 'org:'.$org)->postJson("/api/v1/retail-locations/{$a['id']}/claims", ['evidence_note' => 'again'])->assertStatus(409);
        $this->as($admin)->getJson('/api/v1/admin/retail/claims')->assertOk()
            ->assertJsonPath('data.0.id', $claim)->assertJsonPath('data.0.evidence_note', 'Owner licence');
        $this->as($admin)->postJson("/api/v1/admin/retail/claims/{$claim}/decision", ['decision' => 'approved'])->assertOk();
        $this->as($owner)->getJson('/api/v1/retail-locations/'.$a['id'])->assertJsonPath('claimed', true)->assertJsonPath('verification_status', 'verified');
    }
}
