<?php

namespace App\Modules\Tenancy\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrganizationResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'type' => $this->type,
            'legal_name' => $this->legal_name,
            'trade_name' => $this->trade_name,
            'registration_number' => $this->registration_number,
            'governorate_code' => $this->governorate_id ? \DB::table('governorates')->where('id', $this->governorate_id)->value('code') : null,
            'address' => $this->address,
            'billing_email' => $this->billing_email,
            'verification_status' => $this->verification_status,
            'verified_at' => $this->verified_at,
            'settings_profile' => $this->settings_profile,
            'show_in_worker_passport' => (bool) $this->show_in_worker_passport,
            'rating' => ['average' => $this->rating_avg !== null ? (float) $this->rating_avg : null, 'count' => (int) $this->rating_count],
            'created_at' => $this->created_at,
        ];
    }
}
