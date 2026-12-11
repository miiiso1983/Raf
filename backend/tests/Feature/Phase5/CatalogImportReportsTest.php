<?php

namespace Tests\Feature\Phase5;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use ZipArchive;

/** REQ-PRD-001/002, REQ-TSK-003, REQ-CMP-001, REQ-RPT-001/002. */
class CatalogImportReportsTest extends TestCase
{
    use EnterpriseHelpers, RefreshDatabase;

    /** Builds a real .xlsx (shared strings + inline strings + numbers) for the importer. */
    private function xlsx(array $rows): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Data" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="worksheet" Target="worksheets/data.xml"/></Relationships>');
        $shared = [];
        $xmlRows = '';
        foreach ($rows as $i => $row) {
            $cells = '';
            foreach (array_values($row) as $j => $v) {
                $ref = chr(65 + $j).($i + 1);
                if (is_int($v)) {
                    $cells .= "<c r=\"$ref\"><v>$v</v></c>";
                } elseif ($j % 2) {
                    $cells .= "<c r=\"$ref\" t=\"inlineStr\"><is><t>".htmlspecialchars($v).'</t></is></c>';
                } else {
                    $shared[] = $v;
                    $cells .= "<c r=\"$ref\" t=\"s\"><v>".(count($shared) - 1).'</v></c>';
                }
            }
            $xmlRows .= '<row r="'.($i + 1).'">'.$cells.'</row>';
        }
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.implode('', array_map(fn ($s) => '<si><t>'.htmlspecialchars($s).'</t></si>', $shared)).'</sst>');
        $zip->addFromString('xl/worksheets/data.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$xmlRows.'</sheetData></worksheet>');
        $zip->close();

        return new UploadedFile($path, 'products.xlsx', null, null, true);
    }

    private function upload(string $token, string $org, string $kind, UploadedFile $file, bool $dry)
    {
        return $this->as($token, 'org:'.$org)->post("/api/v1/organizations/$org/imports", ['kind' => $kind, 'dry_run' => $dry ? '1' : '0', 'file' => $file], ['Accept' => 'application/json']);
    }

    public function test_catalog_products_import_and_public_api(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $brand = $this->api($token, $org, 'POST', '/brands', ['name' => 'Rafidain Juice'])->assertCreated()->json('id');
        $this->api($token, $org, 'POST', '/brands', ['name' => 'Rafidain Juice'])->assertStatus(409);
        $this->api($token, $org, 'POST', '/products', ['sku' => 'RJ-1', 'name' => 'عصير برتقال 1 لتر', 'barcode' => '6291234567890', 'brand_id' => $brand, 'reference_price_iqd' => 1500])->assertCreated();

        $rows = [['sku', 'name', 'barcode', 'brand', 'reference_price_iqd'],
            ['RJ-2', 'عصير تفاح', '6291234567891', 'Rafidain Juice', 1750],
            ['RJ-3', 'Mango', 'abc', 'New Brand', 2000],
            ['RJ-1', 'عصير برتقال 1 لتر (محدث)', '6291234567890', 'Rafidain Juice', 1600]];
        $dry = $this->upload($token, $org, 'products', $this->xlsx($rows), true)->assertOk()
            ->assertJsonPath('status', 'invalid')->assertJsonPath('total_rows', 3)->assertJsonPath('error_rows', 1)
            ->assertJsonPath('errors.0.row', 3)->assertJsonPath('errors.0.column', 'barcode');
        $this->assertSame(1, DB::table('products')->count(), 'dry run writes nothing');
        // A failing real run is all-or-nothing as well.
        $this->upload($token, $org, 'products', $this->xlsx($rows), false)->assertOk()->assertJsonPath('status', 'invalid');
        $this->assertSame(1, DB::table('products')->count());
        $rows[2][2] = '6291234567892';
        $this->upload($token, $org, 'products', $this->xlsx($rows), true)->assertOk()->assertJsonPath('status', 'valid');
        $this->upload($token, $org, 'products', $this->xlsx($rows), false)->assertCreated()->assertJsonPath('status', 'imported')->assertJsonPath('result.created', 3);
        $this->assertSame(3, DB::table('products')->count());   // RJ-1 updated, not duplicated
        $this->assertSame(1600, (int) DB::table('products')->where('sku', 'RJ-1')->value('reference_price_iqd'));
        $this->assertTrue(DB::table('brands')->where('name', 'New Brand')->exists());
        $this->api($token, $org, 'GET', '/products?barcode=6291234567891')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.brand.name', 'Rafidain Juice');

        // REQ-PRD-002: API key shown once, hashed at rest, scoped to its organization, revocable.
        $key = $this->api($token, $org, 'POST', '/api-keys', ['name' => 'ERP', 'scopes' => ['catalog.read']])->assertCreated();
        $plain = $key->json('token');
        $this->assertFalse(DB::table('api_keys')->where('secret_hash', explode('.', $plain)[1])->exists());
        [$other, $otherToken] = $this->verifiedOrg();
        $this->api($otherToken, $other, 'POST', '/products', ['sku' => 'X-1', 'name' => 'Other org'])->assertCreated();
        $this->withHeader('Authorization', "Bearer $plain")->getJson('/api/v1/public/products')->assertOk()->assertJsonPath('meta.total', 3);
        $this->withHeader('Authorization', "Bearer $plain")->getJson('/api/v1/public/products?sku=X-1')->assertOk()->assertJsonPath('meta.total', 0);
        $this->withHeader('Authorization', 'Bearer '.explode('.', $plain)[0].'.wrong')->getJson('/api/v1/public/products')->assertStatus(401);
        $this->api($token, $org, 'DELETE', '/api-keys/'.$key->json('id'))->assertOk();
        $this->withHeader('Authorization', "Bearer $plain")->getJson('/api/v1/public/products')->assertStatus(401);
    }

    public function test_task_import_csv_dry_run_row_errors_and_all_or_nothing(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $branch = $this->createBranch($org, $token);
        $branchName = json_decode(DB::table('branches')->where('ulid', $branch)->value('name'), true)['ar'];
        $this->api($token, $org, 'POST', '/products', ['sku' => 'P-1', 'name' => 'Cola'])->assertCreated();
        $day = now()->addDays(3)->format('Y-m-d');
        $csv = "\xEF\xBB\xBFtitle,service_type,branch,starts_at,ends_at,required_workers,pay_per_worker_iqd,skus\n"
            ."زيارة 1,shelf_merchandising,$branchName,$day 09:00,$day 12:00,2,25000,P-1\n"
            ."زيارة 2,shelf_merchandising,$branch,$day 09:00,$day 12:00,1,0,\n"
            ."زيارة 3,unknown_type,$branch,$day 09:00,$day 12:00,1,20000,P-9\n";
        $file = fn () => UploadedFile::fake()->createWithContent('tasks.csv', $csv);
        $r = $this->upload($token, $org, 'tasks', $file(), true)->assertOk()->assertJsonPath('status', 'invalid')->assertJsonPath('error_rows', 2);
        $cols = collect($r->json('errors'))->map(fn ($e) => $e['row'].':'.$e['column'])->all();
        $this->assertContains('3:pay_per_worker_iqd', $cols);
        $this->assertContains('4:skus', $cols);
        $this->assertSame(0, DB::table('tasks')->count());

        $good = implode("\n", array_slice(explode("\n", $csv), 0, 2))."\n";
        $this->upload($token, $org, 'tasks', UploadedFile::fake()->createWithContent('tasks.csv', $good), false)->assertCreated()->assertJsonPath('result.created', 1);
        $t = DB::table('tasks')->first();
        $this->assertSame(['draft', 2], [$t->posting_status, (int) $t->required_workers]);
        $this->assertSame(1, DB::table('task_products')->where('task_id', $t->id)->count());
        $this->api($token, $org, 'GET', '/imports')->assertOk()->assertJsonCount(2, 'data');
        $this->api($token, $org, 'GET', '/imports/templates/tasks')->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->upload($token, $org, 'tasks', UploadedFile::fake()->createWithContent('t.csv', "title,starts_at\nx,y\n"), true)->assertStatus(422)->assertJsonPath('code', 'import.missing_columns');

        [$viewer] = $this->member($org, 'viewer');
        $this->upload($viewer, $org, 'tasks', UploadedFile::fake()->createWithContent('tasks.csv', $good), true)->assertStatus(403);
    }

    public function test_campaign_screens_and_kpi_reports_from_real_data(): void
    {
        $c = $this->approvedWork();
        [$org, $token] = [$c['org'], $c['token']];
        $brand = $this->api($token, $org, 'POST', '/brands', ['name' => 'Zain Cola'])->json('id');
        $loc = $this->as($token, 'org:'.$org)->postJson('/api/v1/retail-locations', [
            'name' => ['ar' => 'سوق تجربة '.uniqid()], 'store_type' => 'supermarket', 'location' => ['lat' => 33.312, 'lng' => 44.42], 'governorate_code' => 'BGD', 'confirm_new' => true,
        ])->assertCreated()->json('id');
        $campaign = $this->api($token, $org, 'POST', '/campaigns', ['name' => 'Ramadan display', 'locations' => [$loc],
            'task' => collect($this->taskPayload())->except(['location', 'governorate_code', 'address'])->all()])->assertCreated()->json('id');
        $this->api($token, $org, 'PATCH', "/campaigns/$campaign", ['brand_id' => $brand, 'kpi_targets' => ['fill_rate' => 90], 'description' => 'End caps'])->assertOk()
            ->assertJsonPath('brand.name', 'Zain Cola')->assertJsonPath('kpi_targets.fill_rate', 90)->assertJsonPath('progress.drafts', 1);
        $this->api($token, $org, 'GET', '/campaigns')->assertOk()->assertJsonPath('data.0.name', 'Ramadan display');

        // Reports read the summary table only after the refresh job (REQ-RPT-002).
        $this->api($token, $org, 'GET', '/reports/kpis')->assertOk()->assertJsonPath('kpis.slots_posted', 0);
        $this->artisan('rafgo:reports:refresh')->assertExitCode(0);
        $r = $this->api($token, $org, 'GET', '/reports/kpis?by=service_type')->assertOk();
        $r->assertJsonPath('kpis.slots_posted', 1)->assertJsonPath('kpis.slots_filled', 1)->assertJsonPath('kpis.slots_completed', 1)
            ->assertJsonPath('kpis.fill_rate', 100)->assertJsonPath('kpis.completion_rate', 100)->assertJsonPath('kpis.gross_merchandise_value_iqd', 25000)
            ->assertJsonPath('kpis.active_workers', 1)->assertJsonPath('kpis.stock_out_rate.unavailable', 'needs_shelf_audit_forms')
            ->assertJsonPath('breakdown.rows.0.posted', 1);
        $this->assertGreaterThan(0, $r->json('kpis.commission_iqd'));
        // Filters narrow the summary; another org sees nothing of this one.
        $this->api($token, $org, 'GET', '/reports/kpis?governorate=BSR')->assertJsonPath('kpis.slots_posted', 0);
        [$o2, $t2] = $this->verifiedOrg();
        $this->api($t2, $o2, 'GET', '/reports/kpis')->assertJsonPath('kpis.slots_posted', 0);

        // Exports: signed CSV and printable page.
        $csv = $this->get($r->json('export.csv'))->assertOk();
        $this->assertStringContainsString('fill_rate,100', $csv->streamedContent());
        $this->get($r->json('export.print'))->assertOk()->assertSee('Fill rate %', false);
        $this->get(preg_replace('/signature=\w+/', 'signature=bad', $r->json('export.csv')))->assertStatus(403);

        // Platform view.
        [, $admin] = $this->platformStaff('super_admin');
        $this->as($admin)->getJson('/api/v1/admin/reports/kpis')->assertOk()->assertJsonPath('kpis.active_companies', 1)->assertJsonPath('kpis.platform_revenue_iqd', $r->json('kpis.commission_iqd'));
        $this->as($t2, 'org:'.$o2)->getJson('/api/v1/admin/reports/kpis')->assertNotFound();
    }
}
