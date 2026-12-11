<?php

namespace App\Modules\Enterprise\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\Authorizer;
use App\Modules\Enterprise\Services\Reports;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** KPI reports for organizations and the platform (REQ-RPT-001/002). Exports: CSV (Excel) and a printable page (PDF from the browser). */
class ReportController extends Controller
{
    public const DIMENSIONS = ['governorate', 'branch', 'campaign', 'brand', 'service_type', 'organization'];

    public function __construct(private TenantContext $ctx, private Authorizer $authz, private Reports $reports) {}

    public function org(Request $request, Organization $organization): JsonResponse
    {
        $m = $this->ctx->membership();
        $this->authz->authorizeMembership($m, 'reports.view');
        $f = $this->filters($request, $organization->id);
        $branches = $this->authz->allowedBranchIds($m, 'reports.view');
        if ($branches !== null) {   // branch- or region-scoped viewers only see their branches
            $f['branch_ids'] = isset($f['branch_ids']) ? array_values(array_intersect($f['branch_ids'], $branches)) : $branches;
        }

        return response()->json($this->payload($request, $f, false) + [
            'export' => $this->authz->membershipCan($m, 'reports.export') ? $this->exportUrls($request, $organization->ulid) : null,
        ]);
    }

    public function admin(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.reports.view');
        $orgId = $request->filled('organization_id') ? (DB::table('organizations')->where('ulid', $request->string('organization_id'))->value('id') ?? -1) : null;
        $f = $this->filters($request, $orgId);

        return response()->json($this->payload($request, $f, true) + ['export' => $this->exportUrls($request, 'platform')]);
    }

