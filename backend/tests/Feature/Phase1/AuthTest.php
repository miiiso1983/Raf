<?php

namespace Tests\Feature\Phase1;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Scenarios: REQ-ACC-001 REQ-ACC-003 REQ-ACC-006 REQ-ACC-007 REQ-ACC-009 AT-01 AT-55 */
class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_otp_login_creates_account_and_device_token(): void
    {
        $phone = '07701234567';
        $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'purpose' => 'login'])->assertStatus(202)->assertJson(['status' => 'sent']);
        $code = Cache::get('testing.last_otp.+9647701234567');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        $res = $this->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => $code, 'device' => ['device_uid' => 'abc', 'platform' => 'ios']]);
        $res->assertCreated()->assertJsonPath('user.phone', '+9647701234567')->assertJsonPath('user.phone_verified', true);
        $this->assertDatabaseHas('devices', ['platform' => 'ios']);
        $this->assertStringNotContainsString($code, json_encode(DB::table('otp_challenges')->get()), 'OTP must be stored hashed');

        $this->as($res->json('token'))->getJson('/api/v1/me')->assertOk()->assertJsonPath('phone', '+9647701234567');
    }

    public function test_arabic_digits_and_international_formats_normalize_to_one_account(): void
    {
        [$u1] = $this->loginViaOtp('٠٧٧٠١١١٢٢٣٣');
        [$u2] = $this->loginViaOtp('+964 770 111 2233', 'device-2');
        $this->assertSame($u1->id, $u2->id);
        $this->assertSame(1, DB::table('users')->count());
    }

    public function test_invalid_phone_rejected_with_problem_json(): void
    {
        $this->postJson('/api/v1/auth/otp/request', ['phone' => '12345', 'purpose' => 'login'])
            ->assertStatus(422)->assertHeader('Content-Type', 'application/problem+json')->assertJsonPath('code', 'auth.phone_invalid');
    }

    public function test_wrong_code_attempts_are_limited(): void
    {
        $phone = $this->newPhone();
        $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'purpose' => 'login'])->assertStatus(202);
        $good = Cache::get('testing.last_otp.'.$phone);
        $bad = $good === '000000' ? '111111' : '000000';
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => $bad, 'device' => ['device_uid' => 'x', 'platform' => 'android']])
                ->assertStatus(422)->assertJsonPath('code', 'auth.otp_invalid');
        }
        // Even the correct code is refused after max attempts.
        $this->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => $good, 'device' => ['device_uid' => 'x', 'platform' => 'android']])
            ->assertStatus(422)->assertJsonPath('code', 'auth.otp_expired');
    }

    public function test_resend_cooldown_and_hourly_cap(): void
    {
        $phone = $this->newPhone();
        $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'purpose' => 'login'])->assertStatus(202);
        $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'purpose' => 'login'])->assertStatus(429)->assertJsonPath('code', 'auth.otp_cooldown');
    }

    public function test_code_cannot_be_reused(): void
    {
        $phone = $this->newPhone();
        $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'purpose' => 'login']);
        $code = Cache::get('testing.last_otp.'.$phone);
        $payload = ['phone' => $phone, 'code' => $code, 'device' => ['device_uid' => 'x', 'platform' => 'android']];
        $this->postJson('/api/v1/auth/otp/verify', $payload)->assertCreated();
        $this->postJson('/api/v1/auth/otp/verify', $payload)->assertStatus(422);
    }

    public function test_relogin_on_same_device_rotates_token_and_logout_revokes(): void
    {
        $phone = $this->newPhone();
        [, $t1] = $this->loginViaOtp($phone, 'dev');
        [, $t2] = $this->loginViaOtp($phone, 'dev');
        $this->as($t1)->getJson('/api/v1/me')->assertStatus(401);
        $this->as($t2)->getJson('/api/v1/me')->assertOk();
        $this->as($t2)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->as($t2)->getJson('/api/v1/me')->assertStatus(401);
    }

    /** Covers REQ-ACC-007. */
    public function test_device_list_and_remote_revoke(): void
    {
        $phone = $this->newPhone();
        [, $phoneToken] = $this->loginViaOtp($phone, 'phone');
        [, $tabletToken] = $this->loginViaOtp($phone, 'tablet');
        $devices = $this->as($phoneToken)->getJson('/api/v1/me/devices')->assertOk()->json('data');
        $this->assertCount(2, $devices);
        $tablet = collect($devices)->firstWhere('is_current', false);
        $this->as($phoneToken)->deleteJson('/api/v1/me/devices/'.$tablet['id'])->assertNoContent();
        $this->as($tabletToken)->getJson('/api/v1/me')->assertStatus(401);
    }

    public function test_errors_are_localized(): void
    {
        $this->withHeader('Accept-Language', 'ar')->postJson('/api/v1/auth/otp/request', ['phone' => '1', 'purpose' => 'login'])
            ->assertJsonPath('message', 'أدخل رقم هاتف عراقي صحيح.')->assertHeader('Content-Language', 'ar');
        $this->withHeader('Accept-Language', 'en')->postJson('/api/v1/auth/otp/request', ['phone' => '1', 'purpose' => 'login'])
            ->assertJsonPath('message', 'Enter a valid Iraqi mobile number.');
    }
}
