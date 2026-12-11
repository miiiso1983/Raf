<?php

namespace App\Modules\Tenancy\Services;

use App\Models\User;
use App\Modules\Access\Models\Role;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use Illuminate\Support\Facades\DB;

class OrganizationService
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * REQ-TEN-002: a verified user creates an organization and becomes its owner.
     * ADR-063: a confirmed e-mail (ADR-060 sign-up) counts as verification too.
     */
    public function create(User $user, array $data): Organization
    {
        if (! $user->phone_verified_at && ! $user->email_verified_at) {
            throw DomainError::make('auth.phone_not_verified', 403);
        }

        return DB::transaction(function () use ($user, $data) {
            $org = new Organization($data);
            $org->created_by_user_id = $user->id;
            $org->verification_status = 'profile_incomplete';
            $org->save();

            $m = OrganizationMembership::create([
                'organization_id' => $org->id, 'user_id' => $user->id, 'status' => 'active', 'joined_at' => now(),
            ]);
            $this->grant($m, 'company_owner', 'organization', null, $user->id);
            $this->audit->record('organization.created', $org, null, $org->only(['type', 'legal_name', 'trade_name']), [], $user->id, $org->id);

            return $org;
        });
    }

    public function grant(OrganizationMembership $m, string $roleKey, string $scopeType, ?int $scopeId, ?int $grantedBy): void
    {
        $role = Role::where('scope_type', 'organization')
            ->where(fn ($q) => $q->whereNull('organization_id')->orWhere('organization_id', $m->organization_id))
            ->where('key', $roleKey)->orderByDesc('organization_id')->first()
            ?? throw DomainError::make('roles.unknown', 422, ['role' => $roleKey]);

        if ($scopeType === 'branch' && ! DB::table('branches')->where(['id' => $scopeId, 'organization_id' => $m->organization_id])->exists()) {
            throw DomainError::make('roles.invalid_scope', 422);
        }
        if ($scopeType === 'region' && ! DB::table('regions')->where(['id' => $scopeId, 'organization_id' => $m->organization_id])->exists()) {
            throw DomainError::make('roles.invalid_scope', 422);
        }

        DB::table('membership_roles')->insertOrIgnore([
            'membership_id' => $m->id, 'role_id' => $role->id, 'scope_type' => $scopeType, 'scope_id' => $scopeId,
            'granted_by' => $grantedBy, 'granted_at' => now(),
        ]);
        $this->audit->record('roles.granted', $m, null, ['role' => $roleKey, 'scope_type' => $scopeType, 'scope_id' => $scopeId], [], $grantedBy, $m->organization_id);
    }

    /** Organization must always keep at least one active owner. */
    public function assertNotLastOwner(OrganizationMembership $m): void
    {
        $ownerRoleId = Role::whereNull('organization_id')->where(['scope_type' => 'organization', 'key' => 'company_owner'])->value('id');
        $isOwner = DB::table('membership_roles')->where(['membership_id' => $m->id, 'role_id' => $ownerRoleId])->whereNull('revoked_at')->exists();
        if (! $isOwner) {
            return;
        }
        $owners = DB::table('membership_roles as mr')->join('organization_memberships as om', 'om.id', '=', 'mr.membership_id')
            ->where('om.organization_id', $m->organization_id)->where('om.status', 'active')
            ->where('mr.role_id', $ownerRoleId)->whereNull('mr.revoked_at')->count();
        if ($owners <= 1) {
            throw DomainError::make('members.last_owner', 422);
        }
    }
}
