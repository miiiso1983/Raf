<?php

namespace App\Modules\Shared\Support;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/**
 * Reads/writes a MySQL `POINT SRID 4326` column named `location`.
 * MySQL SRID 4326 axis order is (lat, lng); we use ST_GeomFromText with axis-order=long-lat explicitly.
 */
trait HasGeoPoint
{
    public static function pointExpression(float $lat, float $lng): Expression
    {
        return DB::raw(sprintf("ST_GeomFromText('POINT(%F %F)', 4326, 'axis-order=long-lat')", $lng, $lat));
    }

    public function setPoint(float $lat, float $lng): static
    {
        $this->attributes['location'] = self::pointExpression($lat, $lng);

        return $this;
    }

    /** @return array{lat: float, lng: float}|null */
    public function point(): ?array
    {
        $row = DB::table($this->getTable())->where('id', $this->id)
            ->selectRaw('ST_Latitude(location) as lat, ST_Longitude(location) as lng')->first();

        return $row ? ['lat' => (float) $row->lat, 'lng' => (float) $row->lng] : null;
    }

    public function scopeWithCoordinates($query)
    {
        return $query->addSelect($this->getTable().'.*')
            ->selectRaw('ST_Latitude('.$this->getTable().'.location) as lat, ST_Longitude('.$this->getTable().'.location) as lng');
    }
}
