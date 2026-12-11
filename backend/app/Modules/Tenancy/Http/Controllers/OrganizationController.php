<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Access\Services\Authorizer;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Http\Resources\OrganizationResource;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Services\OrganizationService;
use App\Modules\Tenancy\Support\TenantContext;
use App\Modules\Verification\Services\VerificationEmail;
use App\Modules\Verification\Services\VerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OrganizationController
{
    public function __construct(private Authorizer $authz, private TenantContext $ctx) {}

    public function store(Request $request, OrganizationService $service): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(Organization::TYPES)],
            'legal_name' => ['required', 'string', 'max:255'],
            'trade_name' => ['required', 'array'],
            'trade_name.ar' => ['required', 'string', 'max:255'],
            'trade_name.en' => ['nullable', 'string', 'max:255'],
            'registration_number' => ['nullable', 'string', 'max:60'],
            'governorate_code' => ['nullable', 'exists:governorates,code'],
            'address' => ['nullable', 'string', 'max:500'],
            'billing_email' => ['nullable', 'email:rfc'],
        ]);
        $data['governorate_id'] = isset($data['governorate_code']) ? DB::table('governorates')->where('code', $data['governorate_code'])->value('id') : null;
        unset($data['governorate_code']);
        $org = $service->create($request->user(), $data);

        return (new OrganizationResource($org->fresh()))->response()->setStatusCode(201);
    }

    public function show(Organization $organization): OrganizationResource
    {
        return new OrganizationResource($organization);
    }

    public function update(Request $request, Organization $organization, AuditLogger $audit): OrganizationResource
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'org.profile.update');
        $data = $request->validate([
            'legal_name' => ['sometimes', 'string', 'max:255'],
            'trade_name.ar' => ['sometimes', 'string', 'max:255'],
            'trade_name.en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'registration_number' => ['sometimes', 'nullable', 'string', 'max:60'],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'billing_email' => ['sometimes', 'nullable', 'email:rfc'],
            'settings_profile' => ['sometimes', 'in:simple,enterprise'],
        ]);
        if ($organization->isVerified() && isset($data['legal_name']) && $data['legal_name'] !== $organization->legal_name) {
            // Legal identity change on a verified org requires re-verification (REQ-VER-009).
            $organization->verification_status = 'under_review';
        }
        $before = $organization->only(array_keys($data));
        if (isset($data['trade_name'])) {
            $data['trade_name'] = array_merge($organization->trade_name ?? [], $data['trade_name']);
        }
        $organization->fill($data)->save();
        $audit->record('organization.updated', $organization, $before, $organization->only(array_keys($data)));

        return new OrganizationResource($organization);
    }

    /** REQ-VER-004/006: submit organization for verification. */
    public function submitVerification(Request $request, Organization $organization, VerificationService $verification, VerificationEmail $email): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'org.verification.submit');
        if (! $organization->registration_number || ! $organization->address) {
            throw DomainError::make('verification.profile_incomplete', 422, [], ['missing' => array_values(array_filter([
                $organization->registration_number ? null : 'registration_number',
                $organization->address ? null : 'address',
            ]))]);
        }
        $wasOpen = in_array($organization->verification_status, ['verification_pending', 'under_review'], true);
        $case = $verification->submit($organization, $request->user());
        if (! $wasOpen) {
            $email->send($case); // ADR-066
        }

        return response()->json(['status' => $organization->fresh()->verification_status, 'case_id' => $case->ulid], 202);
    }
}
