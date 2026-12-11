<?php

namespace App\Modules\Notifications\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Firebase Cloud Messaging (HTTP v1) push sender (ADR-067). Signs in with the project's service account,
 * sends to every active device of the user, and forgets tokens that FCM reports as no longer registered.
 */
class FcmPushSender implements PushSender
{
    /** @param array{project_id: string, client_email: string, private_key: string, token_uri?: string} $account */
    public function __construct(private array $account) {}

    public static function fromConfig(): ?self
    {
        $b64 = (string) config('rafgo.fcm.credentials_b64');
        $json = $b64 !== '' ? json_decode((string) base64_decode($b64, true), true) : null;

        return is_array($json) && isset($json['project_id'], $json['client_email'], $json['private_key']) ? new self($json) : null;
    }

    public function send(int $userId, string $type, array $data): string
    {
        $devices = DB::table('devices')->where('user_id', $userId)->whereNull('revoked_at')->whereNotNull('push_token')->get(['id', 'push_token']);
        if ($devices->isEmpty()) {
            return 'skipped';
        }
        $locale = DB::table('users')->where('id', $userId)->value('locale') ?: 'ar';
        $title = trans()->has("push.$type", $locale) ? trans("push.$type", [], $locale) : trans('push.generic', [], $locale);
        $name = is_string($data['name'] ?? null) ? $data['name'] : null;
        $payload = ['type' => $type] + array_map(fn ($v) => is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE), array_filter($data, fn ($v) => $v !== null));

        try {
            $token = $this->accessToken();
        } catch (\Throwable $e) {
            Log::warning('FCM sign-in failed', ['error' => $e->getMessage()]);

            return 'failed';
        }
        $sent = false;
        foreach ($devices as $d) {
            $res = Http::withToken($token)->timeout(10)->post("https://fcm.googleapis.com/v1/projects/{$this->account['project_id']}/messages:send", [
                'message' => [
                    'token' => $d->push_token,
                    'notification' => array_filter(['title' => trans('push.app', [], $locale), 'body' => $name ? "$title — $name" : $title]),
                    'data' => $payload,
                    'apns' => ['payload' => ['aps' => ['sound' => 'default']]],
                    'android' => ['priority' => 'high'],
                ],
            ]);
            if ($res->successful()) {
                $sent = true;
            } elseif (in_array($res->json('error.details.0.errorCode'), ['UNREGISTERED', 'INVALID_ARGUMENT'], true) || $res->status() === 404) {
                DB::table('devices')->where('id', $d->id)->update(['push_token' => null]);
            } else {
                Log::warning('FCM send failed', ['status' => $res->status(), 'error' => $res->json('error.status')]);
            }
        }

        return $sent ? 'sent' : 'failed';
    }

    public function projectId(): string
    {
        return $this->account['project_id'];
    }

    /** Fetches (and caches) an access token; throws when the service account is refused. */
    public function signIn(): void
    {
        $this->accessToken();
    }

    private function accessToken(): string
    {
        return Cache::remember('fcm.access_token.'.md5($this->account['client_email']), 3000, function () {
            $now = time();
            $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $head = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $claims = $b64(json_encode([
                'iss' => $this->account['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => $this->account['token_uri'] ?? 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
            ]));
            if (! openssl_sign("$head.$claims", $sig, $this->account['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new \RuntimeException('Cannot sign with the service account key');
            }
            $res = Http::asForm()->timeout(10)->post($this->account['token_uri'] ?? 'https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => "$head.$claims.".$b64($sig),
            ])->throw();

            return (string) $res->json('access_token');
        });
    }
}
