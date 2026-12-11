<?php

namespace App\Modules\Enterprise\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Enterprise\Models\ImportJob;
use App\Modules\Enterprise\Models\Product;
use App\Modules\Enterprise\Support\SheetReader;
use App\Modules\Marketplace\Services\Tasks;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\OrganizationMembership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Excel/CSV bulk import (REQ-TSK-003, REQ-PRD-001). Every import can run as a dry run first. The real run is
 * all-or-nothing: rows are written inside one transaction and any row error rolls everything back, so a file
 * is never half imported. Each error names the sheet row, the column and the reason.
 */
class Importer
{
    public const TASK_COLUMNS = ['title', 'service_type', 'retail_id', 'branch', 'starts_at', 'ends_at', 'required_workers', 'pay_per_worker_iqd',
        'assignment_method', 'payment_term', 'payment_term_days', 'description', 'brand', 'skus', 'campaign'];

    public const PRODUCT_COLUMNS = ['sku', 'name', 'barcode', 'brand', 'category', 'packaging', 'unit_of_measure', 'reference_price_iqd', 'display_instructions', 'storage_instructions'];

    public function __construct(private readonly Tasks $tasks, private readonly Catalog $catalog, private readonly AuditLogger $audit) {}

    /** @param  array  $taskRules  validation rules for one task (from the task API) */
    public function run(string $kind, string $path, string $filename, bool $dryRun, OrganizationMembership $by, array $taskRules = []): ImportJob
    {
        $sheet = SheetReader::read($path, $filename);
        $required = $kind === 'tasks' ? ['title', 'service_type', 'starts_at', 'ends_at', 'required_workers', 'pay_per_worker_iqd'] : ['sku', 'name'];
        if ($missing = array_values(array_diff($required, $sheet['headers']))) {
            throw DomainError::make('import.missing_columns', 422, ['columns' => implode(', ', $missing)], ['missing' => $missing]);
        }
        if (! $sheet['rows']) {
            throw DomainError::make('import.empty', 422);
        }
        $errors = [];
        $created = [];
        try {
            DB::transaction(function () use ($kind, $sheet, $by, $taskRules, $dryRun, &$errors, &$created) {
                foreach ($sheet['rows'] as $rowNo => $row) {
                    try {
                        $created[] = $kind === 'tasks' ? $this->taskRow($row, $by, $taskRules) : $this->productRow($row, $by);
                    } catch (ValidationException $e) {
                        foreach ($e->errors() as $field => $messages) {
                            $errors[] = ['row' => $rowNo, 'column' => $this->column($field), 'message' => $messages[0]];
                        }
                    } catch (DomainError $e) {
                        $errors[] = ['row' => $rowNo, 'column' => $e->extra['column'] ?? null, 'message' => __('errors.'.$e->errorCode, $e->params), 'code' => $e->errorCode];
                    }
                }
                if ($errors || $dryRun) {
                    throw new ImportRollback;
                }
            });
        } catch (ImportRollback) {
            // dry run, or at least one row failed: nothing is kept
        }
        $imported = ! $dryRun && ! $errors;
        $job = ImportJob::create([
            'organization_id' => $by->organization_id, 'kind' => $kind, 'dry_run' => $dryRun, 'status' => $errors ? 'invalid' : ($dryRun ? 'valid' : 'imported'),
            'filename' => mb_substr($filename, 0, 200), 'file_hash' => hash_file('sha256', $path), 'total_rows' => count($sheet['rows']),
            'error_rows' => count(array_unique(array_column($errors, 'row'))), 'errors' => array_slice($errors, 0, 500),
            'result' => $imported ? ['created' => count($created), 'ids' => array_slice($created, 0, 1000)] : null,
            'created_by_membership_id' => $by->id,
        ]);
        if ($imported) {
            $this->audit->record("import.$kind", $job, null, ['rows' => count($created), 'file' => $job->filename]);
        }

        return $job;
    }

    public function present(ImportJob $j): array
    {
        return ['id' => $j->ulid, 'kind' => $j->kind, 'dry_run' => $j->dry_run, 'status' => $j->status, 'filename' => $j->filename,
            'total_rows' => $j->total_rows, 'error_rows' => $j->error_rows, 'errors' => $j->errors, 'result' => $j->result,
            'created_at' => $j->created_at?->toIso8601String()];
    }

