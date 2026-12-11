<?php

namespace Tests\Feature\Staging;

use App\Modules\Notifications\Services\FcmPushSender;
use App\Modules\Notifications\Services\LogPushSender;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Notifications\Services\PushSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** ADR-067: Firebase push for app notifications. */
class PushNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function useFcm(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        config(['rafgo.fcm.credentials_b64' => base64_encode(json_encode(['project_id' => 'rafgo-test', 'client_email' => 'push@rafgo-test.iam.gserviceaccount.com', 'private_key' => $pem]))]);
        $this->app->forgetInstance(PushSender::class);
        $this->app->forgetInstance(Notifier::class);
    }

    public function test_without_a_service_account_pushes_are_only_logged(): void
    {
        $this->assertInstanceOf(LogPushSender::class, app(PushSender::class));
        $this->artisan('rafgo:push:check')->assertFailed();
        $this->useFcm();
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.x'])]);
        $this->artisan('rafgo:push:check')->expectsOutputToContain('rafgo-test')->assertSuccessful();
    }

    public function test_app_registers_its_token_and_receives_the_push_in_its_language(): void
    {
        $this->useFcm();
        $this->assertInstanceOf(FcmPushSender::class, app(PushSender::class));
        [$user, $token] = $this->loginViaOtp();
        [$other, $otherToken] = $this->loginViaOtp();
        $this->as($otherToken)->putJson('/api/v1/me/push-token', ['push_token' => 'tok-A'])->assertOk()->assertJsonPath('registered', true);
        // Same phone, new account: the token moves to the account signed in now.
        $this->as($token)->putJson('/api/v1/me/push-token', ['push_token' => 'tok-A'])->assertOk()->assertJsonPath('registered', true);
        $this->assertSame(0, DB::table('devices')->where('user_id', $other->id)->whereNotNull('push_token')->count());

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::sequence()
                ->push(['name' => 'projects/rafgo-test/messages/1'])
                ->push(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404),
        ]);
        $user->forceFill(['locale' => 'ar'])->save();
        app(Notifier::class)->notify($user->id, 'verification', 'verification.verified', ['name' => 'الرافدين', 'organization_id' => 'O1'], 'k1');

        Http::assertSent(function (Request $r) {
            if (! str_contains($r->url(), 'fcm.googleapis.com/v1/projects/rafgo-test/messages:send')) {
                return false;
            }

            return $r->hasHeader('Authorization', 'Bearer ya29.test')
                && $r['message']['token'] === 'tok-A'
                && $r['message']['notification']['body'] === 'تم توثيق شركتك. تقدر تنشر المهام الآن — الرافدين'
                && $r['message']['data']['type'] === 'verification.verified'
                && $r['message']['data']['organization_id'] === 'O1';
        });
        $this->assertDatabaseHas('notification_deliveries', ['channel' => 'push', 'status' => 'sent']);

        // A token FCM no longer knows is forgotten.
        app(Notifier::class)->notify($user->id, 'verification', 'verification.rejected', [], 'k2');
        $this->assertSame(0, DB::table('devices')->where('user_id', $user->id)->whereNotNull('push_token')->count());

        $this->as($token)->putJson('/api/v1/me/push-token', ['push_token' => null])->assertOk();
    }
}
