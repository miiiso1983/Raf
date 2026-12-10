<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Access\Services\Authorizer;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Support\Phone;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\Invitation;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use App\Modules\Tenancy\Services\OrganizationService;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MemberController
{
    public function __construct(private Authorizer $authz, private TenantContext $ctx, private AuditLogger $audit) {}

    public function index(Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'members.view');
        $members = OrganizationMembership::where('organization_id', $organization->id)
            ->whereIn('status', ['active', 'suspended'])->with(['user', 'grants.role'])->get();

        return response()->json(['data' => $members->map(fn ($m) => [
            'id' => $m->ulid,
            'name' => $m->user->full_name_ar ?? $m->user->full_name_en,
            'phone' => $m->user->maskedPhone(),
            'status' => $m->status,
            'title' => $m->title,
            'grants' => $m->grants->map(fn ($g) => ['role' => $g->role->key, 'scope_type' => $g->scope_type, 'scope_id' => $this->scopeUlid($g->scope_type, $g->scope_id)])->values(),
        ])]);
    }

    /** REQ-TEN-003: invite by phone with roles and scopes. */
    public function invite(Request $request, Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'members.invite');
        $data = $request->validate([
            'phone' => ['required', 'string'],
            'grants' => ['required', 'array', 'min:1', 'max:20'],
            'grants.*.role' => ['required', 'string', 'exists:roles,key'],
            'grants.*.scope_type' => ['required', 'in:organization,branch,region'],
            'grants.*.scope_id' => ['nullable', 'string'],
        ]);
        $phone = Phone::normalize($data['phone']) ?? throw DomainError::make('auth.phone_invalid', 422);
        $grants = $this->resolveGrants($data['grants']);

        $inv = Invitation::create([
            'phone_e164' => $phone, 'grants' => $grants, 'token_hash' => hash('sha256', Str::random(64)),
            'expires_at' => now()->addDays(7), 'invited_by' => $request->user()->id,
        ]);
        $this->audit->record('members.invited', $inv, null, ['phone' => substr($phone, 0, 6).'****', 'grants' => $grants]);

        return response()->json(['id' => $inv->ulid, 'expires_at' => $inv->expires_at], 201);
    }

    /** Replace a member's grants (roles.assign). Only an owner may grant the owner role. */
    public function updateGrants(Request $request, Organization $organization, string $member, OrganizationService $service): JsonResponse
    {
        $actor = $this->ctx->membership();
        $this->authz->authorizeMembership($actor, 'roles.assign');
        $m = OrganizationMembership::where(['organization_id' => $organization->id, 'ulid' => $member])->firstOrFail();
        $data = $request->validate([
            'grants' => ['required', 'array', 'min:1', 'max:20'],
            'grants.*.role' => ['required', 'string'],
            'grants.*.scope_type' => ['required', 'in:organization,branch,region'],
            'grants.*.scope_id' => ['nullable', 'string'],
        ]);
        $grants = $this->resolveGrants($data['grants']);
        $actorIsOwner = $this->authz->membershipCan($actor, 'org.ownership.transfer');
        if (! $actorIsOwner && collect($grants)->contains('role', 'company_owner')) {
            throw DomainError::make('roles.owner_only', 403);
        }
        if ($m->id === $actor->id) {
            throw DomainError::make('roles.cannot_change_own', 403); // no self-escalation
        }

        DB::transaction(function () use ($m, $grants, $service, $request) {
            if (! collect($grants)->contains('role', 'company_owner')) {
                $service->assertNotLastOwner($m);
            }
            DB::table('membership_roles')->where('membership_id', $m->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            foreach ($grants as $g) {
                $service->grant($m, $g['role'], $g['scope_type'], $g['scope_id'], $request->user()->id);
            }
        });
        $this->authz->forget();

        return response()->json(['status' => 'updated']);
    }

    public function remove(Request $request, Organization $organization, string $member, OrganizationService $service): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'roles.assign');
        $m = OrganizationMembership::where(['organization_id' => $organization->id, 'ulid' => $member])->firstOrFail();
        DB::transaction(function () use ($m, $service) {
            $service->assertNotLastOwner($m);
            DB::table('membership_roles')->where('membership_id', $m->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $m->update(['status' => 'left']);
        });
        $this->audit->record('members.removed', $m);

        return response()->json(null, 204);
    }

    /** GET /me/invitations — pending invitations for the caller's verified phone. */
    public function myInvitations(Request $request): JsonResponse
    {
        $rows = Invitation::withoutGlobalScope('tenant')->where('phone_e164', $request->user()->phone_e164)
            ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->with('organization')->get();

        return response()->json(['data' => $rows->map(fn ($i) => [
            'id' => $i->ulid, 'organization' => ['id' => $i->organization->ulid, 'name' => $i->organization->trade_name],
            'roles' => collect($i->grants)->pluck('role')->unique()->values(), 'expires_at' => $i->expires_at,
        ])]);
    }

    public function acceptInvitation(Request $request, string $invitation, OrganizationService $service): JsonResponse
    {
        $user = $request->user();
        $org = DB::transaction(function () use ($user, $invitation, $service) {
            $inv = Invitation::withoutGlobalScope('tenant')->where('ulid', $invitation)
                ->where('phone_e164', $user->phone_e164)->lockForUpdate()->first();
            if (! $inv || $inv->accepted_at || $inv->revoked_at || $inv->expires_at->isPast()) {
                throw DomainError::make('resource.not_found', 404);
            }
            $m = OrganizationMembership::firstOrNew(['organization_id' => $inv->organization_id, 'user_id' => $user->id]);
            $m->fill(['status' => 'active', 'invited_by' => $inv->invited_by, 'joined_at' => $m->joined_at ?? now()])->save();
            foreach ($inv->grants as $g) {
                $service->grant($m, $g['role'], $g['scope_type'], $g['scope_id'], $inv->invited_by);
            }
            $inv->update(['accepted_at' => now()]);

            return $inv->organization;
        });

        return response()->json(['organization_id' => $org->ulid, 'context' => 'org:'.$org->ulid]);
    }

    /** @return list<array{role:string, scope_type:string, scope_id:?int}> */
    private function resolveGrants(array $input): array
    {
        $orgId = $this->ctx->organizationId();
        $validRoles = DB::table('roles')->where('scope_type', 'organization')
            ->where(fn ($q) => $q->whereNull('organization_id')->orWhere('organization_id', $orgId))->pluck('key')->all();

        return array_map(function ($g) use ($orgId, $validRoles) {
            if (! in_array($g['role'], $validRoles, true)) {
                throw DomainError::make('roles.unknown', 422, ['role' => $g['role']]);
            }
            $scopeId = null;
            if ($g['scope_type'] !== 'organization') {
                $table = $g['scope_type'] === 'branch' ? 'branches' : 'regions';
                $scopeId = DB::table($table)->where(['ulid' => $g['scope_id'] ?? '', 'organization_id' => $orgId])->value('id')
                    ?? throw DomainError::make('roles.invalid_scope', 422);
            }

            return ['role' => $g['role'], 'scope_type' => $g['scope_type'], 'scope_id' => $scopeId];
        }, $input);
    }

    private function scopeUlid(string $type, ?int $id): ?string
    {
        return match ($type) {
            'branch' => DB::table('branches')->where('id', $id)->value('ulid'),
            'region' => DB::table('regions')->where('id', $id)->value('ulid'),
            default => null,
        };
    }
}
