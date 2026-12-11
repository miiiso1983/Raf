<?php

namespace App\Modules\Shared\Support;

/**
 * CSV output that spreadsheets cannot execute (SECURITY_POLICY §5, CSV injection): a text cell that starts with
 * = + - @ or a control character is prefixed with an apostrophe. Numbers are written as they are.
 */
final class Csv
{
    /** @param resource $out */
    public static function row($out, array $cells): void
    {
        fputcsv($out, array_map(self::cell(...), $cells), ',', '"', '');
    }

    public static function cell(mixed $v): mixed
    {
        if (! is_string($v) || $v === '' || is_numeric($v)) {
            return $v;
        }

        return preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;
    }
}
