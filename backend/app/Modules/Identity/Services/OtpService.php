<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Services\Sms\SmsSender;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use Illuminate\Support\Facades\DB;

/** Phone OTP issuance and verification (REQ-ACC-001, SECURITY_POLICY §2). */
class OtpService
{
    public function __construct(private Settings $settings, private SmsSender $sms) {}

    public function request(string $phone, string $purpose, ?string $ip, ?string $deviceHash, string $locale): void
    {
        $ttl = (int) $this->settings->get('auth.otp_ttl_seconds');
        $cooldown = (int) $this->settings->get('auth.otp_resend_cooldown_seconds');
        $perHour = (int) $this->settings->get('auth.otp_max_per_phone_per_hour');

        $recent = DB::table('otp_challenges')->where('phone_e164', $phone)
            ->where('created_at', '>=', now()->subHour())->orderByDesc('id')->get(['created_at']);
        if ($recent->count() >= $perHour) {
            throw DomainError::make('auth.otp_too_many', 429);
        }
        if ($recent->isNotEmpty() && now()->diffInSeconds($recent->first()->created_at, true) < $cooldown) {
            throw DomainError::make('auth.otp_cooldown', 429, ['seconds' => $cooldown]);
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $challengeId = DB::table('otp_challenges')->insertGetId([
            'phone_e164' => $phone,
            'purpose' => $purpose,
            'code_hash' => $this->hash($phone, $code),
            'expires_at' => now()->addSeconds($ttl),
            'ip' => $ip,
            'device_uid_hash' => $deviceHash,
            'created_at' => now(),
        ]);
        try {
            $this->sms->sendOtp($phone, $code, $locale);
        } catch (\Throwable $e) {
            // The provider refused or is unreachable: forget this challenge so the person can retry at once.
            DB::table('otp_challenges')->where('id', $challengeId)->delete();
            report($e);
            throw DomainError::make('auth.sms_unavailable', 503);
        }
    }

    /** Consumes the latest valid challenge or throws. */
    public function verify(string $phone, string $purpose, string $code): void
    {
        $max = (int) $this->settings->get('auth.otp_max_attempts');

        $ok = DB::transaction(function () use ($phone, $purpose, $code, $max) {
            $c = DB::table('otp_challenges')
                ->where(['phone_e164' => $phone, 'purpose' => $purpose])
                ->whereNull('consumed_at')->where('expires_at', '>', now())
                ->orderByDesc('id')->lockForUpdate()->first();
            if (! $c || $c->attempts >= $max) {
                return 'expired';
            }
            if (! hash_equals($c->code_hash, $this->hash($phone, $code))) {
                DB::table('otp_challenges')->where('id', $c->id)->increment('attempts');

                return 'invalid';
            }
            DB::table('otp_challenges')->where('id', $c->id)->update(['consumed_at' => now()]);

            return 'ok';
        });

        if ($ok !== 'ok') {
            throw DomainError::make($ok === 'expired' ? 'auth.otp_expired' : 'auth.otp_invalid', 422);
        }
    }

    private function hash(string $phone, string $code): string
    {
        $pepper = config('rafgo.otp.pepper') ?: config('app.key');

        return hash_hmac('sha256', $phone.'|'.$code, (string) $pepper);
    }
}
