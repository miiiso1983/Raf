<?php

namespace App\Modules\Access\Services;

use App\Models\User;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\OrganizationMembership;
use Illuminate\Support\Facades\DB;

/**
 * Server-side RBAC (REQ-RBAC-001..003). Grants = membership × role × scope.
 * scope_type organization → whole org; branch → that branch; region → branches in that region.
 */
class Authorizer
{
    /** @var array<int, array<string, list<array{0:string,1:?int}>>> membershipId => permission => scopes */
    private array $cache = [];

    public function membershipCan(OrganizationMembership $m, string $permission, ?int $branchId = null): bool
    {
        if ($m->status !== 'active') {
            return false;
        }
        $scopes = $this->grantsFor($m)[$permission] ?? [];
        foreach ($scopes as [$type, $id]) {
            if ($type === 'organization') {
                return true;
            }
            if ($branchId === null) {
                continue; // a scoped grant does not authorize an org-wide action
            }
            if ($type === 'branch' && $id === $branchId) {
                return true;
            }
            if ($type === 'region' && DB::table('branches')->where(['id' => $branchId, 'region_id' => $id, 'organization_id' => $m->organization_id])->exists()) {
                return true;
            }
        }

        return false;
    }

    /** null = every branch of the organization; otherwise list of allowed branch ids. */
    public function allowedBranchIds(OrganizationMembership $m, string $permission): ?array
    {
        $scopes = $this->grantsFor($m)[$permission] ?? [];
        $ids = [];
        foreach ($scopes as [$type, $id]) {
            if ($type === 'organization') {
                return null;
            }
            if ($type === 'branch') {
                $ids[] = $id;
            }
            if ($type === 'region') {
                $ids = array_merge($ids, DB::table('branches')->where(['region_id' => $id, 'organization_id' => $m->organization_id])->pluck('id')->all());
            }
        }

        return array_values(array_unique($ids));
    }

    /** Whether the membership holds the permission in any scope (used for list views filtered by scope). */
    public function membershipHasAny(OrganizationMembership $m, string $permission): bool
    {
        return $m->status === 'active' && ! empty($this->grantsFor($m)[$permission] ?? []);
    }

    public function authorizeMembership(?OrganizationMembership $m, string $permission, ?int $branchId = null): void
    {
        if (! $m || ! $this->membershipCan($m, $permission, $branchId)) {
            throw DomainError::make('auth.forbidden', 403, ['permission' => $permission]);
        }
    }

    public function platformCan(User $user, string $permission): bool
    {
        return DB::table('platform_staff_roles as psr')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'psr.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('psr.user_id', $user->id)->whereNull('psr.revoked_at')
            ->where('p.key', $permission)->exists();
    }

    public function authorizePlatform(User $user, string $permission): void
    {
        if (! $this->platformCan($user, $permission)) {
            throw DomainError::make('auth.forbidden', 403, ['permission' => $permission]);
        }
    }

    /** @return list<string> */
    public function permissionsOf(OrganizationMembership $m): array
    {
        return array_keys($this->grantsFor($m));
    }

    public function forget(): void
    {
        $this->cache = [];
    }

    private function grantsFor(OrganizationMembership $m): array
    {
        return $this->cache[$m->id] ??= DB::table('membership_roles as mr')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'mr.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('mr.membership_id', $m->id)->whereNull('mr.revoked_at')
            ->get(['p.key', 'mr.scope_type', 'mr.scope_id'])
            ->groupBy('key')
            ->map(fn ($rows) => $rows->map(fn ($r) => [$r->scope_type, $r->scope_id ? (int) $r->scope_id : null])->all())
            ->all();
    }
}
