<?php

namespace App\Modules\Identity\Services\Sms;

use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Development/test sender. Refuses to run in production so codes never go to logs there.
 * Keeps the last code in cache for automated tests (testing env only).
 */
class LogSmsSender implements SmsSender
{
    public function sendOtp(string $phoneE164, string $code, string $locale): void
    {
        if (App::environment('production')) {
            throw new \RuntimeException('LogSmsSender must not be used in production. Configure RAFGO_SMS_DRIVER (OD-05).');
        }
        if (App::environment('testing')) {
            Cache::put('testing.last_otp.'.$phoneE164, $code, 600);

            return;
        }
        Log::channel('single')->info('[DEV OTP] '.$phoneE164.' → '.$code);
    }
}
