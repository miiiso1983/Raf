<?php

namespace App\Modules\Enterprise\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\Authorizer;
use App\Modules\Enterprise\Services\Reports;
use App\Modules\Enterprise\Services\ShelfReport;
use App\Modules\Shared\Support\Csv;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Shelf condition report for a company (ADR-073). Branch- and region-scoped viewers only get their own branches. */
class ShelfReportController extends Controller
{
    private const PER_PAGE = 20;

    public function __construct(private TenantContext $ctx, private Authorizer $authz, private Reports $reports, private ShelfReport $shelf) {}

    public function index(Request $request, Organization $organization): JsonResponse
    {
        [$f, $tasks, $shelf] = $this->scoped($request, $organization->id);
        $m = $this->ctx->membership();

        return response()->json([
            'filters' => ['from' => $f['from'], 'to' => $f['to']],
            'summary' => $shelf->summary($tasks, $organization->id),
            'products' => $shelf->products($tasks, $organization->id),
            'stores' => $shelf->stores($tasks, $organization->id, $request->integer('page', 1), self::PER_PAGE),
            'export' => $this->authz->membershipHasAny($m, 'reports.export') ? $this->exportUrl($request, $f, $organization->ulid) : null,
        ]);
    }

    public function store(Request $request, Organization $organization, string $store): JsonResponse
    {
        [, $tasks, $shelf] = $this->scoped($request, $organization->id);
        // Photos and links to the work need the same permission as the work screen itself.
        $m = $this->ctx->membership();
        $photos = $this->authz->allowedBranchIds($m, 'tasks.view');

        return response()->json($shelf->store($tasks, $organization->id, $store, $request->integer('page', 1), self::PER_PAGE, $photos)
            ?? throw DomainError::make('resource.not_found', 404));
    }

    /** Signed CSV; the signature binds the filters and the viewer's branch scope. */
    public function export(Request $request, string $org): StreamedResponse
    {
        $orgId = DB::table('organizations')->where('ulid', $org)->value('id') ?? abort(404);
        $scope = $request->filled('branch_scope') ? array_map('intval', explode(',', (string) $request->string('branch_scope'))) : null;
        app()->setLocale(in_array($request->query('lang'), ['ar', 'en', 'ku'], true) ? $request->query('lang') : 'ar');
        $f = $this->filters($request, $orgId, $scope);
        $rows = $this->shelf->forProduct($f['product_id'] ?? null)->rows($this->reports->liveTasks($f), $orgId);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $columns = ['store', 'governorate', 'checked_at', 'task', 'product', 'sku', 'on_shelf', 'stock_level', 'price_iqd', 'reference_price_iqd', 'price_status', 'planogram_match'];
            Csv::row($out, array_map(fn ($c) => __("reports.shelf.$c"), $columns));
            foreach ($rows as $r) {
                foreach (['on_shelf', 'planogram_match'] as $k) {
                    $r[$k] = $r[$k] === null ? null : __('reports.shelf.'.($r[$k] ? 'yes' : 'no'));
                }
                foreach (['stock_level', 'price_status'] as $k) {
                    $r[$k] = $r[$k] === null ? null : __("reports.shelf.value.{$r[$k]}");
                }
                Csv::row($out, array_values($r));
            }
            fclose($out);
        }, "rafgo-shelf-{$f['from']}-{$f['to']}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{0: array, 1: Builder, 2: ShelfReport} the filters, the tasks they select, and the report narrowed to the chosen product */
    private function scoped(Request $request, int $orgId): array
    {
        $m = $this->ctx->membership();
        if (! $m || ! $this->authz->membershipHasAny($m, 'reports.view')) {
            throw DomainError::make('auth.forbidden', 403, ['permission' => 'reports.view']);
        }
        $f = $this->filters($request, $orgId, $this->authz->allowedBranchIds($m, 'reports.view'));

        return [$f, $this->reports->liveTasks($f), $this->shelf->forProduct($f['product_id'] ?? null)];
    }

    /** @param  ?list<int>  $scope  branches the viewer is limited to */
    private function filters(Request $request, int $orgId, ?array $scope): array
    {
        $d = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'governorate' => ['nullable', 'exists:governorates,code'], 'branch_id' => ['nullable', 'string'],
            'campaign_id' => ['nullable', 'string'], 'product_id' => ['nullable', 'string'], 'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $to = $d['to'] ?? now('Asia/Baghdad')->toDateString();
        $from = $d['from'] ?? now()->parse($to)->subDays(29)->toDateString();
        if (now()->parse($from)->diffInDays(now()->parse($to)) > 366) {
            throw DomainError::make('reports.range_too_long', 422);
        }
        $id = fn (string $table, ?string $ulid) => $ulid ? (DB::table($table)->where(['ulid' => $ulid, 'organization_id' => $orgId])->value('id') ?? -1) : null;
        $branch = $id('branches', $d['branch_id'] ?? null);

        return array_filter([
            'from' => $from, 'to' => $to, 'organization_id' => $orgId,
            'governorate_id' => ! empty($d['governorate']) ? DB::table('governorates')->where('code', $d['governorate'])->value('id') : null,
            'branch_ids' => $branch === null ? $scope : ($scope === null ? [$branch] : array_values(array_intersect([$branch], $scope))),
            'campaign_id' => $id('campaigns', $d['campaign_id'] ?? null),
            'product_id' => $id('products', $d['product_id'] ?? null),
        ], fn ($v) => $v !== null);
    }

    private function exportUrl(Request $request, array $f, string $org): string
    {
        $q = ['from' => $f['from'], 'to' => $f['to']] + array_filter($request->only(['governorate', 'branch_id', 'campaign_id', 'product_id']));
        // The export has its own permission, so its branch scope can be narrower than the screen's.
        $branches = $this->authz->allowedBranchIds($this->ctx->membership(), 'reports.export');
        if ($branches !== null) {
            $q['branch_scope'] = implode(',', $branches ?: [-1]);
        }

        return URL::temporarySignedRoute('reports.shelf.export', now()->addMinutes(5), ['org' => $org, 'lang' => app()->getLocale()] + $q);
    }
}
