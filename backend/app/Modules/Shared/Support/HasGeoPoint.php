<?php

namespace App\Modules\Shared\Support;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/**
 * Reads/writes a `POINT SRID 4326` column named `location` (MySQL 8 or MariaDB, see Geo).
 */
trait HasGeoPoint
{
    public static function pointExpression(float $lat, float $lng): Expression
    {
        return Geo::point($lat, $lng);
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
            ->selectRaw(Geo::latLng('location'))->first();

        return $row ? ['lat' => (float) $row->lat, 'lng' => (float) $row->lng] : null;
    }

    public function scopeWithCoordinates($query)
    {
        return $query->addSelect($this->getTable().'.*')
            ->selectRaw(Geo::latLng($this->getTable().'.location'));
    }
}
