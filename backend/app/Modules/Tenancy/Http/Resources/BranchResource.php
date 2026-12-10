<?php

namespace App\Modules\Tenancy\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BranchResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $point = isset($this->lat) ? ['lat' => (float) $this->lat, 'lng' => (float) $this->lng] : $this->point();

        return [
            'id' => $this->ulid,
            'name' => $this->name,
            'location' => $point,
            'address' => $this->address,
            'governorate_code' => \DB::table('governorates')->where('id', $this->governorate_id)->value('code'),
            'district_code' => $this->district_id ? \DB::table('districts')->where('id', $this->district_id)->value('code') : null,
            'region_id' => $this->region_id ? \DB::table('regions')->where('id', $this->region_id)->value('ulid') : null,
            'working_hours' => $this->working_hours,
            'status' => $this->status,
        ];
    }
}
