<?php

namespace App\Modules\Identity\Services;

use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * One-time e-mail codes for sign-up and password reset (ADR-060). Same lifetime, attempt and resend limits as phone codes
 * (Settings auth.otp_*). Codes are stored hashed. While no mail service is set up (MAIL_MAILER=log) on a non-production
 * server, the code is also written to the application log so the team can test.
 */
class EmailCodeService
{
    public function __construct(private Settings $settings) {}

    public function send(string $email, string $purpose, ?string $ip, string $locale): void
    {
        $ttl = (int) $this->settings->get('auth.otp_ttl_seconds');
        $cooldown = (int) $this->settings->get('auth.otp_resend_cooldown_seconds');
        $perHour = (int) $this->settings->get('auth.otp_max_per_phone_per_hour');
        $recent = DB::table('email_codes')->where('email', $email)->where('created_at', '>=', now()->subHour())->orderByDesc('id')->get(['created_at']);
        if ($recent->count() >= $perHour) {
            throw DomainError::make('auth.otp_too_many', 429);
        }
        if ($recent->isNotEmpty() && now()->diffInSeconds($recent->first()->created_at, true) < $cooldown) {
            throw DomainError::make('auth.otp_cooldown', 429, ['seconds' => $cooldown]);
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $id = DB::table('email_codes')->insertGetId([
            'email' => $email, 'purpose' => $purpose, 'code_hash' => $this->hash($email, $code),
            'expires_at' => now()->addSeconds($ttl), 'ip' => $ip, 'created_at' => now(),
        ]);

        if (App::environment('testing')) {
            Cache::put('testing.last_email_code.'.$email, $code, 600);
        } elseif (config('mail.default') === 'log' && ! App::environment('production')) {
            Log::channel('single')->info('[DEV EMAIL CODE] '.$email.' → '.$code);
        }
        $loc = in_array($locale, ['ar', 'en', 'ku'], true) ? $locale : 'ar';
        try {
            Mail::raw(trans("mail.code_{$purpose}_body", ['code' => $code, 'minutes' => max(1, intdiv($ttl, 60))], $loc),
                fn (Message $m) => $m->to($email)->subject(trans("mail.code_{$purpose}_subject", [], $loc)));
        } catch (\Throwable $e) {
            report($e);
            // Staging and local only: keep the code usable through the server log while the mail account is being fixed.
            if (App::environment('staging', 'local')) {
                Log::channel('single')->warning('[DEV EMAIL CODE] '.$email.' → '.$code.' (mail failed)');

                return;
            }
            DB::table('email_codes')->where('id', $id)->delete();
            throw DomainError::make('auth.email_unavailable', 503);
        }
    }

    /** Consumes the latest valid code or throws. */
    public function verify(string $email, string $purpose, string $code): void
    {
        $max = (int) $this->settings->get('auth.otp_max_attempts');
        $ok = DB::transaction(function () use ($email, $purpose, $code, $max) {
            $c = DB::table('email_codes')->where(['email' => $email, 'purpose' => $purpose])
                ->whereNull('consumed_at')->where('expires_at', '>', now())->orderByDesc('id')->lockForUpdate()->first();
            if (! $c || $c->attempts >= $max) {
                return 'expired';
            }
            if (! hash_equals($c->code_hash, $this->hash($email, $code))) {
                DB::table('email_codes')->where('id', $c->id)->increment('attempts');

                return 'invalid';
            }
            DB::table('email_codes')->where('id', $c->id)->update(['consumed_at' => now()]);

            return 'ok';
        });
        if ($ok !== 'ok') {
            throw DomainError::make($ok === 'expired' ? 'auth.otp_expired' : 'auth.otp_invalid', 422);
        }
    }

    private function hash(string $email, string $code): string
    {
        return hash_hmac('sha256', 'email|'.$email.'|'.$code, (string) (config('rafgo.otp.pepper') ?: config('app.key')));
    }
}
