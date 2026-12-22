<?php

namespace Tests\Feature\Phase1;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Enterprise\Http\Middleware\ApiKeyAuth;
use App\Modules\Settings\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Scenarios: REQ-SET-001 REQ-SET-002 REQ-SET-003 REQ-FIN-006 REQ-AUD-001 REQ-ASG-013 AT-53 AT-54 AT-60 */
class PlatformKernelTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_seeded_with_approved_and_proposed_status(): void
    {
        $s = app(Settings::class);
        $this->assertSame(20, $s->get('attendance.geofence_radius_m'));
        $this->assertSame('15.0000', $s->get('commission.default_rate_pct'));
        $this->assertSame('approved', DB::table('settings')->where('key', 'attendance.geofence_radius_m')->value('status'));
        $this->assertSame('proposed', DB::table('settings')->where('key', 'commission.default_rate_pct')->value('status'));
        $this->expectException(\LogicException::class);
        $s->get('commission.made_up_policy'); // no code defaults for business policies
    }

    public function test_settings_change_is_versioned_audited_and_permissioned(): void
    {
        [, $finance] = $this->platformStaff('finance_manager');
        [, $ops] = $this->platformStaff('platform_operations_manager');
        $this->as($ops)->patchJson('/api/v1/admin/settings/commission.default_rate_pct', ['value' => '12.5000', 'reason' => 'pilot pricing'])->assertForbidden();
        $this->as($finance)->patchJson('/api/v1/admin/settings/commission.default_rate_pct', ['value' => '12.5000', 'reason' => 'pilot pricing'])
            ->assertOk()->assertJsonPath('value', '12.5000')->assertJsonPath('version', 2);
        $this->as($finance)->patchJson('/api/v1/admin/settings/commission.default_rate_pct', ['value' => 12.5, 'reason' => 'float not allowed'])->assertStatus(422)->assertJsonPath('code', 'settings.invalid_type');
        $this->as($finance)->patchJson('/api/v1/admin/settings/attendance.geofence_radius_m', ['value' => 30, 'reason' => 'non-financial'])->assertForbidden();
        $this->assertDatabaseHas('settings_history', ['key' => 'commission.default_rate_pct', 'version' => 2, 'reason' => 'pilot pricing']);
        $this->assertDatabaseHas('audit_events', ['action' => 'settings.updated']);
    }

    public function test_wallet_and_money_transfer_cannot_be_enabled(): void
    {
        [, $admin] = $this->platformStaff('super_admin');
        foreach (['features.wallet', 'features.money_transfer'] as $flag) {
            $this->as($admin)->patchJson("/api/v1/admin/settings/{$flag}", ['value' => true, 'reason' => 'try to enable'])->assertStatus(422)->assertJsonPath('code', 'settings.locked_by_policy');
            $this->assertFalse(app(Settings::class)->enabled($flag));
        }
    }

    public function test_no_wallet_or_transfer_code_paths_exist(): void
    {
        $offenders = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path('Modules')));
        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'php' && preg_match('/\b(class|function)\s+\w*(Wallet|Escrow|Payout|Withdraw)\w*/i', file_get_contents($file))) {
                $offenders[] = $file->getPathname();
            }
        }
        $this->assertSame([], $offenders, 'Release 1 must not implement wallets, escrow, payouts or withdrawals (MDP §4).');
    }

    public function test_audit_chain_verifies_and_detects_tampering(): void
    {
        $audit = app(AuditLogger::class);
        for ($i = 0; $i < 5; $i++) {
            $audit->record('test.event', null, null, ['i' => $i]);
        }
        $this->artisan('rafgo:audit:verify')->assertExitCode(0);
        $id = DB::table('audit_events')->orderBy('id')->skip(2)->value('id');
        DB::table('audit_events')->where('id', $id)->update(['after' => json_encode(['i' => 999])]);
        $result = $audit->verifyChain();
        $this->assertFalse($result['ok']);
        $this->assertSame($id, $result['broken_at']);
        $this->artisan('rafgo:audit:verify')->assertExitCode(1);
    }

    public function test_idempotency_replays_and_rejects_key_reuse(): void
    {
        Route::middleware(['api', 'auth:sanctum', 'idempotent'])->post('/api/v1/_test/echo', fn () => response()->json(['n' => DB::table('audit_events')->insertGetId([
            'ulid' => (string) Str::ulid(), 'occurred_at' => now(), 'actor_type' => 'system', 'action' => 'test', 'prev_hash' => str_repeat('0', 64), 'hash' => bin2hex(random_bytes(32)),
        ])], 201));
        [, $token] = $this->loginViaOtp();
        $key = '11111111-2222-3333-4444-555555555555';
        $first = $this->as($token)->withHeader('Idempotency-Key', $key)->postJson('/api/v1/_test/echo', ['a' => 1])->assertCreated();
        $again = $this->as($token)->withHeader('Idempotency-Key', $key)->postJson('/api/v1/_test/echo', ['a' => 1])->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json('n'), $again->json('n'));
        $this->as($token)->withHeader('Idempotency-Key', $key)->postJson('/api/v1/_test/echo', ['a' => 2])->assertStatus(422)->assertJsonPath('code', 'idempotency.key_reused');
        $this->as($token)->postJson('/api/v1/_test/echo', ['a' => 1])->assertStatus(400)->assertJsonPath('code', 'idempotency.key_required');
    }

    public function test_every_api_route_requires_auth_except_public_ones(): void
    {
        $public = ['api/v1/auth/otp/request', 'api/v1/auth/otp/verify', 'api/v1/auth/register', 'api/v1/auth/register/resend', 'api/v1/auth/register/verify', 'api/v1/auth/login', 'api/v1/auth/password/forgot', 'api/v1/auth/password/reset', 'api/v1/meta/governorates', 'api/v1/meta/skills', 'api/v1/meta/service-types', 'api/v1/public/certificates/{code}'];
        $signedOnly = ['api/v1/evidence/{evidence}/file', 'api/v1/documents/invoices/{invoice}', 'api/v1/documents/statements/{organization}', 'api/v1/documents/reports/{scope}', 'api/v1/documents/shelf-reports/{org}', 'api/v1/files/disputes/{event}', 'api/v1/files/messages/{message}', 'api/v1/files/portfolio/{item}', 'api/v1/email-actions/verification/{case}'];   // authorized by a short-lived URL signature instead of a token
        $apiKeyOnly = ['api/v1/public/products'];   // organization API keys (REQ-PRD-002)
        foreach (Route::getRoutes() as $route) {
            if (in_array($route->uri(), $apiKeyOnly, true)) {
                $this->assertContains(ApiKeyAuth::class.':catalog.read', $route->gatherMiddleware(), $route->uri().' must require an API key');

                continue;
            }
            if (in_array($route->uri(), $signedOnly, true)) {
                $this->assertContains('signed', $route->gatherMiddleware(), $route->uri().' must require a signature');

                continue;
            }
            if (! str_starts_with($route->uri(), 'api/') || in_array($route->uri(), $public, true)) {
                continue;
            }
            $this->assertContains('auth:sanctum', $route->gatherMiddleware(), $route->uri().' must require authentication');
            $this->assertContains('ctx', array_map(fn ($m) => explode(':', $m)[0], $route->gatherMiddleware()), $route->uri().' must resolve context');
        }
    }

    public function test_staff_grant_command_bootstraps_and_revokes_admin_access(): void
    {
        [$user] = $this->loginViaOtp();
        $this->artisan('rafgo:staff:grant', ['phone' => $user->phone_e164, 'role' => 'nope'])->assertFailed();
        $this->artisan('rafgo:staff:grant', ['phone' => $user->phone_e164, 'role' => 'super_admin'])->assertSuccessful();
        $this->artisan('rafgo:staff:grant', ['phone' => $user->phone_e164, 'role' => 'super_admin'])->assertSuccessful();
        $this->assertSame(1, \DB::table('platform_staff_roles')->where('user_id', $user->id)->whereNull('revoked_at')->count());
        $this->assertTrue($user->fresh()->isPlatformStaff());
        $this->artisan('rafgo:staff:grant', ['phone' => $user->phone_e164, 'role' => 'super_admin', '--revoke' => true])->assertSuccessful();
        $this->assertFalse($user->fresh()->isPlatformStaff());
        $this->assertDatabaseHas('audit_events', ['action' => 'platform.staff_revoked']);
    }

    public function test_operator_sets_a_confirmed_sign_in_email(): void
    {
        [$user] = $this->loginViaOtp();
        [$other] = $this->loginViaOtp('07709998877');
        $other->forceFill(['email' => 'taken@example.com'])->save();
        $this->artisan('rafgo:user:set-email', ['phone' => '07000000000', 'email' => 'a@b.iq'])->assertFailed();
        $this->artisan('rafgo:user:set-email', ['phone' => $user->phone_e164, 'email' => 'not-an-email'])->assertFailed();
        $this->artisan('rafgo:user:set-email', ['phone' => $user->phone_e164, 'email' => 'Taken@Example.com'])->assertFailed();
        $this->artisan('rafgo:user:set-email', ['phone' => $user->phone_e164, 'email' => 'Owner@iCloud.com'])->assertSuccessful();
        $this->assertSame('owner@icloud.com', $user->fresh()->email);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertDatabaseHas('audit_events', ['action' => 'user.email_set_by_operator']);
    }

    public function test_reference_data_endpoints_are_public(): void
    {
        $this->getJson('/api/v1/meta/governorates')->assertOk()->assertJsonCount(19, 'data')->assertJsonPath('data.0.code', 'BGD');
        $this->getJson('/api/v1/meta/skills')->assertOk()->assertJsonStructure(['data' => [['key', 'name' => ['ar', 'en']]]]);
    }
}
