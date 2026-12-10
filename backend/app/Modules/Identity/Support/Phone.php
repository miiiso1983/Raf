<?php

namespace App\Modules\Identity\Support;

/** Iraqi mobile number normalization to E.164 (+9647XXXXXXXXX). */
final class Phone
{
    public static function normalize(string $input): ?string
    {
        $digits = preg_replace('/\D+/', '', strtr($input, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]));
        if (str_starts_with($digits, '00964')) {
            $digits = substr($digits, 5);
        } elseif (str_starts_with($digits, '964')) {
            $digits = substr($digits, 3);
        } elseif (str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return preg_match('/^7[0-9]{9}$/', $digits) ? '+964'.$digits : null;
    }
}
