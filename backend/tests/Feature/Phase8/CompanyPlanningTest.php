<?php

namespace Tests\Feature\Phase8;

use App\Modules\Marketplace\Services\Booking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Phase5\EnterpriseHelpers;
use Tests\TestCase;

/** Booking calendar, waiting list views, branch hours, campaign bulk drafts and planograms (ADR-069). */
class CompanyPlanningTest extends TestCase
{
    use EnterpriseHelpers, RefreshDatabase;

    private function branch(string $org, string $token, string $name = 'فرع الكرادة'): string
    {
        return $this->api($token, $org, 'POST', '/branches', ['name' => ['ar' => $name], 'location' => ['lat' => 33.3120, 'lng' => 44.4200], 'governorate_code' => 'BGD'])->assertCreated()->json('id');
    }

    /** Covers REQ-ASG-012: overlap by Baghdad day, night shifts on both days, cancelled bookings gone, branch scope, other companies blind. */
    public function test_company_calendar_shows_confirmed_bookings_by_baghdad_day(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $branch = $this->branch($org, $token);
        $day = now('Asia/Baghdad')->addDays(4)->startOfDay();
        $night = $this->publishedTask($org, $token, ['branch_id' => $branch, 'title' => 'جرد ليلي', 'starts_at' => $day->copy()->setTime(22, 0)->toIso8601String(), 'ends_at' => $day->copy()->addDay()->setTime(2, 0)->toIso8601String()]);
        [$w] = $this->verifiedWorker();
        $assignment = $this->book($w, $night)->assertCreated()->json('id');
        $this->publishedTask($org, $token, ['title' => 'بلا حجز', 'starts_at' => $day->copy()->setTime(9, 0)->toIso8601String(), 'ends_at' => $day->copy()->setTime(12, 0)->toIso8601String()]);

        $on = fn (string $t, $from, $to = null) => $this->api($t, $org, 'GET', '/calendar/bookings?from='.$from->toDateString().'&to='.($to ?? $from)->toDateString());
        $on($token, $day)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $assignment)->assertJsonPath('data.0.task.title', 'جرد ليلي')
            ->assertJsonPath('data.0.task.place.ar', 'فرع الكرادة')->assertJsonPath('data.0.worker.name', 'علي الربيعي')->assertJsonPath('meta.truncated', false);
        $on($token, $day->copy()->addDay())->assertJsonCount(1, 'data');
        $on($token, $day->copy()->subDay())->assertJsonCount(0, 'data');
        $on($token, $day->copy()->addDays(2))->assertJsonCount(0, 'data');
        $on($token, $day, $day->copy()->addDays(42))->assertStatus(422);
        $this->assertStringNotContainsString('phone', $on($token, $day)->getContent());

        $branchId = fn (string $ulid) => (int) DB::table('branches')->where('ulid', $ulid)->value('id');
        [$mine] = $this->member($org, 'store_manager', 'branch', $branchId($branch));
        [$other] = $this->member($org, 'store_manager', 'branch', $branchId($this->branch($org, $token, 'فرع المنصور')));
        $on($mine, $day)->assertOk()->assertJsonCount(1, 'data');
        $on($other, $day)->assertOk()->assertJsonCount(0, 'data');
        [$org2, $token2] = $this->verifiedOrg();
        $this->api($token2, $org2, 'GET', '/calendar/bookings?from='.$day->toDateString().'&to='.$day->toDateString())->assertOk()->assertJsonCount(0, 'data');
        $on($token2, $day)->assertNotFound();

