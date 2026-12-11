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
}
