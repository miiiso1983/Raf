<?php

namespace Tests\Feature\Phase8;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Phase5\EnterpriseHelpers;
use Tests\TestCase;

/** Shelf condition report (ADR-073): REQ-SOP-001 product groups, REQ-RPT-001, REQ-PRD-001, REQ-EVD-010. */
class ShelfReportTest extends TestCase
{
    use EnterpriseHelpers, RefreshDatabase;

    private function product(string $org, string $token, string $sku, ?int $price): array
    {
        $ulid = $this->api($token, $org, 'POST', '/products', ['sku' => $sku, 'name' => "منتج $sku", 'reference_price_iqd' => $price])->assertCreated()->json('id');

        return [$ulid, (int) DB::table('products')->where('ulid', $ulid)->value('id')];
    }

    /** A booked, started visit for an existing organization. */
    private function visit(string $org, string $token, array $over): array
    {
        $task = $this->publishedTask($org, $token, $over);
        [$worker] = $this->verifiedWorker();
        $assignment = $this->book($worker, $task)->assertCreated()->json('id');
        $c = compact('org', 'token', 'task', 'worker', 'assignment');
        $this->travelTo(DB::table('tasks')->where('ulid', $task)->value('starts_at'));
        $this->checkIn($c)->assertSuccessful();
        if (DB::table('task_slots as s')->join('assignments as a', 'a.task_slot_id', '=', 's.id')->where('a.ulid', $assignment)->value('s.execution_status') !== 'in_progress') {
            $this->as($worker, 'worker')->postJson("/api/v1/me/assignments/$assignment/start")->assertSuccessful();
        }

        return $c;
    }

    private function submit(array $c, array $answers, int $seed)
    {
        $this->upload($c, 'before', 'before_photos', $seed)->assertCreated();
        $this->upload($c, 'after', 'after_photos', $seed + 1)->assertCreated();

        return $this->as($c['worker'], 'worker')->withHeaders($this->key())->postJson("/api/v1/me/assignments/{$c['assignment']}/submit", ['answers' => $answers]);
    }

    private function approve(array $c): void
    {
        $this->requester($c, 'POST', '/approve', ['review_version' => $this->requester($c, 'GET', '')->json('review_version')])->assertOk();
    }

    public function test_per_product_checks_become_a_store_report_with_photos(): void
    {
        [$org, $token] = $this->verifiedOrg();
        [$cola, $c1] = $this->product($org, $token, 'COLA', 1000);
        [$chips, $c2] = $this->product($org, $token, 'CHIPS', 500);
        [$water, $c3] = $this->product($org, $token, 'WATER', null);
        $c = $this->visit($org, $token, ['sop_template_id' => $this->templateId('shelf_condition'), 'product_ids' => [$cola, $chips, $water], 'required_workers' => 2]);

        // Editing the task's products after booking does not change the worker's form.
        $this->api($token, $org, 'PATCH', "/tasks/{$c['task']}", ['product_ids' => [$cola]])->assertOk();
        $sections = collect($this->work($c)->json('sop.sections'));
        $this->assertSame(['arrival', "work__p$c2", "work__p$c1", "work__p$c3", 'finish'], $sections->pluck('key')->all());
        $this->assertSame("product_available__p$c1", $sections[2]['fields'][1]['show_if']['field']);
        $this->assertStringContainsString('منتج COLA', $sections[2]['fields'][2]['label']['ar']);

        $answers = [
            "product_available__p$c1" => true, "stock_level__p$c1" => 'full', "shelf_price__p$c1" => 1000,
            "product_available__p$c2" => true, "stock_level__p$c2" => 'partial', "shelf_price__p$c2" => 750,
            "product_available__p$c3" => false,
        ];
        $this->submit($c, array_diff_key($answers, ["shelf_price__p$c2" => 1]), 10)->assertStatus(422)->assertJsonPath("fields.shelf_price__p$c2", 'required');
        $this->as($c['worker'], 'worker')->withHeaders($this->key())->postJson("/api/v1/me/assignments/{$c['assignment']}/submit", ['answers' => $answers])->assertOk()
            ->assertJsonPath('alerts.0.key', "out_of_stock__p$c3");

        // Work under review is announced but not counted.
        $this->api($token, $org, 'GET', '/reports/shelf')->assertOk()->assertJsonPath('summary.visits', 0)->assertJsonPath('summary.awaiting_review', 1)
            ->assertJsonPath('summary.availability', null)->assertJsonPath('stores.data', []);
        $this->approve($c);
        // A later price change does not rewrite what was found on the shelf.
        $this->api($token, $org, 'PATCH', "/products/$cola", ['reference_price_iqd' => 9000])->assertOk();

        $r = $this->api($token, $org, 'GET', '/reports/shelf')->assertOk()
            ->assertJsonPath('summary.visits', 1)->assertJsonPath('summary.stores', 1)->assertJsonPath('summary.awaiting_review', 0)
            ->assertJsonPath('summary.stock_checks', 3)->assertJsonPath('summary.out_of_stock', 1)->assertJsonPath('summary.availability', 66.7)
            ->assertJsonPath('summary.price_checks', 2)->assertJsonPath('summary.price_mismatches', 1)->assertJsonPath('summary.price_compliance', 50)
            ->assertJsonPath('products.total', 3)->assertJsonPath('products.data.0.sku', 'WATER')->assertJsonPath('products.data.0.availability', 0)
            ->assertJsonPath('stores.data.0.name', 'الكرادة داخل')->assertJsonPath('stores.data.0.last_visit.photos', null);
        $key = $r->json('stores.data.0.key');
        $s = $this->api($token, $org, 'GET', "/reports/shelf/stores/$key")->assertOk()->assertJsonCount(1, 'visits')
            ->assertJsonCount(1, 'visits.0.photos.before')->assertJsonCount(1, 'visits.0.photos.after');
        $this->assertSame(['CHIPS' => 'high', 'COLA' => 'ok', 'WATER' => null], collect($s->json('visits.0.checks'))->pluck('price_status', 'product.sku')->all());
        $this->get($s->json('visits.0.photos.before.0.url'))->assertOk();

        $this->api($token, $org, 'GET', "/reports/shelf?product_id=$water")->assertJsonPath('summary.stock_checks', 1)->assertJsonPath('summary.availability', 0);
        $this->api($token, $org, 'GET', '/reports/shelf?governorate=BSR')->assertJsonPath('summary.visits', 0);
        // The KPI page now has these numbers too.
        $this->api($token, $org, 'GET', '/reports/kpis')->assertJsonPath('kpis.product_availability', 66.7)->assertJsonPath('kpis.stock_out_rate', 33.3)
            ->assertJsonPath('kpis.price_compliance', 50)->assertJsonPath('kpis.planogram_compliance.unavailable', 'needs_planogram_checks');

        $csv = $this->get($r->json('export'))->assertOk()->streamedContent();
        $this->assertStringContainsString('CHIPS', $csv);
        $this->assertSame(4, substr_count(trim($csv), "\n") + 1);
        $this->get(preg_replace('/signature=\w+/', 'signature=bad', $r->json('export')))->assertStatus(403);

        // The organization can accept small differences.
        DB::table('organization_settings')->insert(['organization_id' => DB::table('organizations')->where('ulid', $org)->value('id'), 'key' => 'reports.price_tolerance_pct', 'value' => '50', 'created_at' => now(), 'updated_at' => now()]);
        $this->api($token, $org, 'GET', '/reports/shelf')->assertJsonPath('summary.price_compliance', 100);

        // Another company sees nothing of it.
        [$other, $t2] = $this->verifiedOrg();
        $this->api($t2, $other, 'GET', '/reports/shelf')->assertOk()->assertJsonPath('summary.visits', 0);
        $this->api($t2, $other, 'GET', "/reports/shelf/stores/$key")->assertNotFound();
        $this->api($t2, $org, 'GET', '/reports/shelf')->assertNotFound();
    }

