<?php

namespace App\Modules\Enterprise\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\Authorizer;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Enterprise\Services\Budgets;
use App\Modules\Marketplace\Models\Campaign;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Campaign management screens (REQ-CMP-001, AT-09). Creation and bulk task generation stay on the Phase 2
 * endpoint (POST /campaigns); this adds listing, progress, KPI targets, brand and budget figures.
 */
class CampaignController extends Controller
{
    public function __construct(private TenantContext $ctx, private Authorizer $authz, private Budgets $budgets, private AuditLogger $audit) {}

    public function index(Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.view');
        $rows = DB::table('campaigns as c')->where('c.organization_id', $organization->id)->orderByDesc('c.start_date')->limit(200)->get();

        return response()->json(['data' => $rows->map(fn ($c) => $this->present($c))]);
    }

    public function show(Organization $organization, string $campaign): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.view');
        $c = $this->find($organization, $campaign);
        $tasks = DB::table('tasks as t')->leftJoin('retail_locations as r', 'r.id', '=', 't.retail_location_id')->leftJoin('branches as b', 'b.id', '=', 't.branch_id')->where('t.campaign_id', $c->id)
            ->orderBy('t.starts_at')->limit(500)->get(['t.ulid', 't.title', 't.posting_status', 't.starts_at', 't.required_workers', 't.booked_count', 't.pay_per_worker_iqd', 'r.retail_code', 'r.name as retail_name', 'b.name as branch_name']);
        $budgets = DB::table('budgets')->where(['organization_id' => $organization->id, 'scope_type' => 'campaign', 'scope_id' => $c->id])->get();

        return response()->json($this->present($c) + [
            'tasks' => $tasks->map(fn ($t) => ['id' => $t->ulid, 'title' => $t->title, 'posting_status' => $t->posting_status,
                'starts_at' => Carbon::parse($t->starts_at, 'UTC')->toIso8601String(), 'required_workers' => (int) $t->required_workers,
                'booked_count' => (int) $t->booked_count, 'pay_per_worker_iqd' => (int) $t->pay_per_worker_iqd,
                'retail_location' => $t->retail_code ? ['retail_code' => $t->retail_code, 'name' => json_decode($t->retail_name, true)] : null,
                'branch' => $t->branch_name ? ['name' => json_decode($t->branch_name, true)] : null]),
            'budgets' => $budgets->map(fn ($b) => $this->budgets->present($b)),
        ]);
    }

    public function update(Request $request, Organization $organization, string $campaign): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'campaigns.manage');
        $c = Campaign::where(['ulid' => $campaign, 'organization_id' => $organization->id])->firstOrFail();
        $d = $request->validate([
            'name' => ['sometimes', 'string', 'max:200'], 'description' => ['nullable', 'string', 'max:5000'],
            'brand_id' => ['nullable', 'string'], 'status' => ['sometimes', Rule::in(['active', 'completed', 'archived'])],
            'kpi_targets' => ['nullable', 'array'], 'kpi_targets.fill_rate' => ['nullable', 'integer', 'between:0,100'],
            'kpi_targets.completion_rate' => ['nullable', 'integer', 'between:0,100'], 'kpi_targets.visits' => ['nullable', 'integer', 'min:0'],
        ]);
        if (array_key_exists('brand_id', $d)) {
            $d['brand_id'] = $d['brand_id'] ? (DB::table('brands')->where(['ulid' => $d['brand_id'], 'organization_id' => $organization->id])->value('id') ?? throw DomainError::make('catalog.invalid_brand', 422)) : null;
        }
        $before = $c->only(array_keys($d));
        $c->update($d);
        $this->audit->record('campaign.updated', $c, $before, $d);

        return $this->show($organization, $campaign);
    }

    private function present(object $c): array
    {
        $s = DB::table('tasks')->where('campaign_id', $c->id)->selectRaw("COUNT(*) tasks, COALESCE(SUM(required_workers),0) places, COALESCE(SUM(booked_count),0) booked,
            SUM(posting_status = 'draft') drafts, SUM(posting_status = 'internal_approval_pending') pending, COALESCE(SUM(required_workers * pay_per_worker_iqd),0) planned_cost")->first();
        $done = (int) DB::table('task_slots as s')->join('tasks as t', 't.id', '=', 's.task_id')->where(['t.campaign_id' => $c->id, 's.review_status' => 'approved'])->count();
        $targets = $c->kpi_targets ? json_decode($c->kpi_targets, true) : null;

        return [
            'id' => $c->ulid, 'name' => $c->name, 'description' => $c->description, 'status' => $c->status,
            'start_date' => Carbon::parse($c->start_date)->toDateString(), 'end_date' => Carbon::parse($c->end_date)->toDateString(),
            'brand' => $c->brand_id ? DB::table('brands')->where('id', $c->brand_id)->first(['ulid as id', 'name']) : null,
            'kpi_targets' => $targets,
            'progress' => ['tasks' => (int) $s->tasks, 'places' => (int) $s->places, 'booked' => (int) $s->booked, 'completed' => $done,
                'drafts' => (int) $s->drafts, 'pending_approval' => (int) $s->pending, 'planned_cost_iqd' => (int) $s->planned_cost,
                'fill_rate' => $s->places > 0 ? round(100 * $s->booked / $s->places, 1) : null,
                'completion_rate' => $s->booked > 0 ? round(100 * $done / $s->booked, 1) : null],
        ];
    }

    private function find(Organization $organization, string $ulid): object
    {
        return DB::table('campaigns')->where(['ulid' => $ulid, 'organization_id' => $organization->id])->first() ?? throw DomainError::make('resource.not_found', 404);
    }
}
