<?php

namespace App\Modules\Workers\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

/** The worker's OWN view of their profile, including private fields. Never use for other viewers. */
class OwnWorkerProfileResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $home = DB::table('worker_profiles')->where('id', $this->id)->selectRaw('ST_Latitude(home_location) lat, ST_Longitude(home_location) lng')->first();

        return [
            'id' => $this->ulid,
            'first_name' => $this->first_name,
            'father_name' => $this->father_name,
            'grandfather_name' => $this->grandfather_name,
            'family_name' => $this->family_name,
            'birth_date' => $this->birth_date?->toDateString(),
            'gender' => $this->gender,
            'governorate_code' => DB::table('governorates')->where('id', $this->governorate_id)->value('code'),
            'district_code' => $this->district_id ? DB::table('districts')->where('id', $this->district_id)->value('code') : null,
            'home_location' => ['lat' => (float) $home->lat, 'lng' => (float) $home->lng],
            'transport_mode' => $this->transport_mode,
            'experience_years' => $this->experience_years,
            'past_experience' => $this->past_experience,
            'bio' => $this->bio,
            'skills' => DB::table('worker_skills as ws')->join('skills as s', 's.id', '=', 'ws.skill_id')->where('ws.worker_profile_id', $this->id)->pluck('s.key'),
            'preferred_areas' => DB::table('worker_areas as a')->join('governorates as g', 'g.id', '=', 'a.governorate_id')->leftJoin('districts as d', 'd.id', '=', 'a.district_id')
                ->where('a.worker_profile_id', $this->id)->get(['g.code as governorate_code', 'd.code as district_code']),
            'availability' => DB::table('worker_availability')->where('worker_profile_id', $this->id)->orderBy('weekday')->get(['weekday', 'start_time as start', 'end_time as end']),
            'verification_status' => $this->verification_status,
            'level' => $this->level,
        ];
    }
}
