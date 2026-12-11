<?php

namespace App\Modules\Shared\Support;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;

/**
 * Spatial SQL that runs on MySQL 8.x and on MariaDB 10.11+ (ADR-058: Cloudways staging server runs MariaDB).
 * Points are SRID 4326. MySQL needs axis-order=long-lat and ST_Latitude/ST_Longitude; MariaDB has no axis-order
 * argument and stores X = longitude, Y = latitude. ST_Distance_Sphere and MBRContains behave the same on both.
 */
final class Geo
{
    private static ?bool $maria = null;

    public static function isMaria(): bool
    {
        $c = DB::connection();

        return self::$maria ??= $c instanceof MySqlConnection && $c->isMaria();
    }

    /** Test helper: forget the detected engine. */
    public static function flush(): void
    {
        self::$maria = null;
    }

    /** SQL turning a WKT expression (a quoted literal or a `?` placeholder) with "lng lat" order into a 4326 geometry. */
    public static function fromText(string $wktSql): string
    {
        return self::isMaria() ? "ST_GeomFromText({$wktSql}, 4326)" : "ST_GeomFromText({$wktSql}, 4326, 'axis-order=long-lat')";
    }

    public static function point(float $lat, float $lng): Expression
    {
        return DB::raw(self::fromText(sprintf("'POINT(%F %F)'", $lng, $lat)));
    }

    public static function lat(string $column): string
    {
        return self::isMaria() ? "ST_Y({$column})" : "ST_Latitude({$column})";
    }

    public static function lng(string $column): string
    {
        return self::isMaria() ? "ST_X({$column})" : "ST_Longitude({$column})";
    }

    /** "<lat> as lat, <lng> as lng" for a point column. */
    public static function latLng(string $column): string
    {
        return self::lat($column).' as lat, '.self::lng($column).' as lng';
    }

    /** Governorate capitals (lat, lng), used to guess the governorate of a point picked on a map (ADR-064). */
    public const CAPITALS = [
        'BGD' => [33.3152, 44.3661], 'BSR' => [30.5085, 47.7804], 'NIN' => [36.3450, 43.1450], 'ERB' => [36.1911, 44.0092],
        'SUL' => [35.5613, 45.4306], 'DUH' => [36.8669, 42.9503], 'HAL' => [35.1778, 45.9861], 'KRK' => [35.4681, 44.3922],
        'ANB' => [33.4206, 43.3078], 'BBL' => [32.4637, 44.4196], 'KRB' => [32.6160, 44.0249], 'NJF' => [32.0259, 44.3462],
        'QAD' => [31.9929, 44.9255], 'MUT' => [31.3099, 45.2803], 'DQR' => [31.0439, 46.2573], 'MYS' => [31.8356, 47.1440],
        'WST' => [32.5128, 45.8182], 'SLD' => [34.6071, 43.6782], 'DIY' => [33.7500, 44.6060],
    ];

    /** Code of the governorate whose capital is nearest to the point. */
    public static function nearestGovernorateCode(float $lat, float $lng): string
    {
        $best = 'BGD';
        $bestD = INF;
        foreach (self::CAPITALS as $code => [$cLat, $cLng]) {
            $d = ($lat - $cLat) ** 2 + (($lng - $cLng) * cos(deg2rad($lat))) ** 2;
            if ($d < $bestD) {
                [$best, $bestD] = [$code, $d];
            }
        }

        return $best;
    }
}
