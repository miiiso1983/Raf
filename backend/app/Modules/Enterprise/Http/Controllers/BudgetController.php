<?php

namespace App\Modules\Enterprise\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\Authorizer;
use App\Modules\Enterprise\Models\Budget;
use App\Modules\Enterprise\Services\Budgets;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Budgets (REQ-CMP-002/003, AT-40). Optional: an organization without budgets is never blocked by them. */
class BudgetController extends Controller
{
    public function __construct(private TenantContext $ctx, private Authorizer $authz, private Budgets $budgets) {}

    public function index(Request $request, Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'budgets.view');
        $q = DB::table('budgets')->where('organization_id', $organization->id)->orderByRaw("status = 'active' DESC")->orderByDesc('period_start')->orderBy('name');
        if ($request->filled('status')) {
            $q->where('status', $request->string('status'));
        }
        $rows = $q->limit(200)->get()->map(fn ($b) => $this->budgets->present($b));
        $active = $rows->where('status', 'active');

        return response()->json(['data' => $rows->values(), 'totals' => [
            'allocated_iqd' => $active->sum('allocated_iqd'), 'reserved_iqd' => $active->sum('reserved_iqd'), 'approved_iqd' => $active->sum('approved_iqd'),
            'paid_iqd' => $active->sum('paid_iqd'), 'available_iqd' => $active->sum('available_iqd'),
        ]]);
    }

    public function store(Request $request, Organization $organization): JsonResponse
    {
        $m = $this->ctx->membership();
        $this->authz->authorizeMembership($m, 'budgets.manage');
        $d = $request->validate($this->rules(true));
        $d['scope_id'] = $this->scopeId($organization->id, $d['scope_type'], $d['scope_id'] ?? null);

        return response()->json($this->budgets->present($this->budgets->create($d, $m), true), 201);
    }

    public function show(Organization $organization, string $budget): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'budgets.view');

        return response()->json($this->budgets->present($this->find($organization, $budget), true));
    }

    public function update(Request $request, Organization $organization, string $budget): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'budgets.manage');
        $b = $this->find($organization, $budget);
        $d = $request->validate($this->rules(false) + ['lock_version' => ['required', 'integer']]);
        if ((int) $d['lock_version'] !== (int) $b->lock_version) {
            throw DomainError::make('resource.version_conflict', 409);
        }
        unset($d['lock_version']);

        return response()->json($this->budgets->present($this->budgets->update($b, $d), true));
    }

    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return array_filter([
            'name' => [$req, 'string', 'max:150'],
            'scope_type' => $creating ? ['required', Rule::in(Budgets::SCOPES)] : null,
            'scope_id' => $creating ? ['nullable', 'string'] : null,
            'period_start' => [$req, 'date'],
            'period_end' => [$req, 'date', 'after_or_equal:period_start'],
            'allocated_iqd' => [$req, 'integer', 'min:0', 'max:100000000000'],
            'enforcement' => ['sometimes', Rule::in(['block', 'warn'])],
            'status' => $creating ? null : ['sometimes', Rule::in(['active', 'closed'])],
        ]);
    }

    private function scopeId(int $orgId, string $type, ?string $ulid): ?int
    {
        if ($type === 'organization') {
            return null;
        }
        $table = ['branch' => 'branches', 'region' => 'regions', 'brand' => 'brands', 'campaign' => 'campaigns'][$type];

        return DB::table($table)->where(['ulid' => $ulid, 'organization_id' => $orgId])->value('id') ?? throw DomainError::make('budget.invalid_scope', 422);
    }

    private function find(Organization $organization, string $ulid): Budget
    {
        return Budget::where(['ulid' => $ulid, 'organization_id' => $organization->id])->first() ?? throw DomainError::make('resource.not_found', 404);
    }
}
