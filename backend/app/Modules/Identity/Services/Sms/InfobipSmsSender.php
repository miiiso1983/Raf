<?php

namespace App\Modules\Identity\Services\Sms;

use App\Modules\Settings\Services\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Infobip adapter (OD-05: owner chose Infobip, ADR-059).
 * WhatsApp first when an approved authentication template is configured, SMS when WhatsApp is not configured or the
 * WhatsApp request is refused. Codes are never logged; only the provider's message id and status are.
 */
class InfobipSmsSender implements SmsSender
{
    public function __construct(private readonly Settings $settings) {}

    public function sendOtp(string $phoneE164, string $code, string $locale): void
    {
        $cfg = config('rafgo.sms.infobip');
        if (empty($cfg['base_url']) || empty($cfg['api_key'])) {
            throw new \RuntimeException('Infobip is selected but RAFGO_INFOBIP_BASE_URL / RAFGO_INFOBIP_API_KEY are missing.');
        }
        $to = ltrim($phoneE164, '+');

        if (! empty($cfg['wa_sender']) && ! empty($cfg['wa_template'])) {
            try {
                $this->post($cfg, '/whatsapp/1/message/template', ['messages' => [[
                    'from' => $cfg['wa_sender'],
                    'to' => $to,
                    'content' => [
                        'templateName' => $cfg['wa_template'],
                        'templateData' => [
                            'body' => ['placeholders' => [$code]],
                            'buttons' => [['type' => 'URL', 'parameter' => $code]],
                        ],
                        'language' => $cfg['wa_language'] ?: $locale,
                    ],
                ]]], 'whatsapp');

                return;
            } catch (RequestException|ConnectionException $e) {
                Log::warning('infobip.whatsapp_failed_fallback_sms', ['error' => $e->getMessage()]);
            }
        }

        $minutes = max(1, intdiv((int) $this->settings->get('auth.otp_ttl_seconds'), 60));
        $text = trans('sms.otp', ['code' => $code, 'minutes' => $minutes], in_array($locale, ['ar', 'en', 'ku'], true) ? $locale : 'ar');
        $this->post($cfg, '/sms/3/messages', ['messages' => [[
            'sender' => $cfg['sms_sender'] ?: 'InfoSMS',
            'destinations' => [['to' => $to]],
            'content' => ['text' => $text],
        ]]], 'sms');
    }

    /** @param array<string, mixed> $cfg */
    private function post(array $cfg, string $path, array $body, string $channel): void
    {
        $res = Http::baseUrl(rtrim((string) $cfg['base_url'], '/'))
            ->withHeaders(['Authorization' => 'App '.$cfg['api_key']])
            ->acceptJson()->asJson()->timeout(10)
            ->retry(2, 300, fn ($e) => $e instanceof ConnectionException || ($e instanceof RequestException && $e->response->serverError()), throw: false)
            ->post($path, $body)
            ->throw();
        $m = $res->json('messages.0') ?? [];
        Log::info('infobip.sent', ['channel' => $channel, 'message_id' => $m['messageId'] ?? null, 'status' => $m['status']['name'] ?? null]);
    }
}