    /** Signed export (CSV or printable HTML). `scope` is an organization ulid or "platform". */
    public function export(Request $request, string $scope): Response|StreamedResponse
    {
        $orgId = $scope === 'platform' ? null : (DB::table('organizations')->where('ulid', $scope)->value('id') ?? abort(404));
        if ($orgId === null && $request->filled('organization_id')) {
            $orgId = DB::table('organizations')->where('ulid', $request->string('organization_id'))->value('id') ?? -1;
        }
        $f = $this->filters($request, $orgId);
        if ($request->filled('branch_scope')) {
            $f['branch_ids'] = array_map('intval', explode(',', (string) $request->string('branch_scope')));
        }
        app()->setLocale(in_array($request->query('lang'), ['ar', 'en', 'ku'], true) ? $request->query('lang') : 'ar');
        $data = $this->payload($request, $f, $scope === 'platform');
        $rows = $this->flatten($data['kpis']);

        if ($request->query('format') === 'csv') {
            return response()->streamDownload(function () use ($rows, $data) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, ['kpi', 'value'], ',', '"', '');
                foreach ($rows as $k => $v) {
                    fputcsv($out, [$k, $v], ',', '"', '');
                }
                fputcsv($out, [], ',', '"', '');
                fputcsv($out, ['day', 'posted', 'filled', 'completed', 'no_show', 'gmv_iqd', 'commission_iqd'], ',', '"', '');
                foreach ($data['series'] as $s) {
                    fputcsv($out, array_values($s), ',', '"', '');
                }
                fclose($out);
            }, "rafgo-report-{$f['from']}-{$f['to']}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $rtl = app()->getLocale() !== 'en';
        $esc = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $tr = implode('', array_map(fn ($k, $v) => '<tr><td>'.$esc(__("reports.$k") !== "reports.$k" ? __("reports.$k") : $k).'</td><td class="n">'.$esc($v).'</td></tr>', array_keys($rows), $rows));
        $html = '<!doctype html><html lang="'.app()->getLocale().'" dir="'.($rtl ? 'rtl' : 'ltr').'"><head><meta charset="utf-8"><title>RafGo</title>'
            .'<style>body{font-family:system-ui,"Noto Sans Arabic",sans-serif;margin:24px;color:#1b1b1f}h1{color:#0B5FFF;font-size:20px}table{border-collapse:collapse;width:100%}'
            .'td{border-bottom:1px solid #ddd;padding:6px}.n{text-align:end;font-variant-numeric:tabular-nums}@media print{button{display:none}}</style></head><body>'
            .'<button onclick="print()">PDF</button><h1>RafGo — '.$esc(__('reports.title')).'</h1><p>'.$esc($f['from']).' → '.$esc($f['to']).'</p><table>'.$tr.'</table></body></html>';

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'X-Frame-Options' => 'DENY']);
    }

    private function payload(Request $request, array $f, bool $platform): array
    {
        $by = in_array($request->query('by'), self::DIMENSIONS, true) ? $request->query('by') : ($platform ? 'organization' : 'governorate');

        return [
            'filters' => ['from' => $f['from'], 'to' => $f['to']],
            'kpis' => $this->reports->kpis($f, $platform),
            'series' => $this->reports->series($f),
            'breakdown' => ['by' => $by, 'rows' => $this->reports->breakdown($f, $by)],
            'refreshed_at' => $this->reports->lastRefreshedAt(),
        ];
    }

    private function filters(Request $request, ?int $orgId): array
    {
        $d = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'governorate' => ['nullable', 'exists:governorates,code'], 'region_id' => ['nullable', 'string'], 'branch_id' => ['nullable', 'string'],
            'campaign_id' => ['nullable', 'string'], 'brand_id' => ['nullable', 'string'], 'service_type' => ['nullable', 'exists:service_types,key'],
            'by' => ['nullable', Rule::in(self::DIMENSIONS)],
        ]);
        $to = $d['to'] ?? now('Asia/Baghdad')->toDateString();
        $from = $d['from'] ?? now('Asia/Baghdad')->subDays(29)->toDateString();
        if (now()->parse($from)->diffInDays(now()->parse($to)) > 366) {
            throw DomainError::make('reports.range_too_long', 422);
        }
        $id = fn (string $table, ?string $ulid) => $ulid ? (DB::table($table)->where('ulid', $ulid)->when($orgId, fn ($q) => $q->where('organization_id', $orgId))->value('id') ?? -1) : null;

        return array_filter([
            'from' => $from, 'to' => $to, 'organization_id' => $orgId,
            'governorate_id' => ! empty($d['governorate']) ? DB::table('governorates')->where('code', $d['governorate'])->value('id') : null,
            'region_id' => $id('regions', $d['region_id'] ?? null),
            'branch_ids' => ! empty($d['branch_id']) ? [$id('branches', $d['branch_id'])] : null,
            'campaign_id' => $id('campaigns', $d['campaign_id'] ?? null),
            'brand_id' => $id('brands', $d['brand_id'] ?? null),
            'service_type_id' => ! empty($d['service_type']) ? DB::table('service_types')->where('key', $d['service_type'])->value('id') : null,
        ], fn ($v) => $v !== null);
    }

    private function exportUrls(Request $request, string $scope): array
    {
        $q = array_filter($request->only(['from', 'to', 'governorate', 'region_id', 'branch_id', 'campaign_id', 'brand_id', 'service_type', 'organization_id']));
        $m = $this->ctx->membership();
        if ($m && ($branches = $this->authz->allowedBranchIds($m, 'reports.view')) !== null) {
            $q['branch_scope'] = implode(',', $branches ?: [-1]);   // the signature binds the viewer's branch scope
        }
        $lang = app()->getLocale();

        return [
            'csv' => URL::temporarySignedRoute('reports.export', now()->addMinutes(5), ['scope' => $scope, 'format' => 'csv', 'lang' => $lang] + $q),
            'print' => URL::temporarySignedRoute('reports.export', now()->addMinutes(5), ['scope' => $scope, 'format' => 'html', 'lang' => $lang] + $q),
        ];
    }

    private function flatten(array $kpis): array
    {
        $out = [];
        foreach ($kpis as $k => $v) {
            if (is_array($v) && isset($v['unavailable'])) {
                $out[$k] = __('reports.unavailable');
            } elseif (is_array($v)) {
                foreach ($v as $sub => $x) {
                    $out["$k.$sub"] = $x;
                }
            } else {
                $out[$k] = $v ?? '—';
            }
        }

        return $out;
    }
}
