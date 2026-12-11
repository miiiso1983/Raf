<?php

namespace App\Modules\Identity\Http\Resources;

use App\Modules\Access\Services\Authorizer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Current user with available contexts for account switching (REQ-ACC-004/005). */
class MeResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $u = $this->resource;
        $authorizer = app(Authorizer::class);
        $worker = $u->workerProfile;

        $contexts = [];
        if ($worker) {
            $contexts[] = ['key' => 'worker', 'type' => 'worker', 'name' => $u->full_name_ar ?? $u->full_name_en, 'verification_status' => $worker->verification_status];
        }
        foreach ($u->activeMemberships()->with(['organization', 'grants.role'])->get() as $m) {
            $contexts[] = [
                'key' => 'org:'.$m->organization->ulid,
                'type' => 'organization',
                'organization_id' => $m->organization->ulid,
                'organization_type' => $m->organization->type,
                'name' => $m->organization->trade_name,
                'verification_status' => $m->organization->verification_status,
                'roles' => $m->grants->map(fn ($g) => ['role' => $g->role->key, 'scope_type' => $g->scope_type])->values(),
                'permissions' => $authorizer->permissionsOf($m),
            ];
        }

        return [
            'id' => $u->ulid,
            'phone' => $u->phone_e164,
            'phone_verified' => (bool) $u->phone_verified_at,
            'username' => $u->username,
            'account_type' => $u->signup_type,
            'email' => $u->email,
            'email_verified' => (bool) $u->email_verified_at,
            'has_password' => (bool) $u->password,
            'full_name_ar' => $u->full_name_ar,
            'full_name_en' => $u->full_name_en,
            'locale' => $u->locale,
            'mfa_enabled' => (bool) $u->mfa_enabled_at,
            'is_platform_staff' => $u->isPlatformStaff(),
            'worker_verification_status' => $worker?->verification_status,
            'contexts' => $contexts,
        ];
    }
}
