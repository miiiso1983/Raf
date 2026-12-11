<?php

namespace Tests;

use App\Models\User;
use App\Modules\Identity\Support\Phone;
use App\Modules\Identity\Support\Totp;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    protected bool $seed = true;

    private static int $phoneSeq = 1000000;

    protected function newPhone(): string
    {
        return '+96477'.str_pad((string) self::$phoneSeq++, 8, '0', STR_PAD_LEFT);
    }

    /** Full OTP login through the real endpoints; returns [user, token]. */
    protected function loginViaOtp(?string $phone = null, ?string $deviceUid = null): array
    {
        $phone ??= $this->newPhone();
        // Each person has their own phone unless a test says otherwise (shared devices are a Risk Center signal).
        $deviceUid ??= 'device-'.Phone::normalize($phone);
        // Each simulated person signs in from their own IP so the per-IP OTP limiter (tested in AuthTest) does not trip.
        $n = self::$phoneSeq;
        $this->withServerVariables(['REMOTE_ADDR' => '10.'.(($n >> 16) & 255).'.'.(($n >> 8) & 255).'.'.($n & 255)]);
        $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'purpose' => 'login'])->assertStatus(202);
        $code = Cache::get('testing.last_otp.'.Phone::normalize($phone));
        $res = $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => $phone, 'code' => $code, 'device' => ['device_uid' => $deviceUid, 'platform' => 'android'],
        ]);
        $res->assertSuccessful();
        DB::table('otp_challenges')->delete(); // keep cooldown out of the way for later logins

        return [User::where('phone_e164', Phone::normalize($phone))->first(), $res->json('token')];
    }

    protected function as(string $token, ?string $context = null): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $headers = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        if ($context) {
            $headers['X-RafGo-Context'] = $context;
        }

        return $this->withHeaders($headers);
    }

    /** Creates an organization through the API; returns [orgUlid, ownerUser, ownerToken]. */
    protected function createOrg(string $type = 'fmcg_company', ?array $owner = null): array
    {
        [$user, $token] = $owner ?? $this->loginViaOtp();
        $res = $this->as($token)->postJson('/api/v1/organizations', [
            'type' => $type, 'legal_name' => 'Test Co '.uniqid(), 'trade_name' => ['ar' => 'شركة تجربة', 'en' => 'Test Co'],
            'registration_number' => 'REG-1', 'address' => 'Baghdad', 'governorate_code' => 'BGD',
        ])->assertCreated();

        return [$res->json('id'), $user, $token];
    }

    protected function createBranch(string $orgUlid, string $token, float $lat = 33.3152, float $lng = 44.3661): string
    {
        return $this->as($token)->postJson("/api/v1/organizations/{$orgUlid}/branches", [
            'name' => ['ar' => 'فرع '.uniqid()], 'location' => ['lat' => $lat, 'lng' => $lng], 'governorate_code' => 'BGD',
        ])->assertCreated()->json('id');
    }

    /** Platform staff with MFA verified; returns [user, adminToken]. */
    protected function platformStaff(string $roleKey = 'super_admin'): array
    {
        [$user, $token] = $this->loginViaOtp();
        DB::table('platform_staff_roles')->insert([
            'user_id' => $user->id, 'role_id' => DB::table('roles')->whereNull('organization_id')->where(['scope_type' => 'platform', 'key' => $roleKey])->value('id'),
            'granted_at' => now(),
        ]);
        $secret = $this->as($token)->postJson('/api/v1/auth/mfa/setup')->assertOk()->json('secret');
        $this->as($token)->postJson('/api/v1/auth/mfa/confirm', ['code' => Totp::code($secret)])->assertOk();
        $admin = $this->as($token)->postJson('/api/v1/auth/mfa/verify', ['code' => Totp::code($secret)])->assertOk()->json('token');

        return [$user->fresh(), $admin];
    }
}
