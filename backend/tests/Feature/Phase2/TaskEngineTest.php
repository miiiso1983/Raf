<?php

namespace Tests\Feature\Phase2;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Scenarios: AT-06 AT-07 AT-08 AT-09 AT-10 */
class TaskEngineTest extends TestCase
{
    use MarketplaceHelpers, RefreshDatabase;

    /** Covers REQ-TSK-001, REQ-TSK-002, REQ-TSK-007. */
    public function test_single_task_draft_publish_requires_verified_org(): void
    {
        [$org, , $token] = $this->createOrg();
        $id = $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/tasks", $this->taskPayload())
            ->assertCreated()->assertJsonPath('type', 'single')->assertJsonPath('posting_status', 'draft')->assertJsonCount(1, 'slots')->json('id');
        $this->as($token, 'org:'.$org)->postJson("/api/v1/organizations/{$org}/tasks/{$id}/publish")->assertStatus(403)->assertJsonPath('code', 'tasks.org_not_verified');

        DB::table('organizations')->where('ulid', $org)->update(['verification_status' => 'verified']);
        $this->as($token, 'org:'.$org)->postJson("/api/v1/organizations/{$org}/tasks/{$id}/publish")->assertOk()
            ->assertJsonPath('posting_status', 'published')->assertJsonPath('warnings', []);
        $this->as($token, 'org:'.$org)->postJson("/api/v1/organizations/{$org}/tasks/{$id}/publish")->assertStatus(409);
        $this->as($token, 'org:'.$org)->getJson("/api/v1/organizations/{$org}/tasks?status=published")->assertOk()->assertJsonCount(1, 'data');
    }

    /** ADR-064: a point picked on the map with a place name, and no governorate, gets the nearest governorate. */
    public function test_map_point_without_governorate_takes_the_nearest_one(): void
    {
        [$org, , $token] = $this->createOrg();
        $payload = $this->taskPayload(['location' => ['lat' => 30.52, 'lng' => 47.80], 'address' => 'سوق العشار']);
        unset($payload['governorate_code']);
        $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/tasks", $payload)
            ->assertCreated()->assertJsonPath('governorate_code', 'BSR')->assertJsonPath('address', 'سوق العشار');
    }

    public function test_task_validation_and_time_rules(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $url = "/api/v1/organizations/{$org}/tasks";
        $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson($url, $this->taskPayload(['starts_at' => now()->subHour()->toIso8601String()]))->assertStatus(422);
        $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson($url, $this->taskPayload(['ends_at' => now()->addDays(4)->toIso8601String()]))->assertStatus(422)->assertJsonPath('code', 'tasks.too_long');
        $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson($url, $this->taskPayload(['location' => null, 'governorate_code' => null]))->assertStatus(422)->assertJsonPath('code', 'tasks.location_required');
        $this->as($token, 'org:'.$org)->postJson($url, $this->taskPayload())->assertStatus(400)->assertJsonPath('code', 'idempotency.key_required');
        // Starting inside the booking cutoff cannot be published.
        $soon = $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson($url, $this->taskPayload([
            'starts_at' => now()->addMinutes(10)->toIso8601String(), 'ends_at' => now()->addHours(2)->toIso8601String(),
        ]))->assertCreated()->json('id');
        $this->as($token, 'org:'.$org)->postJson("{$url}/{$soon}/publish")->assertStatus(422)->assertJsonPath('code', 'tasks.start_too_soon');
    }

