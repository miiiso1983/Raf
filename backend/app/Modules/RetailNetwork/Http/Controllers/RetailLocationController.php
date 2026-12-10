<?php

namespace App\Modules\RetailNetwork\Http\Controllers;

use App\Modules\Access\Services\Authorizer;
use App\Modules\RetailNetwork\Models\RetailLocation;
use App\Modules\RetailNetwork\Services\RetailDirectory;
use App\Modules\RetailNetwork\Support\NameNormalizer;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class RetailLocationController
{
    public function __construct(private RetailDirectory $directory, private TenantContext $ctx, private Authorizer $authz) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'near' => ['nullable', 'regex:/^-?\d+(\.\d+)?,-?\d+(\.\d+)?$/'],
            'radius_m' => ['nullable', 'integer', 'between:50,50000'],
            'q' => ['nullable', 'string', 'max:100'],
            'governorate_code' => ['nullable', 'exists:governorates,code'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $limit = $data['limit'] ?? 25;
        if (! empty($data['near'])) {
            [$lat, $lng] = array_map('floatval', explode(',', $data['near']));
            $rows = $this->directory->candidates($lat, $lng, $data['radius_m'] ?? 2000);
            if (! empty($data['q'])) {
                $nq = NameNormalizer::normalize($data['q']);
                $rows = $rows->filter(fn ($r) => str_contains($r->name_normalized, $nq) || NameNormalizer::similarity($nq, $r->name_normalized) >= 0.6);
            }
            $rows = $rows->take($limit)->values();
        } else {
            $q = DB::table('retail_locations')->select(['id', 'ulid', 'retail_code', 'name', 'store_type', 'verification_status'])
                ->selectRaw('ST_Latitude(location) as lat, ST_Longitude(location) as lng')
                ->whereNotIn('verification_status', ['merged', 'rejected'])->orderBy('id')->limit($limit);
            if (! empty($data['q'])) {
                $q->where('name_normalized', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], NameNormalizer::normalize($data['q'])).'%');
            }
            if (! empty($data['governorate_code'])) {
                $q->where('governorate_id', DB::table('governorates')->where('code', $data['governorate_code'])->value('id'));
            }
            $rows = $q->get();
        }

        return response()->json(['data' => $rows->map(fn ($r) => $this->present($r))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'array'],
            'name.ar' => ['required', 'string', 'min:2', 'max:150'],
            'name.en' => ['nullable', 'string', 'max:150'],
            'store_type' => ['required', Rule::in(RetailLocation::TYPES)],
            'location.lat' => ['required', 'numeric', 'between:29,38'],
            'location.lng' => ['required', 'numeric', 'between:38,49'],
            'governorate_code' => ['required', 'exists:governorates,code'],
            'district_code' => ['nullable', 'exists:districts,code'],
            'address' => ['nullable', 'string', 'max:500'],
            'opening_hours' => ['nullable', 'array'],
            'size_band' => ['nullable', 'in:xs,s,m,l,xl'],
            'confirm_new' => ['sometimes', 'boolean'],
        ]);
        $user = $request->user();
        if ($this->ctx->organizationId()) {
            $this->authz->authorizeMembership($this->ctx->membership(), 'retail.contribute');
            $source = 'company';
        } elseif ($user->workerProfile) {
            $source = 'worker';
        } else {
            throw DomainError::make('context.required', 400);
        }
        $data['governorate_id'] = DB::table('governorates')->where('code', $data['governorate_code'])->value('id');
        $data['district_id'] = isset($data['district_code']) ? DB::table('districts')->where('code', $data['district_code'])->value('id') : null;
        $confirm = (bool) ($data['confirm_new'] ?? false);
        unset($data['governorate_code'], $data['district_code'], $data['confirm_new']);

        $result = $this->directory->create($data, $user, $this->ctx->organizationId(), $source, $confirm);
        if (! $result['location']) {
            return response()->json(['duplicates' => $result['duplicates']->map(fn ($r) => $this->present($r) + ['distance_m' => (int) round($r->distance_m), 'similarity' => $r->similarity])]);
        }

        return response()->json($this->show($result['location']->ulid)->getData(true), 201);
    }

    public function show(string $location): JsonResponse
    {
        $loc = $this->directory->find($location) ?? throw DomainError::make('resource.not_found', 404);
        $row = DB::table('retail_locations')->where('id', $loc->id)->selectRaw('*, ST_Latitude(location) as lat, ST_Longitude(location) as lng')->first();

        return response()->json($this->present($row) + [
            'address' => $row->address,
            'governorate_code' => DB::table('governorates')->where('id', $row->governorate_id)->value('code'),
            'district_code' => $row->district_id ? DB::table('districts')->where('id', $row->district_id)->value('code') : null,
            'opening_hours' => json_decode((string) $row->opening_hours, true),
            'claimed' => (bool) $row->owner_organization_id,
        ]);
    }

    /** REQ-RTL-007: an organization claims a location it owns. */
    public function claim(Request $request, string $location): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'org.profile.update');
        $loc = $this->directory->find($location) ?? throw DomainError::make('resource.not_found', 404);
        if ($loc->owner_organization_id) {
            throw DomainError::make('retail.already_claimed', 409);
        }
        $data = $request->validate(['evidence_note' => ['required', 'string', 'max:2000']]);
        try {
            $id = (string) Str::ulid();
            DB::table('retail_claims')->insert([
                'ulid' => $id, 'retail_location_id' => $loc->id, 'claimant_user_id' => $request->user()->id,
                'organization_id' => $this->ctx->organizationId(), 'status' => 'pending', 'evidence_note' => $data['evidence_note'],
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (QueryException $e) {
            throw DomainError::make('retail.claim_pending', 409);
        }

        return response()->json(['id' => $id, 'status' => 'pending'], 201);
    }

    private function present(object $r): array
    {
        return [
            'id' => $r->ulid,
            'retail_code' => $r->retail_code,
            'name' => is_string($r->name) ? json_decode($r->name, true) : $r->name,
            'store_type' => $r->store_type,
            'location' => ['lat' => round((float) $r->lat, 6), 'lng' => round((float) $r->lng, 6)],
            'verification_status' => $r->verification_status,
        ];
    }
}
