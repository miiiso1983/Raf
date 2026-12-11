<?php

namespace Tests\Feature\Phase1;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Scenarios: REQ-ACC-002 REQ-RBAC-003 REQ-TEN-006 AT-01 AT-02 AT-48 */
class VerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function profilePayload(array $over = []): array
    {
        return array_merge([
            'first_name' => 'علي', 'father_name' => 'حسن', 'grandfather_name' => 'كاظم', 'family_name' => 'الربيعي',
            'birth_date' => now()->subYears(25)->toDateString(), 'governorate_code' => 'BGD', 'district_code' => 'BGD-KRD',
            'home_location' => ['lat' => 33.30123, 'lng' => 44.42345], 'transport_mode' => 'motorbike', 'experience_years' => 3,
            'skills' => ['shelf_merchandising', 'promotion'], 'preferred_areas' => [['governorate_code' => 'BGD', 'district_code' => 'BGD-KRD']],
            'availability' => [['weekday' => 0, 'start' => '09:00', 'end' => '17:00']],
        ], $over);
    }

    private function workerReadyForReview(): array
    {
        [$user, $token] = $this->loginViaOtp();
        $this->as($token)->putJson('/api/v1/me/worker-profile', $this->profilePayload())->assertCreated();
        $this->as($token)->post('/api/v1/me/verification/documents', [
            'doc_type' => 'national_id_front', 'file' => UploadedFile::fake()->image('id.jpg'), 'id_number' => '1990 1234 5678',
        ], ['Accept' => 'application/json'])->assertCreated();

        return [$user, $token];
    }

    /** Covers REQ-VER-001, REQ-VER-006. */
    public function test_worker_full_verification_flow(): void
    {
        [, $token] = $this->workerReadyForReview();
        $me = $this->as($token)->getJson('/api/v1/me/worker-profile')->assertOk();
        $me->assertJsonPath('home_location.lat', 33.30123)->assertJsonPath('skills', ['shelf_merchandising', 'promotion']);
        $this->as($token)->getJson('/api/v1/me/verification')->assertJsonPath('can_book', false);

        $case = $this->as($token)->postJson('/api/v1/me/verification/submit')->assertStatus(202)->assertJsonPath('status', 'verification_pending')->json('case_id');
        // Re-submitting while pending is idempotent.
        $this->assertSame($case, $this->as($token)->postJson('/api/v1/me/verification/submit')->json('case_id'));

        [, $officer] = $this->platformStaff('verification_officer');
        $queue = $this->as($officer)->getJson('/api/v1/admin/verification/cases')->assertOk()->json('data');
        $this->assertSame($case, $queue[0]['id']);
        $detail = $this->as($officer)->getJson("/api/v1/admin/verification/cases/{$case}")->assertOk()->json();
        $this->assertSame(25, $detail['subject']['age']);
        $docId = $detail['documents'][0]['id'];
        $this->as($officer)->get("/api/v1/admin/verification/cases/{$case}/documents/{$docId}")->assertOk();
        $this->assertSame(1, DB::table('document_access_log')->count(), 'every ID view is logged');

        $this->as($officer)->postJson("/api/v1/admin/verification/cases/{$case}/decision", ['decision' => 'rejected'])->assertStatus(422)->assertJsonPath('code', 'verification.reason_required');
        $this->as($officer)->postJson("/api/v1/admin/verification/cases/{$case}/decision", ['decision' => 'verified'])->assertOk()->assertJsonPath('status', 'verified');
        $this->as($token)->getJson('/api/v1/me/verification')->assertJsonPath('status', 'verified')->assertJsonPath('can_book', true);
        $this->assertSame(2, DB::table('verification_events')->count()); // submitted + verified; idempotent resubmit adds nothing
    }

    /** Covers REQ-VER-002. */
    public function test_under_age_worker_cannot_submit(): void
    {
        [, $token] = $this->loginViaOtp();
        $this->as($token)->putJson('/api/v1/me/worker-profile', $this->profilePayload(['birth_date' => now()->subYears(17)->toDateString()]))->assertCreated();
        $this->as($token)->post('/api/v1/me/verification/documents', ['doc_type' => 'passport', 'file' => UploadedFile::fake()->image('p.jpg')], ['Accept' => 'application/json']);
        $this->as($token)->postJson('/api/v1/me/verification/submit')->assertStatus(422)->assertJsonPath('code', 'verification.under_min_age');
    }

    public function test_documents_required_before_submit(): void
    {
        [, $token] = $this->loginViaOtp();
        $this->as($token)->putJson('/api/v1/me/worker-profile', $this->profilePayload())->assertCreated();
        $this->as($token)->postJson('/api/v1/me/verification/submit')->assertStatus(422)->assertJsonPath('code', 'verification.documents_required');
    }

    /** Covers REQ-VER-009. */
    public function test_identity_change_after_verification_returns_to_review(): void
    {
        [$user, $token] = $this->workerReadyForReview();
        $case = $this->as($token)->postJson('/api/v1/me/verification/submit')->json('case_id');
        [, $officer] = $this->platformStaff('verification_officer');
        $this->as($officer)->postJson("/api/v1/admin/verification/cases/{$case}/decision", ['decision' => 'verified'])->assertOk();
        $this->as($token)->putJson('/api/v1/me/worker-profile', $this->profilePayload(['family_name' => 'العبيدي']))->assertOk()->assertJsonPath('verification_status', 'under_review');
    }

    /** Covers REQ-VER-008, REQ-RBAC-003. */
    public function test_admin_surface_hidden_from_non_staff_and_requires_mfa(): void
    {
        [, $token] = $this->loginViaOtp();
        $this->as($token)->getJson('/api/v1/admin/verification/cases')->assertNotFound();

        // Staff without MFA-verified token: 403 mfa.required.
        [$staff, $plain] = $this->loginViaOtp();
        DB::table('platform_staff_roles')->insert(['user_id' => $staff->id, 'role_id' => DB::table('roles')->where(['scope_type' => 'platform', 'key' => 'verification_officer'])->value('id'), 'granted_at' => now()]);
        $this->as($plain)->getJson('/api/v1/admin/verification/cases')->assertForbidden()->assertJsonPath('code', 'mfa.required');
    }

    /** Covers REQ-VER-003, REQ-VER-008. */
    public function test_support_role_cannot_view_id_documents_or_decide(): void
    {
        [, $token] = $this->workerReadyForReview();
        $case = $this->as($token)->postJson('/api/v1/me/verification/submit')->json('case_id');
        [, $auditor] = $this->platformStaff('auditor');
        $detail = $this->as($auditor)->getJson("/api/v1/admin/verification/cases/{$case}")->assertOk()->json();
        $this->assertFalse($detail['documents'][0]['viewable']);
        $this->as($auditor)->get("/api/v1/admin/verification/cases/{$case}/documents/{$detail['documents'][0]['id']}", ['Accept' => 'application/json'])->assertForbidden();
        $this->as($auditor)->postJson("/api/v1/admin/verification/cases/{$case}/decision", ['decision' => 'verified'])->assertForbidden();
        [, $support] = $this->platformStaff('customer_support');
        $this->as($support)->getJson('/api/v1/admin/verification/cases')->assertForbidden();
    }

    /** Covers REQ-VER-003. */
    public function test_id_number_and_home_location_never_leak(): void
    {
        [$user, $token] = $this->workerReadyForReview();
        $doc = DB::table('verification_documents')->first();
        $this->assertNotNull($doc->id_number_hash);
        $this->assertStringNotContainsString('1234', json_encode(DB::table('verification_documents')->get()));
        $this->assertStringNotContainsString('1234 5678', json_encode(DB::table('audit_events')->get()));
        // /me (shared with any context) has no home location or document data.
        $me = json_encode($this->as($token)->getJson('/api/v1/me')->json());
        $this->assertStringNotContainsString('33.30123', $me);
        $this->assertStringNotContainsString('storage_path', $me);
    }

    /** Covers REQ-VER-004, REQ-VER-006. */
    public function test_organization_verification(): void
    {
        [$org, , $owner] = $this->createOrg();
        $case = $this->as($owner)->postJson("/api/v1/organizations/{$org}/verification/submit")->assertStatus(202)->json('case_id');
        [, $officer] = $this->platformStaff('verification_officer');
        $this->as($officer)->postJson("/api/v1/admin/verification/cases/{$case}/decision", ['decision' => 'info_requested', 'reason_code' => 'missing_registration_doc'])->assertOk();
        $this->as($owner)->getJson("/api/v1/organizations/{$org}")->assertJsonPath('verification_status', 'profile_incomplete');
        $this->as($owner)->postJson("/api/v1/organizations/{$org}/verification/submit")->assertStatus(202);
        $this->as($officer)->postJson("/api/v1/admin/verification/cases/{$case}/decision", ['decision' => 'verified'])->assertOk();
        $this->as($owner)->getJson("/api/v1/organizations/{$org}")->assertJsonPath('verification_status', 'verified');
    }

    /** ADR-066: the request is mailed to the RafGo inbox with a signed link; the link page approves it once; members are notified. */
    public function test_organization_request_is_mailed_and_approved_from_the_email_link(): void
    {
        config(['mail.default' => 'array', 'rafgo.verification_inbox' => 'inbox@example.com']);
        [$staffUser] = $this->platformStaff('verification_officer');
        [$org, $ownerUser, $owner] = $this->createOrg();
        $case = $this->as($owner)->postJson("/api/v1/organizations/{$org}/verification/submit")->assertStatus(202)->json('case_id');
        $this->as($owner)->postJson("/api/v1/organizations/{$org}/verification/submit")->assertStatus(202);

        $sent = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent, 'one e-mail per request, not per resubmit');
        $msg = $sent[0]->getOriginalMessage();
        $this->assertSame('inbox@example.com', $msg->getTo()[0]->getAddress());
        $html = $msg->getHtmlBody();
        $this->assertStringContainsString('REG-1', $html);
        $this->assertStringContainsString($ownerUser->phone_e164, $html);
        preg_match('/href="([^"]+email-actions[^"]+)"/', $html, $m);
        $url = html_entity_decode($m[1]);

        $this->get(str_replace('signature=', 'signature=x', $url))->assertForbidden();
        $this->post("/api/v1/email-actions/verification/{$case}")->assertForbidden();
        $this->get($url)->assertOk()->assertSee('REG-1')->assertSee('<form method="post"', false);
        $this->assertSame('verification_pending', DB::table('organizations')->where('ulid', $org)->value('verification_status'), 'opening the link does not approve');

        $this->post($url)->assertOk()->assertSee('تم توثيق الشركة');
        $this->assertSame('verified', DB::table('organizations')->where('ulid', $org)->value('verification_status'));
        $this->assertDatabaseHas('verification_events', ['to_status' => 'verified', 'actor_user_id' => $staffUser->id]);
        $this->assertDatabaseHas('audit_events', ['action' => 'verification.approved_by_email']);
        $this->post($url)->assertOk()->assertSee('مسبقاً');
        $this->as($owner)->getJson('/api/v1/me/notifications')->assertOk()->assertJsonPath('data.0.type', 'verification.verified')->assertJsonPath('meta.unread', 1);

        $this->travel(config('rafgo.verification_link_hours') + 1)->hours();
        $this->get($url)->assertForbidden();
    }

    public function test_officer_cannot_review_own_submission(): void
    {
        [$officerUser, $officer] = $this->platformStaff('verification_officer');
        $res = $this->as($officer)->postJson('/api/v1/organizations', ['type' => 'retailer', 'legal_name' => 'Mine', 'trade_name' => ['ar' => 'لي'], 'registration_number' => 'R', 'address' => 'A']);
        $org = $res->json('id');
        $case = $this->as($officer)->postJson("/api/v1/organizations/{$org}/verification/submit")->json('case_id');
        $this->as($officer)->postJson("/api/v1/admin/verification/cases/{$case}/decision", ['decision' => 'verified'])->assertForbidden()->assertJsonPath('code', 'verification.self_review');
    }
}