    private function taskRow(array $row, OrganizationMembership $by, array $rules): string
    {
        $orgId = $by->organization_id;
        $data = array_filter([
            'title' => $row['title'] ?? null, 'service_type' => $row['service_type'] ?? null, 'description' => $row['description'] ?? null,
            'starts_at' => isset($row['starts_at']) ? SheetReader::dateTime($row['starts_at']) : null,
            'ends_at' => isset($row['ends_at']) ? SheetReader::dateTime($row['ends_at']) : null,
            'required_workers' => $row['required_workers'] ?? null, 'pay_per_worker_iqd' => $row['pay_per_worker_iqd'] ?? null,
            'assignment_method' => ($row['assignment_method'] ?? '') ?: 'application', 'payment_term' => ($row['payment_term'] ?? '') ?: 'end_of_day',
            'payment_term_days' => $row['payment_term_days'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');
        foreach (['required_workers', 'pay_per_worker_iqd', 'payment_term_days'] as $k) {
            if (isset($data[$k]) && is_numeric($data[$k])) {
                $data[$k] = (int) $data[$k];
            }
        }
        if (! empty($row['retail_id'])) {
            $data['retail_location_id'] = DB::table('retail_locations')->where('retail_code', $row['retail_id'])->whereNull('merged_into_id')->value('ulid')
                ?? throw DomainError::make('import.unknown_value', 422, ['value' => $row['retail_id']], ['column' => 'retail_id']);
        } elseif (! empty($row['branch'])) {
            $b = $row['branch'];
            $data['branch_id'] = DB::table('branches')->where('organization_id', $orgId)->whereNull('deleted_at')
                ->where(fn ($q) => $q->where('ulid', $b)->orWhere('name->ar', $b)->orWhere('name->en', $b))->value('ulid')
                ?? throw DomainError::make('import.unknown_value', 422, ['value' => $b], ['column' => 'branch']);
        } else {
            throw DomainError::make('import.location_required', 422, [], ['column' => 'retail_id']);
        }
        if (! empty($row['brand'])) {
            $data['brand_id'] = DB::table('brands')->where(['organization_id' => $orgId, 'name' => $row['brand']])->value('ulid')
                ?? throw DomainError::make('import.unknown_value', 422, ['value' => $row['brand']], ['column' => 'brand']);
        }
        if (! empty($row['skus'])) {
            $skus = array_values(array_filter(array_map('trim', preg_split('/[,،;]/u', $row['skus']))));
            $ids = DB::table('products')->where('organization_id', $orgId)->whereIn('sku', $skus)->pluck('ulid', 'sku');
            if ($unknown = array_diff($skus, $ids->keys()->all())) {
                throw DomainError::make('import.unknown_value', 422, ['value' => implode(', ', $unknown)], ['column' => 'skus']);
            }
            $data['product_ids'] = $ids->values()->all();
        }
        $links = [];
        if (! empty($row['campaign'])) {
            $links['campaign_id'] = DB::table('campaigns')->where(['organization_id' => $orgId, 'name' => $row['campaign']])->value('id')
                ?? throw DomainError::make('import.unknown_value', 422, ['value' => $row['campaign']], ['column' => 'campaign']);
        }
        $data = Validator::make($data, $rules)->validate();
        if (strtotime($data['ends_at']) - strtotime($data['starts_at']) > 86400) {
            throw DomainError::make('tasks.too_long', 422, [], ['column' => 'ends_at']);
        }

        return $this->tasks->createDraft($data, $by, $links ? 'campaign_item' : 'single', $links)->ulid;
    }

    private function productRow(array $row, OrganizationMembership $by): string
    {
        $data = Validator::make($row, [
            'sku' => ['required', 'string', 'max:80'], 'name' => ['required', 'string', 'max:200'], 'barcode' => ['nullable', 'regex:/^[0-9]{6,14}$/'],
            'packaging' => ['nullable', 'string', 'max:120'], 'unit_of_measure' => ['nullable', 'string', 'max:30'],
            'reference_price_iqd' => ['nullable', 'integer', 'min:0'], 'display_instructions' => ['nullable', 'string', 'max:2000'],
            'storage_instructions' => ['nullable', 'string', 'max:2000'], 'brand' => ['nullable', 'string', 'max:150'], 'category' => ['nullable', 'string', 'max:150'],
        ])->validate();
        $orgId = $by->organization_id;
        $attrs = array_filter(array_intersect_key($data, array_flip(Catalog::PRODUCT_FIELDS)), fn ($v) => $v !== null && $v !== '');
        if (! empty($data['brand'])) {   // brands and categories named in the file are created on the fly
            $attrs['brand_id'] = DB::table('brands')->where(['organization_id' => $orgId, 'name' => $data['brand']])->value('ulid')
                ?? $this->catalog->brand($orgId, $data['brand'])->ulid;
        }
        if (! empty($data['category'])) {
            $attrs['category_id'] = DB::table('product_categories')->where(['organization_id' => $orgId, 'name' => $data['category']])->value('ulid')
                ?? $this->catalog->category($orgId, $data['category'])->ulid;
        }
        $existing = Product::where(['organization_id' => $orgId, 'sku' => $data['sku']])->first();   // same SKU = update

        return $this->catalog->saveProduct($orgId, $attrs, $existing)->ulid;
    }

    private function column(string $field): string
    {
        return ['retail_location_id' => 'retail_id', 'branch_id' => 'branch', 'brand_id' => 'brand', 'product_ids' => 'skus'][$field] ?? explode('.', $field)[0];
    }
}

/** Internal signal that unwinds the import transaction. */
final class ImportRollback extends \Exception {}
