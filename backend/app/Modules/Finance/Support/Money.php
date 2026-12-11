<?php

namespace App\Modules\Finance\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Integer-IQD arithmetic (FINANCIAL_RULES §2, REQ-COM-005). No binary floating point anywhere in money code:
 * rates arrive as DECIMAL strings and are multiplied with brick/math, then rounded half-up to the configured unit.
 */
final class Money
{
    /** base × rate% rounded half-up to `unit` IQD (1, or 250 when OD-08 chooses cash-practical rounding). */
    public static function percent(int $base, string $ratePct, int $unit = 1): int
    {
        $raw = BigDecimal::of($base)->multipliedBy(BigDecimal::of($ratePct))->dividedBy(100, 6, RoundingMode::HalfUp);

        return self::round($raw, $unit);
    }

    public static function round(BigDecimal|int $amount, int $unit = 1): int
    {
        $d = $amount instanceof BigDecimal ? $amount : BigDecimal::of($amount);

        return $d->dividedBy($unit, 0, RoundingMode::HalfUp)->multipliedBy($unit)->toInt();
    }

    public static function unit(?string $rounding): int
    {
        return $rounding === 'half_up_250' ? 250 : 1;
    }

    /** Normalised DECIMAL(9,4) string, rejecting anything that is not a plain decimal. */
    public static function rate(string|int $pct): string
    {
        return (string) BigDecimal::of((string) $pct)->toScale(4, RoundingMode::HalfUp);
    }
}
