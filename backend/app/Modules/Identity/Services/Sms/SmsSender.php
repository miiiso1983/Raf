<?php

namespace App\Modules\Identity\Services\Sms;

/** SMS gateway port. Provider adapter chosen by OD-05; tests and local use LogSmsSender. */
interface SmsSender
{
    public function sendOtp(string $phoneE164, string $code, string $locale): void;
}