    public function test_corrected_work_counts_once_and_older_templates_count_too(): void
    {
        [$org, $token] = $this->verifiedOrg();
        [$cola] = $this->product($org, $token, 'COLA', 1000);
        $c = $this->visit($org, $token, ['sop_template_id' => $this->templateId('price_monitoring'), 'product_ids' => [$cola]]);
        $this->upload($c, 'other', 'price_tag_photo', 30)->assertCreated();
        $this->submit($c, ['shelf_price' => 1500, 'price_tag_present' => true], 31)->assertOk();
        $this->requester($c, 'POST', '/request-correction', ['review_version' => $this->requester($c, 'GET', '')->json('review_version'), 'items' => ['shelf_price'], 'reason' => 'السعر غير صحيح'])->assertOk();
        $this->as($c['worker'], 'worker')->withHeaders($this->key())->postJson("/api/v1/me/assignments/{$c['assignment']}/submit", ['answers' => ['shelf_price' => 1000, 'price_tag_present' => true]])->assertOk();
        $this->approve($c);
        $this->assertSame(2, DB::table('shelf_checks')->count());
        $this->api($token, $org, 'GET', '/reports/shelf')->assertJsonPath('summary.price_checks', 1)->assertJsonPath('summary.price_compliance', 100)
            ->assertJsonPath('summary.availability', null)->assertJsonPath('products.data.0.sku', 'COLA');
    }

    public function test_a_shelf_without_products_and_branch_scope(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $branch = $this->createBranch($org, $token, self::SITE['lat'], self::SITE['lng']);
        $other = $this->createBranch($org, $token);
        $c = $this->visit($org, $token, ['branch_id' => $branch, 'sop_template_id' => $this->templateId('shelf_condition')]);
        $this->assertContains('product_available', array_column($this->work($c)->json('sop.sections.1.fields'), 'key'));
        $this->submit($c, ['product_available' => true, 'stock_level' => 'empty', 'shelf_price' => 250], 50)->assertOk();
        $this->approve($c);
        $this->api($token, $org, 'GET', '/reports/shelf')->assertJsonPath('summary.out_of_stock', 1)->assertJsonPath('products.data', [])
            ->assertJsonPath('stores.data.0.key', "b-$branch")->assertJsonPath('stores.data.0.last_visit.checks.0.price_status', 'no_reference');
        $this->api($token, $org, 'GET', '/reports/kpis')->assertJsonPath('kpis.price_compliance.unavailable', 'needs_reference_prices');

        $id = fn (string $ulid) => (int) DB::table('branches')->where('ulid', $ulid)->value('id');
        [$mine] = $this->member($org, 'supervisor', 'branch', $id($branch));
        [$theirs] = $this->member($org, 'supervisor', 'branch', $id($other));
        $this->api($mine, $org, 'GET', '/reports/shelf')->assertOk()->assertJsonPath('summary.visits', 1);
        $this->api($theirs, $org, 'GET', '/reports/shelf')->assertOk()->assertJsonPath('summary.visits', 0);
        $this->api($theirs, $org, 'GET', "/reports/shelf?branch_id=$branch")->assertOk()->assertJsonPath('summary.visits', 0);
        $this->api($theirs, $org, 'GET', "/reports/shelf/stores/b-$branch")->assertNotFound();
    }
}
