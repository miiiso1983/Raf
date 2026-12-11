<?php

namespace App\Modules\Enterprise\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\Authorizer;
use App\Modules\Enterprise\Models\ImportJob;
use App\Modules\Enterprise\Services\Importer;
use App\Modules\Marketplace\Http\Controllers\Concerns;
use App\Modules\Shared\Support\Csv;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Excel/CSV bulk import with dry run and row errors (REQ-TSK-003, REQ-PRD-001). */
class ImportController extends Controller
{
    use Concerns;

    public function __construct(private TenantContext $ctx, private Authorizer $authz, private Importer $importer) {}

    public function index(Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.view');

        return response()->json(['data' => ImportJob::where('organization_id', $organization->id)->orderByDesc('id')->limit(30)->get()
            ->map(fn ($j) => collect($this->importer->present($j))->except('errors')->all())]);
    }

    public function show(Organization $organization, string $import): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.view');

        return response()->json($this->importer->present(ImportJob::where(['ulid' => $import, 'organization_id' => $organization->id])->firstOrFail()));
    }

    public function store(Request $request, Organization $organization): JsonResponse
    {
        $m = $this->ctx->membership();
        $d = $request->validate(['kind' => ['required', Rule::in(['tasks', 'products'])], 'dry_run' => ['required', 'boolean'],
            'file' => ['required', 'file', 'max:5120', 'mimes:xlsx,csv,txt']]);
        $this->authz->authorizeMembership($m, $d['kind'] === 'tasks' ? 'tasks.import_excel' : 'catalog.manage');
        if ($d['kind'] === 'tasks') {
            $this->authz->authorizeMembership($m, 'tasks.create_draft');
        }
        $file = $request->file('file');
        $job = $this->importer->run($d['kind'], $file->getRealPath(), $file->getClientOriginalName(), $request->boolean('dry_run'), $m,
            $d['kind'] === 'tasks' ? $this->taskRules(true) : []);

        return response()->json($this->importer->present($job), $job->status === 'imported' ? 201 : 200);
    }

    /** A CSV template with the expected header row (opens in Excel; UTF-8 BOM keeps Arabic readable). */
    public function template(Organization $organization, string $kind): StreamedResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.view');
        $cols = $kind === 'products' ? Importer::PRODUCT_COLUMNS : Importer::TASK_COLUMNS;
        $example = $kind === 'products'
            ? ['SKU-001', 'مثال منتج', '6291234567890', 'Brand', 'Category', '24 x 250ml', 'carton', '12000', '', '']
            : ['ترتيب رفوف', 'shelf_merchandising', 'RG-XXXX-XXXX', '', now()->addDays(3)->format('Y-m-d').' 09:00', now()->addDays(3)->format('Y-m-d').' 13:00', '2', '25000', 'application', 'end_of_day', '', '', '', '', ''];

        return response()->streamDownload(function () use ($cols, $example) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            Csv::row($out, $cols);
            Csv::row($out, $example);
            fclose($out);
        }, "rafgo-$kind-template.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
