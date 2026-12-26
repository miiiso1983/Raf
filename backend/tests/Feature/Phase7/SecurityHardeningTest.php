<?php

namespace Tests\Feature\Phase7;

use App\Models\User;
use App\Modules\Shared\Support\Csv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Phase 7 security audit: response headers and token lifetime (SECURITY_POLICY §5, ADR-056, REQ-NFR-001). */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_api_answer_carries_security_headers(): void
    {
        foreach ([$this->getJson('/api/v1/health'), $this->getJson('/api/v1/me'), $this->postJson('/api/v1/auth/otp/request', ['phone' => 'x'])] as $res) {
            $res->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('X-Frame-Options', 'DENY')
                ->assertHeader('Referrer-Policy', 'no-referrer')
                ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'");
            $this->assertFalse($res->headers->has('Strict-Transport-Security'), 'HSTS only over HTTPS');
        }
        // Files and pages (signed evidence, printable documents) may be shown by the web apps on another site.
        $this->get('/up')->assertHeader('Cross-Origin-Resource-Policy', 'cross-origin');
        $this->getJson('/api/v1/me')->assertHeader('Cross-Origin-Resource-Policy', 'same-site');
        $this->get('https://localhost/api/v1/health')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_web_tokens_expire_after_hours_and_app_tokens_after_days(): void
    {
        $login = function (string $phone, string $platform) {
            $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'purpose' => 'login'])->assertStatus(202);
            $code = Cache::get('testing.last_otp.+964'.substr($phone, 1));

            return $this->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => $code, 'device' => ['device_uid' => $platform.'-1', 'platform' => $platform]])->assertCreated()->json('token');
        };
        $web = $login('07701230001', 'web');
        $app = $login('07701230002', 'android');
        $expiry = fn (string $t) => DB::table('personal_access_tokens')->where('id', (int) explode('|', $t)[0])->value('expires_at');

        $this->assertEqualsWithDelta(now()->addHours(12)->timestamp, strtotime($expiry($web)), 5);
        $this->assertEqualsWithDelta(now()->addDays(90)->timestamp, strtotime($expiry($app)), 5);

        $this->travel(13)->hours();
        $this->app['auth']->forgetGuards();
        $this->withToken($web)->getJson('/api/v1/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($app)->getJson('/api/v1/me')->assertOk();
    }

    public function test_admin_sessions_end_after_15_idle_minutes(): void
    {
        $u = User::create(['ulid' => (string) Str::ulid(), 'phone_e164' => '+9647709990001', 'status' => 'active']);
        $t = $u->createToken('admin-session', ['app', 'admin'], now()->addHours(12))->plainTextToken;
        $this->withToken($t)->getJson('/api/v1/me')->assertOk();
        $this->travel(10)->minutes();
        $this->app['auth']->forgetGuards();
        $this->withToken($t)->getJson('/api/v1/me')->assertOk();   // activity keeps the session alive
        $this->travel(16)->minutes();
        $this->app['auth']->forgetGuards();
        $this->withToken($t)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_csv_cells_cannot_become_formulas(): void
    {
        $this->assertSame("'=HYPERLINK(\"http://x\")", Csv::cell('=HYPERLINK("http://x")'));
        $this->assertSame("'+9647701234567 call", Csv::cell('+9647701234567 call'));
        $this->assertSame("'@SUM(A1)", Csv::cell('@SUM(A1)'));
        $this->assertSame('-25000', Csv::cell('-25000'));   // numbers stay numbers
        $this->assertSame(-25000, Csv::cell(-25000));
        $this->assertSame('شركة الرافدين', Csv::cell('شركة الرافدين'));
    }

    public function test_client_ip_comes_from_the_trusted_proxy_only(): void
    {
        // In production the proxies come from RAFGO_TRUSTED_PROXIES at boot; here the middleware is configured directly.
        TrustProxies::at(['127.0.0.1']);
        $ip = null;
        Route::get('/api/v1/_ip_probe', function (Request $r) use (&$ip) {
            $ip = $r->ip();

            return response()->json([]);
        });
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->withHeader('X-Forwarded-For', '5.5.5.5')->getJson('/api/v1/_ip_probe')->assertOk();
        $this->assertSame('5.5.5.5', $ip);
        $this->withServerVariables(['REMOTE_ADDR' => '9.9.9.9'])->withHeader('X-Forwarded-For', '5.5.5.5')->getJson('/api/v1/_ip_probe')->assertOk();
        $this->assertSame('9.9.9.9', $ip, 'an untrusted client cannot spoof its IP');
        TrustProxies::flushState();
    }

    public function test_api_guest_without_json_accept_gets_401_not_500(): void
    {
        $this->get('/api/v1/me')->assertStatus(401)->assertJsonPath('code', 'auth.unauthenticated');
        $this->get('/')->assertRedirect();
    }

    public function test_web_apps_deep_links_get_their_index_html(): void
    {
        $dir = public_path('app');
        $made = ! is_dir($dir);
        @mkdir($dir, 0777, true);
        $had = is_file("$dir/index.html");
        $had || file_put_contents("$dir/index.html", '<!doctype html><title>rg</title>');
        try {
            $r = $this->get('/app/o/123/tasks')->assertOk();
            $this->assertStringContainsString("connect-src 'self'", $r->headers->get('Content-Security-Policy'));
            // Without it the task form's map is empty on every page opened by its own address (ADR-074).
            $this->assertStringContainsString("img-src 'self' data: blob: https://tile.openstreetmap.org;", $r->headers->get('Content-Security-Policy'));
            $this->assertStringContainsString('geolocation=(self)', $r->headers->get('Permissions-Policy'));
            $this->get('/app/assets/missing.js')->assertNotFound();
            $this->get('/admin/x')->assertNotFound(); // admin not built in this checkout
        } finally {
            $had || unlink("$dir/index.html");
            $made && rmdir($dir);
        }
    }
}
