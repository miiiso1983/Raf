<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Access\Services\Authorizer;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Tenancy\Http\Resources\BranchResource;
use App\Modules\Tenancy\Models\Branch;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class BranchController
{
    public function __construct(private Authorizer $authz, private TenantContext $ctx) {}

    public function index(Organization $organization): AnonymousResourceCollection
    {
        $m = $this->ctx->membership();
        if (! $this->authz->membershipHasAny($m, 'branches.view')) {
            $this->authz->authorizeMembership($m, 'branches.view');
        }
        $allowed = $this->authz->allowedBranchIds($m, 'branches.view');
        $q = Branch::query()->withCoordinates()->orderBy('id');
        if ($allowed !== null) {
            $q->whereIn('branches.id', $allowed);
        }

        return BranchResource::collection($q->get());
    }

    public function store(Request $request, Organization $organization, AuditLogger $audit): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'branches.manage');
        $data = $this->validated($request, true);
        $branch = new Branch(collect($data)->except(['location'])->all());
        $branch->setPoint($data['location']['lat'], $data['location']['lng']);
        $branch->save();
        $audit->record('branch.created', $branch, null, ['name' => $branch->name]);

        return (new BranchResource(Branch::withCoordinates()->find($branch->id)))->response()->setStatusCode(201);
    }

    public function update(Request $request, Organization $organization, string $branch, AuditLogger $audit): BranchResource
    {
        $model = Branch::where('ulid', $branch)->firstOrFail();
        $this->authz->authorizeMembership($this->ctx->membership(), 'branches.manage', $model->id);
        $data = $this->validated($request, false);
        $before = $model->only(array_keys($data));
        $model->fill(collect($data)->except(['location'])->all());
        if (isset($data['location'])) {
            $model->setPoint($data['location']['lat'], $data['location']['lng']);
        }
        $model->save();
        $audit->record('branch.updated', $model, $before, $data);

        return new BranchResource(Branch::withCoordinates()->find($model->id));
    }

    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'name' => [$req, 'array'],
            'name.ar' => [$req, 'string', 'max:255'],
            'name.en' => ['nullable', 'string', 'max:255'],
            'location' => [$req, 'array'],
            'location.lat' => [$req, 'numeric', 'between:29,38'],   // Iraq bounding box
            'location.lng' => [$req, 'numeric', 'between:38,49'],
            'address' => ['nullable', 'string', 'max:500'],
            'governorate_code' => [$req, 'exists:governorates,code'],
            'district_code' => ['nullable', 'exists:districts,code'],
            'region_id' => ['nullable', 'string'],
            // One entry per open day (ISO weekday); a missing day is closed. Closing at or before opening means after midnight,
            // and equal times mean open around the clock. Null: not set.
            'working_hours' => ['nullable', 'list', 'max:7'],
            'working_hours.*.day' => ['required', 'integer', 'between:1,7', 'distinct'],
            'working_hours.*.open' => ['required', 'date_format:H:i'],
            'working_hours.*.close' => ['required', 'date_format:H:i'],
        ]);
        if (isset($data['governorate_code'])) {
            $data['governorate_id'] = DB::table('governorates')->where('code', $data['governorate_code'])->value('id');
        }
        if (isset($data['district_code'])) {
            $data['district_id'] = DB::table('districts')->where('code', $data['district_code'])->value('id');
        }
        if (! empty($data['region_id'])) {
            $data['region_id'] = DB::table('regions')->where(['ulid' => $data['region_id'], 'organization_id' => $this->ctx->organizationId()])->value('id')
                ?? abort(422, 'region');
        }
        unset($data['governorate_code'], $data['district_code']);

        return $data;
    }
}
