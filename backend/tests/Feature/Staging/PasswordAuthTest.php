<?php

namespace Tests\Feature\Staging;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** ADR-060: username/e-mail + password sign-in with e-mail confirmation at sign-up. */
class PasswordAuthTest extends TestCase
{
    use RefreshDatabase;

    private array $device = ['device_uid' => 'web-test-1', 'platform' => 'web'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Mail::fake();
    }

    private function register(array $over = []): TestResponse
    {
        return $this->postJson('/api/v1/auth/register', $over + [
            'full_name' => 'مصطفى', 'username' => 'Mustafa_1', 'email' => 'Owner@Example.com', 'phone' => '07701112233',
            'password' => 'Secret123', 'password_confirmation' => 'Secret123',
        ]);
    }

    private function code(string $email): string
    {
        return Cache::get('testing.last_email_code.'.$email);
    }

    public function test_sign_up_confirm_then_sign_in_by_username_or_email(): void
    {
        $this->register()->assertStatus(202)->assertJsonPath('email', 'owner@example.com');
        $this->postJson('/api/v1/auth/login', ['login' => 'mustafa_1', 'password' => 'Secret123', 'device' => $this->device])
            ->assertStatus(403)->assertJsonPath('code', 'auth.email_unverified')->assertJsonPath('email', 'owner@example.com');

        $this->travel(2)->minutes();
        $token = $this->postJson('/api/v1/auth/register/verify', ['email' => 'owner@example.com', 'code' => $this->code('owner@example.com'), 'device' => $this->device])
            ->assertCreated()->json('token');
        $this->withToken($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('email', 'owner@example.com');

        $this->postJson('/api/v1/auth/login', ['login' => 'MUSTAFA_1', 'password' => 'Secret123', 'device' => $this->device])->assertOk()->assertJsonStructure(['token']);
        $this->postJson('/api/v1/auth/login', ['login' => 'owner@example.com', 'password' => 'Secret123', 'device' => ['device_uid' => 'web-2', 'platform' => 'web']])->assertOk();
        $this->assertDatabaseHas('users', ['username' => 'mustafa_1', 'phone_e164' => '+9647701112233']);
        $this->assertNull(DB::table('email_codes')->whereNull('consumed_at')->where('purpose', 'register')->where('expires_at', '>', now())->value('id'));
    }

    public function test_email_registered_company_can_create_its_organization_without_a_phone_code(): void
    {
        $this->register(['account_type' => 'company'])->assertStatus(202);
        $token = $this->postJson('/api/v1/auth/register/verify', ['email' => 'owner@example.com', 'code' => $this->code('owner@example.com'), 'device' => $this->device])
            ->assertCreated()->json('token');
        $this->withToken($token)->postJson('/api/v1/organizations', [
            'type' => 'fmcg_company', 'legal_name' => 'Email Co', 'trade_name' => ['ar' => 'شركة البريد'],
            'registration_number' => 'REG-9', 'address' => 'Baghdad', 'governorate_code' => 'BGD',
        ])->assertCreated();
        $this->assertDatabaseHas('organizations', ['legal_name' => 'Email Co']);
    }

    public function test_wrong_password_is_generic_and_rate_limited(): void
    {
        $this->register();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['login' => 'mustafa_1', 'password' => 'Nope12345', 'device' => $this->device])->assertStatus(422)->assertJsonPath('code', 'auth.bad_credentials');
        }
        $this->postJson('/api/v1/auth/login', ['login' => 'mustafa_1', 'password' => 'Secret123', 'device' => $this->device])->assertStatus(429);
        $this->postJson('/api/v1/auth/login', ['login' => 'nobody', 'password' => 'Secret123', 'device' => $this->device])->assertStatus(422)->assertJsonPath('code', 'auth.bad_credentials');
    }

    public function test_confirmed_email_username_and_phone_cannot_be_taken_again(): void
    {
        $this->register();
        $this->travel(2)->minutes();
        $this->postJson('/api/v1/auth/register/verify', ['email' => 'owner@example.com', 'code' => $this->code('owner@example.com'), 'device' => $this->device])->assertCreated();
        $this->register()->assertStatus(422)->assertJsonPath('code', 'auth.email_taken');
        $this->register(['email' => 'b@example.com'])->assertStatus(422)->assertJsonPath('code', 'auth.username_taken');
        $this->register(['email' => 'b@example.com', 'username' => 'other'])->assertStatus(422)->assertJsonPath('code', 'auth.phone_taken');
        $this->register(['email' => 'c@example.com', 'username' => 'other', 'phone' => '07701112299', 'password' => 'short', 'password_confirmation' => 'short'])->assertStatus(422);
    }

    public function test_forgot_and_reset_password_signs_out_everywhere(): void
    {
        $this->register();
        $this->travel(2)->minutes();
        $token = $this->postJson('/api/v1/auth/register/verify', ['email' => 'owner@example.com', 'code' => $this->code('owner@example.com'), 'device' => $this->device])->json('token');
        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'unknown@example.com'])->assertStatus(202);
        $this->travel(2)->minutes();
        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'owner@example.com'])->assertStatus(202);
        $this->postJson('/api/v1/auth/password/reset', ['email' => 'owner@example.com', 'code' => '000000', 'password' => 'NewPass99', 'password_confirmation' => 'NewPass99'])
            ->assertStatus(422);
        $this->postJson('/api/v1/auth/password/reset', ['email' => 'owner@example.com', 'code' => $this->code('owner@example.com'), 'password' => 'NewPass99', 'password_confirmation' => 'NewPass99'])
            ->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', ['login' => 'mustafa_1', 'password' => 'NewPass99', 'device' => $this->device])->assertOk();
    }

    public function test_phone_code_sign_in_still_works(): void
    {
        $this->postJson('/api/v1/auth/otp/request', ['phone' => '07701112244', 'purpose' => 'login'])->assertStatus(202);
        $this->postJson('/api/v1/auth/otp/verify', ['phone' => '07701112244', 'code' => Cache::get('testing.last_otp.+9647701112244'), 'device' => $this->device])->assertCreated();
    }

    public function test_phone_account_sets_username_email_and_password(): void
    {
        $this->postJson('/api/v1/auth/otp/request', ['phone' => '07701112255', 'purpose' => 'login'])->assertStatus(202);
        $token = $this->postJson('/api/v1/auth/otp/verify', ['phone' => '07701112255', 'code' => Cache::get('testing.last_otp.+9647701112255'), 'device' => $this->device])->json('token');
        $this->withToken($token)->getJson('/api/v1/me')->assertJsonPath('has_password', false)->assertJsonPath('username', null);

        $body = ['username' => 'Boss', 'email' => 'boss@example.com', 'password' => 'Secret123', 'password_confirmation' => 'Secret123'];
        $this->withToken($token)->postJson('/api/v1/me/credentials', $body)->assertStatus(202)->assertJsonPath('status', 'code_sent');
        $this->postJson('/api/v1/auth/login', ['login' => 'boss', 'password' => 'Secret123', 'device' => $this->device])->assertStatus(403);
        $this->withToken($token)->postJson('/api/v1/me/credentials/verify', ['code' => '000000'])->assertStatus(422);
        $this->withToken($token)->postJson('/api/v1/me/credentials/verify', ['code' => $this->code('boss@example.com')])
            ->assertOk()->assertJsonPath('user.email_verified', true)->assertJsonPath('user.has_password', true)->assertJsonPath('user.username', 'boss');
        $this->postJson('/api/v1/auth/login', ['login' => 'boss', 'password' => 'Secret123', 'device' => ['device_uid' => 'web-9', 'platform' => 'web']])->assertOk();

        // Changing it later needs the current password.
        $this->withToken($token)->postJson('/api/v1/me/credentials', ['password' => 'Other1234', 'password_confirmation' => 'Other1234'] + $body)->assertStatus(422);
        $this->withToken($token)->postJson('/api/v1/me/credentials', ['current_password' => 'Secret123', 'password' => 'Other1234', 'password_confirmation' => 'Other1234'] + $body)
            ->assertOk()->assertJsonPath('status', 'saved');
    }

    public function test_mail_failure_answers_503_and_drops_the_code(): void
    {
        Mail::shouldReceive('raw')->andThrow(new \RuntimeException('smtp down'));
        $this->register()->assertStatus(503)->assertJsonPath('code', 'auth.email_unavailable');
        $this->assertSame(0, DB::table('email_codes')->count());
    }
}
