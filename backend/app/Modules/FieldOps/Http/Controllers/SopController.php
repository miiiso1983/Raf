<?php

namespace App\Modules\FieldOps\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\Authorizer;
use App\Modules\FieldOps\Services\Sops;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** SOP / form template library for an organization: platform starters + own templates (REQ-SOP-003, REQ-SOP-007). */
class SopController extends Controller
{
    public function __construct(private TenantContext $ctx, private Authorizer $authz, private Sops $sops) {}

    public function index(Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.view');

        return response()->json(['data' => $this->sops->list($organization->id)]);
    }

    public function show(Organization $organization, string $template): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.view');

        return response()->json($this->sops->show($organization->id, $template));
    }

    public function store(Request $request, Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'forms.manage');
        $data = $request->validate(['name' => ['required', 'array'], 'name.ar' => ['required', 'string', 'max:120'], 'name.en' => ['nullable', 'string', 'max:120'],
            'copy_from' => ['nullable', 'string', 'size:26'], 'schema' => ['nullable', 'array']]);

        return response()->json($this->sops->create($organization->id, $data['name'], $data['copy_from'] ?? null, $data['schema'] ?? null), 201);
    }

    public function saveDraft(Request $request, Organization $organization, string $template): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'forms.manage');

        return response()->json($this->sops->saveDraft($organization->id, $template, $request->validate(['schema' => ['required', 'array']])['schema']));
    }

    public function publish(Organization $organization, string $template): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'forms.manage');

        return response()->json($this->sops->publish($organization->id, $template));
    }
}