    /** Covers REQ-TSK-001. */
    public function test_group_task_creates_one_slot_per_worker_and_branch_location(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $branch = $this->createBranch($org, $token, 33.30, 44.40);
        $res = $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/tasks",
            $this->taskPayload(['required_workers' => 3, 'branch_id' => $branch, 'location' => null]))->assertCreated();
        $res->assertJsonPath('type', 'group')->assertJsonCount(3, 'slots')->assertJsonPath('location.lat', 33.3)->assertJsonPath('branch_id', $branch);
        $id = $res->json('id');
        $this->as($token, 'org:'.$org)->patchJson("/api/v1/organizations/{$org}/tasks/{$id}", ['required_workers' => 2])->assertOk()->assertJsonCount(2, 'slots');
    }

    /** Covers REQ-TSK-008, REQ-OVT-002. */
    public function test_pay_and_time_locked_after_booking(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $task = $this->publishedTask($org, $token, ['required_workers' => 2]);
        [$w] = $this->verifiedWorker();
        $this->book($w, $task)->assertCreated();
        $this->as($token, 'org:'.$org)->patchJson("/api/v1/organizations/{$org}/tasks/{$task}", ['pay_per_worker_iqd' => 20000])
            ->assertStatus(409)->assertJsonPath('code', 'tasks.locked_after_booking');
        $this->as($token, 'org:'.$org)->patchJson("/api/v1/organizations/{$org}/tasks/{$task}", ['required_workers' => 0])->assertStatus(422);
        $this->as($token, 'org:'.$org)->patchJson("/api/v1/organizations/{$org}/tasks/{$task}", ['description' => 'تفاصيل إضافية'])->assertOk();
    }

    /** Covers REQ-TSK-004. */
    public function test_recurring_schedule_generates_occurrences_and_edits_only_future_unbooked(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-03 08:00', 'Asia/Baghdad'));   // a Sunday
        [$org, $token] = $this->verifiedOrg();
        $template = collect($this->taskPayload())->except(['starts_at', 'ends_at'])->all();
        $s = $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/recurring-schedules", [
            'task' => $template, 'weekdays' => [1, 3, 5], 'start_time' => '09:00', 'end_time' => '13:00',
            'start_date' => '2027-01-03', 'end_date' => '2027-03-01', 'auto_publish' => true,
        ])->assertCreated();
        // 14-day horizon from Sun 3 Jan → Mon/Wed/Fri on 4,6,8,11,13,15 Jan = 6 occurrences.
        $s->assertJsonPath('occurrences', 6)->assertJsonPath('last_generated_until', '2027-01-17');
        $tasks = DB::table('tasks')->orderBy('starts_at')->get();
        $this->assertSame('2027-01-04 06:00:00', $tasks[0]->starts_at);   // 09:00 Baghdad = 06:00 UTC
        $this->assertTrue($tasks->every(fn ($t) => $t->posting_status === 'published' && $t->type === 'recurring_occurrence'));

        // Running the generator again adds nothing; a day later it extends the horizon by one occurrence.
        $this->artisan('rafgo:tasks:generate-recurring')->expectsOutput('created 0');
        Carbon::setTestNow(Carbon::parse('2027-01-04 10:00', 'Asia/Baghdad'));
        $this->artisan('rafgo:tasks:generate-recurring')->expectsOutput('created 1');

        $booked = DB::table('tasks')->where('starts_at', '2027-01-06 06:00:00')->value('ulid');
        [$w] = $this->verifiedWorker();
        $this->book($w, $booked)->assertCreated();
        $this->as($token, 'org:'.$org)->patchJson("/api/v1/organizations/{$org}/recurring-schedules/{$s->json('id')}", ['task' => ['pay_per_worker_iqd' => 30000]])
            ->assertOk()->assertJsonPath('occurrences_updated', 5);   // 7 generated − 1 started − 1 booked
        $this->assertSame(25000, (int) DB::table('tasks')->where('ulid', $booked)->value('pay_per_worker_iqd'));
        $this->assertSame(30000, (int) DB::table('tasks')->where('starts_at', '2027-01-08 06:00:00')->value('pay_per_worker_iqd'));
        Carbon::setTestNow();
    }

    /** Covers REQ-TSK-001. */
    public function test_multi_location_campaign_creates_one_task_per_location(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $locs = [];
        foreach ([[33.31, 44.42], [33.32, 44.43], [33.33, 44.44]] as $i => [$lat, $lng]) {
            $locs[] = $this->as($token, 'org:'.$org)->postJson('/api/v1/retail-locations', [
                'name' => ['ar' => 'ماركت رقم '.($i + 1).' '.uniqid()], 'store_type' => 'supermarket', 'location' => ['lat' => $lat, 'lng' => $lng], 'governorate_code' => 'BGD', 'confirm_new' => true,
            ])->assertCreated()->json('id');
        }
        $c = $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/campaigns", [
            'name' => 'حملة رمضان', 'locations' => $locs, 'task' => collect($this->taskPayload())->except(['location', 'governorate_code', 'address'])->all(),
        ])->assertCreated()->assertJsonCount(3, 'task_ids');
        $this->as($token, 'org:'.$org)->postJson("/api/v1/organizations/{$org}/campaigns/{$c->json('id')}/publish")->assertOk()->assertJsonPath('published', 3);
        $list = $this->as($token, 'org:'.$org)->getJson("/api/v1/organizations/{$org}/tasks?campaign_id={$c->json('id')}")->assertOk()->json('data');
        $this->assertCount(3, $list);
        $this->assertSame(['campaign_item'], array_values(array_unique(array_column($list, 'type'))));
        $this->assertNotNull($list[0]['retail_location']['retail_code']);
    }

    /** Covers REQ-TSK-005. */
    public function test_route_task_keeps_ordered_stops(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $stops = [];
        foreach ([[33.31, 44.42], [33.35, 44.38]] as $i => [$lat, $lng]) {
            $stops[] = ['retail_location_id' => $this->as($token, 'org:'.$org)->postJson('/api/v1/retail-locations', [
                'name' => ['ar' => 'محطة '.($i + 1).' '.uniqid()], 'store_type' => 'minimarket', 'location' => ['lat' => $lat, 'lng' => $lng], 'governorate_code' => 'BGD', 'confirm_new' => true,
            ])->json('id'), 'planned_duration_min' => 45];
        }
        $res = $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/tasks", $this->taskPayload([
            'type' => 'route', 'route_stops' => $stops, 'location' => null,
        ]))->assertCreated()->assertJsonPath('type', 'route')->assertJsonCount(2, 'route_stops');
        $this->assertSame(1, $res->json('route_stops.0.sequence'));
        $this->assertSame($stops[0]['retail_location_id'], $res->json('retail_location.id'));
        $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/tasks", $this->taskPayload([
            'type' => 'route', 'route_stops' => $stops, 'required_workers' => 2,
        ]))->assertStatus(422)->assertJsonPath('code', 'tasks.route_single_worker');
    }

    /** Covers REQ-TEN-004. */
    public function test_tasks_are_tenant_private_and_branch_scoped(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $task = $this->publishedTask($org, $token);
        [$other, $otherToken] = $this->verifiedOrg();
        $this->as($otherToken, 'org:'.$other)->getJson("/api/v1/organizations/{$other}/tasks/{$task}")->assertNotFound();
        $this->as($otherToken, 'org:'.$org)->getJson("/api/v1/organizations/{$org}/tasks/{$task}")->assertNotFound();

        $b1 = $this->createBranch($org, $token);
        $b2 = $this->createBranch($org, $token, 33.35, 44.38);
        $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/tasks", $this->taskPayload(['branch_id' => $b1, 'location' => null]))->assertCreated();
        $t2 = $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/tasks", $this->taskPayload(['branch_id' => $b2, 'location' => null]))->json('id');
        [$sm, $smToken] = $this->loginViaOtp();
        $this->as($token, 'org:'.$org)->postJson("/api/v1/organizations/{$org}/invitations", ['phone' => $sm->phone_e164, 'grants' => [['role' => 'store_manager', 'scope_type' => 'branch', 'scope_id' => $b1]]])->assertCreated();
        $inv = $this->as($smToken)->getJson('/api/v1/me/invitations')->json('data.0.id');
        $this->as($smToken)->postJson("/api/v1/invitations/{$inv}/accept")->assertOk();
        $this->as($smToken, 'org:'.$org)->getJson("/api/v1/organizations/{$org}/tasks")->assertOk()->assertJsonCount(1, 'data');
        $this->as($smToken, 'org:'.$org)->getJson("/api/v1/organizations/{$org}/tasks/{$t2}")->assertForbidden();
    }

    public function test_duplicate_creates_a_new_draft(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $task = $this->publishedTask($org, $token, ['required_workers' => 2]);
        $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/tasks/{$task}/duplicate", [
            'starts_at' => now()->addDays(9)->setTime(9, 0)->toIso8601String(), 'ends_at' => now()->addDays(9)->setTime(12, 0)->toIso8601String(),
        ])->assertCreated()->assertJsonPath('posting_status', 'draft')->assertJsonPath('type', 'group')->assertJsonPath('duration_min', 180);
    }

    /** Covers REQ-TSK-003 (ADR-074): the web form repeats the last created task, whatever its date, and only the organization's own. */
    public function test_newest_sort_returns_the_last_created_task_first(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $first = $this->publishedTask($org, $token, ['starts_at' => now()->addDays(9)->setTime(9, 0)->toIso8601String(), 'ends_at' => now()->addDays(9)->setTime(13, 0)->toIso8601String()]);
        $last = $this->publishedTask($org, $token);
        $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/tasks", $this->taskPayload())->assertCreated();   // a draft is not a posted task
        [$other, $otherToken] = $this->verifiedOrg();
        $this->publishedTask($other, $otherToken);

        $url = "/api/v1/organizations/{$org}/tasks?status=published,filled,in_execution,completed";
        $this->assertSame([$last, $first], $this->as($token, 'org:'.$org)->getJson($url.'&sort=newest')->assertOk()->json('data.*.id'));
        $this->assertSame([$last, $first], $this->as($token, 'org:'.$org)->getJson($url)->assertOk()->json('data.*.id'));   // default: by start time
        $third = $this->publishedTask($org, $token, ['starts_at' => now()->addDays(20)->setTime(9, 0)->toIso8601String(), 'ends_at' => now()->addDays(20)->setTime(13, 0)->toIso8601String()]);
        $this->assertSame([$third], $this->as($token, 'org:'.$org)->getJson($url.'&sort=newest&limit=1')->assertOk()->json('data.*.id'));
        $this->as($token, 'org:'.$org)->getJson($url.'&sort=title')->assertStatus(422);
    }

    /** ADR-074: the map on the web form is centred on the governorate's capital. */
    public function test_every_governorate_has_a_capital_point(): void
    {
        foreach ($this->getJson('/api/v1/meta/governorates')->assertOk()->json('data') as $g) {
            $this->assertIsFloat($g['capital']['lat'] ?? null, $g['code']);
        }
    }

    /** Covers REQ-TSK-002. Optional requirements sent as null (as the web form does) mean "no requirement". */
    public function test_null_optional_requirements_are_accepted(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/tasks", $this->taskPayload([
            'min_experience_years' => null, 'min_rating' => null, 'max_distance_m' => null, 'payment_term_days' => null, 'sop_summary' => null,
        ]))->assertCreated()->assertJsonPath('min_experience_years', 0);
    }
}
