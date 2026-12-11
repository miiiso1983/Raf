<?php

namespace Tests\Feature\Staging;

use App\Modules\Identity\Services\Sms\InfobipSmsSender;
use App\Modules\Identity\Services\Sms\SmsSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** OD-05 / ADR-059: Infobip adapter behind the SmsSender port. */
class InfobipSmsSenderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        config(['rafgo.sms.driver' => 'infobip', 'rafgo.sms.infobip' => [
            'base_url' => 'https://acc.api.infobip.com', 'api_key' => 'k123', 'sms_sender' => 'RafGo',
            'wa_sender' => null, 'wa_template' => null, 'wa_language' => null,
        ]]);
    }

    public function test_driver_selects_infobip(): void
    {
        $this->assertInstanceOf(InfobipSmsSender::class, app(SmsSender::class));
    }

    public function test_sms_body_headers_and_no_code_in_logs(): void
    {
        Http::fake(['acc.api.infobip.com/sms/3/messages' => Http::response(['messages' => [['messageId' => 'm1', 'status' => ['name' => 'PENDING_ACCEPTED']]]])]);
        Log::spy();
        app(SmsSender::class)->sendOtp('+9647701112233', '482913', 'ar');

        Http::assertSent(function (Request $r) {
            $m = $r['messages'][0];

            return $r->hasHeader('Authorization', 'App k123')
                && $m['destinations'][0]['to'] === '9647701112233'
                && $m['sender'] === 'RafGo'
                && str_contains($m['content']['text'], '482913')
                && str_contains($m['content']['text'], 'رف غو');
        });
        Log::shouldHaveReceived('info')->withArgs(fn ($msg, $ctx = []) => $msg === 'infobip.sent' && ! str_contains(json_encode($ctx), '482913'));
    }

    public function test_whatsapp_first_then_sms_when_refused(): void
    {
        config(['rafgo.sms.infobip.wa_sender' => '9647800000000', 'rafgo.sms.infobip.wa_template' => 'rafgo_otp']);
        Http::fake([
            'acc.api.infobip.com/whatsapp/*' => Http::response(['requestError' => []], 400),
            'acc.api.infobip.com/sms/*' => Http::response(['messages' => [['messageId' => 'm2']]]),
        ]);
        app(SmsSender::class)->sendOtp('+9647701112233', '111222', 'en');

        Http::assertSentInOrder([
            fn (Request $r) => str_contains($r->url(), '/whatsapp/1/message/template') && $r['messages'][0]['content']['templateData']['body']['placeholders'] === ['111222'],
            fn (Request $r) => str_contains($r->url(), '/sms/3/messages') && str_contains($r['messages'][0]['content']['text'], 'RafGo'),
        ]);
    }

    public function test_whatsapp_accepted_means_no_sms(): void
    {
        config(['rafgo.sms.infobip.wa_sender' => '9647800000000', 'rafgo.sms.infobip.wa_template' => 'rafgo_otp']);
        Http::fake(['acc.api.infobip.com/whatsapp/*' => Http::response(['messages' => [['messageId' => 'w1']]])]);
        app(SmsSender::class)->sendOtp('+9647701112233', '333444', 'ar');
        Http::assertSentCount(1);
    }

    public function test_provider_error_reaches_the_caller(): void
    {
        Http::fake(['*' => Http::response(['requestError' => []], 401)]);
        $this->expectException(RequestException::class);
        app(SmsSender::class)->sendOtp('+9647701112233', '555666', 'ar');
    }

    public function test_missing_keys_fail_loudly(): void
    {
        config(['rafgo.sms.infobip.api_key' => null]);
        $this->expectException(\RuntimeException::class);
        app(SmsSender::class)->sendOtp('+9647701112233', '777888', 'ar');
    }

    public function test_otp_request_answers_503_and_allows_retry_when_provider_fails(): void
    {
        Http::fake(['*' => Http::response([], 500)]);
        $this->postJson('/api/v1/auth/otp/request', ['phone' => '07701112233', 'purpose' => 'login'])
            ->assertStatus(503)->assertJsonPath('code', 'auth.sms_unavailable');
        $this->assertSame(0, DB::table('otp_challenges')->count());
    }
}