        $this->as($w, 'worker')->withHeaders($this->key())->postJson("/api/v1/me/assignments/{$assignment}/cancel", ['reason' => 'ظرف طارئ'])->assertOk();
        $on($token, $day)->assertJsonCount(0, 'data');
    }

    /** Covers REQ-ASG-008: queue order, masked worker, rejoining goes last, and each ending as both sides see it. */
    public function test_waitlist_for_company_and_worker_history(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $task = $this->publishedTask($org, $token);
        [$a] = $this->verifiedWorker();
        [$b, $bId] = $this->verifiedWorker();
        [$c, $cId] = $this->verifiedWorker();
        $assignment = $this->book($a, $task)->assertCreated()->json('id');
        $list = fn () => $this->api($token, $org, 'GET', "/tasks/{$task}/waitlist")->assertOk();
        $mine = fn (string $t) => $this->as($t, 'worker')->getJson('/api/v1/me/waitlist')->assertOk();
        $list()->assertJsonCount(0, 'data');

        $this->as($b, 'worker')->postJson("/api/v1/tasks/{$task}/waitlist")->assertCreated();
        $this->travel(1)->minutes();
        $this->as($c, 'worker')->postJson("/api/v1/tasks/{$task}/waitlist")->assertCreated();
        $this->travel(1)->minutes();
        $this->as($b, 'worker')->postJson("/api/v1/tasks/{$task}/waitlist")->assertCreated();   // asking twice keeps the place
        $list()->assertJsonPath('data.0.worker.id', $bId)->assertJsonPath('data.0.position', 1)->assertJsonPath('data.1.worker.id', $cId)->assertJsonPath('data.1.position', 2)
            ->assertJsonPath('data.0.worker.name', 'علي ا.');
        $this->assertStringNotContainsString('phone', $list()->getContent());

        $this->as($b, 'worker')->deleteJson("/api/v1/tasks/{$task}/waitlist")->assertNoContent();
        $mine($b)->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'left')->assertJsonPath('data.0.task.id', $task);
        $this->as($b, 'worker')->postJson("/api/v1/tasks/{$task}/waitlist")->assertCreated();
        $list()->assertJsonPath('data.0.worker.id', $cId)->assertJsonPath('data.1.worker.id', $bId);

        // The place frees: the first in the queue gets the timed offer, declines, and the next one is asked and books.
        $this->as($a, 'worker')->withHeaders($this->key())->postJson("/api/v1/me/assignments/{$assignment}/cancel", ['reason' => 'مرض'])->assertOk();
        $offer = $mine($c)->assertJsonPath('data.0.status', 'offered')->json('data.0.offer.id');
        $list()->assertJsonPath('data.0.status', 'offered')->assertJsonPath('data.0.position', null)->assertJsonPath('data.1.position', 1);
        $this->as($c, 'worker')->postJson("/api/v1/offers/{$offer}/decline")->assertOk();
        $mine($c)->assertJsonPath('data.0.status', 'declined')->assertJsonPath('data.0.offer', null);
        $offer = $mine($b)->assertJsonPath('data.0.status', 'offered')->json('data.0.offer.id');
        $hash = $this->as($b, 'worker')->getJson("/api/v1/tasks/{$task}/terms")->json('terms_hash');
        $this->as($b, 'worker')->withHeaders($this->key())->postJson("/api/v1/offers/{$offer}/accept", ['terms_hash' => $hash])->assertCreated();
        $mine($b)->assertJsonPath('data.0.status', 'booked');
        $list()->assertJsonPath('data.1.status', 'booked');

        [$finance] = $this->member($org, 'viewer');
        $this->api($finance, $org, 'GET', "/tasks/{$task}/waitlist")->assertForbidden();
        [$org2, $token2] = $this->verifiedOrg();
        $this->api($token2, $org2, 'GET', "/tasks/{$task}/waitlist")->assertNotFound();
    }

    /** Covers REQ-ASG-008: a missed offer and a task that started without a free place. */
    public function test_waitlist_expired_and_closed_endings(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $task = $this->publishedTask($org, $token);
        [$a] = $this->verifiedWorker();
        [$b] = $this->verifiedWorker();
        [$c] = $this->verifiedWorker();
        $assignment = $this->book($a, $task)->assertCreated()->json('id');
        foreach ([$b, $c] as $w) {
            $this->as($w, 'worker')->postJson("/api/v1/tasks/{$task}/waitlist")->assertCreated();
        }
        $this->as($a, 'worker')->withHeaders($this->key())->postJson("/api/v1/me/assignments/{$assignment}/cancel", ['reason' => 'مرض'])->assertOk();
        $this->travel(1)->hours();
        $this->as($b, 'worker')->getJson('/api/v1/me/waitlist')->assertJsonPath('data.0.status', 'expired');   // before the sweeper runs
        app(Booking::class)->expireOffers();
        $this->as($b, 'worker')->getJson('/api/v1/me/waitlist')->assertJsonPath('data.0.status', 'expired');
        $this->as($c, 'worker')->getJson('/api/v1/me/waitlist')->assertJsonPath('data.0.status', 'offered');

        $full = $this->publishedTask($org, $token);
        [$d] = $this->verifiedWorker();
        $this->book($d, $full)->assertCreated();
        $this->as($b, 'worker')->postJson("/api/v1/tasks/{$full}/waitlist")->assertCreated();
        $this->api($token, $org, 'POST', "/tasks/{$full}/cancel", ['reason' => 'تأجيل'])->assertOk();
        $this->as($b, 'worker')->getJson('/api/v1/me/waitlist')->assertJsonCount(2, 'data')->assertJsonPath('data.0.task.id', $full)->assertJsonPath('data.0.status', 'closed');
    }

    /** Covers REQ-TEN-001 (branch working hours): stored per ISO weekday, checked, and cleared with null. */
    public function test_branch_working_hours(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $branch = $this->branch($org, $token);
        $hours = [['day' => 6, 'open' => '09:00', 'close' => '22:00'], ['day' => 5, 'open' => '16:00', 'close' => '01:00']];
        $patch = fn (string $t, mixed $h) => $this->api($t, $org, 'PATCH', "/branches/{$branch}", ['working_hours' => $h]);
        $patch($token, $hours)->assertOk()->assertJsonPath('working_hours', $hours)->assertJsonPath('name.ar', 'فرع الكرادة');
        $this->api($token, $org, 'GET', '/branches')->assertJsonPath('data.0.working_hours.1.close', '01:00');
        $patch($token, [['day' => 6, 'open' => '09:00', 'close' => '12:00'], ['day' => 6, 'open' => '13:00', 'close' => '22:00']])->assertStatus(422);
        $patch($token, [['day' => 8, 'open' => '9', 'close' => '25:00']])->assertStatus(422);
        $patch($token, ['sat' => '9-5'])->assertStatus(422);
        $patch($token, null)->assertOk()->assertJsonPath('working_hours', null);
        [$viewer] = $this->member($org, 'viewer');
        $patch($viewer, $hours)->assertForbidden();
    }

    /** Covers REQ-CMP-001: many places at once, repeat-safe, dates follow, all or nothing. */
    public function test_bulk_drafts_inside_a_campaign(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $store = fn (int $i) => $this->as($token, 'org:'.$org)->postJson('/api/v1/retail-locations', ['name' => ['ar' => "ماركت {$i} ".uniqid()], 'store_type' => 'supermarket',
            'location' => ['lat' => 33.31 + $i / 100, 'lng' => 44.42], 'governorate_code' => 'BGD', 'confirm_new' => true])->assertCreated()->json('id');
        $stores = [$store(1), $store(2), $store(3)];
        $branches = [$this->branch($org, $token), $this->branch($org, $token, 'فرع المنصور')];
        $terms = collect($this->taskPayload())->except(['location', 'governorate_code', 'address'])->all();
        $campaign = $this->api($token, $org, 'POST', '/campaigns', ['name' => 'حملة رمضان', 'locations' => [$stores[0]], 'task' => $terms])->assertCreated()->json('id');
        $add = fn (array $body, ?string $t = null) => $this->api($t ?? $token, $org, 'POST', "/campaigns/{$campaign}/tasks", $body);

        $r = $add(['locations' => $stores, 'branches' => $branches, 'task' => $terms])->assertCreated()->assertJsonCount(4, 'task_ids')->assertJsonPath('skipped', [$stores[0]]);
        $this->assertSame(['draft'], DB::table('tasks')->whereIn('ulid', $r->json('task_ids'))->distinct()->pluck('posting_status')->all());
        $add(['branches' => $branches, 'task' => $terms])->assertCreated()->assertJsonCount(0, 'task_ids')->assertJsonCount(2, 'skipped');
        $later = now('Asia/Baghdad')->addDays(20)->startOfDay();
        $add(['branches' => $branches, 'task' => ['starts_at' => $later->copy()->setTime(1, 0)->toIso8601String(), 'ends_at' => $later->copy()->setTime(3, 0)->toIso8601String()] + $terms])
            ->assertCreated()->assertJsonCount(2, 'task_ids');
        $show = $this->api($token, $org, 'GET', "/campaigns/{$campaign}")->assertOk()->assertJsonPath('progress.tasks', 7)->assertJsonPath('progress.drafts', 7)->assertJsonPath('end_date', $later->toDateString());
        $this->assertContains('فرع المنصور', collect($show->json('tasks'))->pluck('branch.name.ar')->all());

        [$org2, $token2] = $this->verifiedOrg();
        $add(['locations' => [$store(4)], 'branches' => [$this->branch($org2, $token2)], 'task' => $terms])->assertStatus(422);   // another company's branch: nothing is created
        $this->assertSame(7, DB::table('tasks')->count());
        $add(['task' => $terms])->assertStatus(422);
        [$viewer] = $this->member($org, 'viewer');
        $add(['branches' => $branches, 'task' => $terms], $viewer)->assertForbidden();
        $this->api($token2, $org2, 'POST', "/campaigns/{$campaign}/tasks", ['branches' => $branches, 'task' => $terms])->assertNotFound();
        $this->api($token, $org, 'PATCH', "/campaigns/{$campaign}", ['status' => 'archived'])->assertOk();
        $add(['locations' => [$stores[1]], 'task' => $terms])->assertStatus(409)->assertJsonPath('code', 'campaigns.not_active');
    }

    /** Covers REQ-PRD-001: the shelf plan is private, replaced cleanly, and reaches only the booked worker. */
    public function test_planogram_upload_and_worker_view(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        [$org, $token] = $this->verifiedOrg();
        $product = $this->api($token, $org, 'POST', '/products', ['sku' => 'RJ-1', 'name' => 'عصير برتقال', 'display_instructions' => 'الرف الأوسط'])->assertCreated()->assertJsonPath('has_planogram', false)->json('id');
        $upload = fn (string $kind, string $name) => $this->as($token, 'org:'.$org)->post("/api/v1/organizations/{$org}/products/{$product}/image", ['kind' => $kind, 'file' => UploadedFile::fake()->image($name, 60, 40)], ['Accept' => 'application/json']);
        $upload('image', 'p.png')->assertOk();
        $upload('planogram', 'first.png')->assertOk();
        $upload('planogram', 'second.jpg')->assertOk()->assertJsonPath('has_planogram', true);
        $this->assertCount(1, Storage::disk('local')->allFiles('catalog'), 'the replaced plan is deleted');
        $this->assertCount(1, Storage::disk('public')->allFiles('catalog'), 'the plan is never on the public disk');
        $this->api($token, $org, 'GET', "/products/{$product}/planogram")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        [$org2, $token2] = $this->verifiedOrg();
        $this->api($token2, $org2, 'GET', "/products/{$product}/planogram")->assertNotFound();
        $this->as($token, 'org:'.$org)->post("/api/v1/organizations/{$org}/products/{$product}/image", ['kind' => 'planogram', 'file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(422);

        $task = $this->publishedTask($org, $token, ['product_ids' => [$product]]);
        [$w] = $this->verifiedWorker();
        $this->assertStringNotContainsString('planogram', $this->as($w, 'worker')->getJson("/api/v1/tasks/{$task}")->assertOk()->getContent());
        $assignment = $this->book($w, $task)->assertCreated()->json('id');
        $work = $this->as($w, 'worker')->getJson("/api/v1/me/assignments/{$assignment}")->assertOk()->assertJsonPath('products.0.name', 'عصير برتقال')->assertJsonPath('products.0.display_instructions', 'الرف الأوسط');
        $work->assertJsonPath('products.0.has_planogram', true);
        $plan = fn (string $t) => $this->as($t, 'worker')->getJson("/api/v1/me/assignments/{$assignment}/products/{$product}/planogram");
        $plan($w)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        [$stranger] = $this->verifiedWorker();
        $plan($stranger)->assertNotFound();
        $this->as($w, 'worker')->withHeaders($this->key())->postJson("/api/v1/me/assignments/{$assignment}/cancel", ['reason' => 'ظرف طارئ'])->assertOk();
        $this->as($w, 'worker')->getJson("/api/v1/me/assignments/{$assignment}")->assertOk()->assertJsonPath('products', []);
        $plan($w)->assertNotFound();
    }
}
