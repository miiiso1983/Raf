<?php

namespace Tests\Feature\Phase2;

use App\Modules\Marketplace\Services\MatchScorer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Scenarios: AT-11 AT-56 AT-57 */
class MatchingTest extends TestCase
{
    use MarketplaceHelpers, RefreshDatabase;

    /** Covers REQ-MAT-001, REQ-MAT-002, REQ-MAT-004. */
    public function test_feed_shows_nearby_open_tasks_ranked_without_leaking_home_location(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $near = $this->publishedTask($org, $token, ['location' => ['lat' => 33.3130, 'lng' => 44.4215]]);
        $mid = $this->publishedTask($org, $token, ['location' => ['lat' => 33.3500, 'lng' => 44.4211], 'starts_at' => now()->addDays(4)->toIso8601String(), 'ends_at' => now()->addDays(4)->addHours(2)->toIso8601String()]);
        $this->publishedTask($org, $token, ['location' => ['lat' => 36.19, 'lng' => 44.01], 'governorate_code' => 'ERB']);   // Erbil, far away
        $draft = $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/tasks", $this->taskPayload())->json('id');
        [$w] = $this->verifiedWorker(33.3128, 44.4211);

        $feed = $this->as($w, 'worker')->getJson('/api/v1/tasks/feed')->assertOk();
        $ids = array_column($feed->json('data'), 'id');
        $this->assertSame([$near, $mid], $ids);
        $this->assertLessThan(100, $feed->json('data.0.distance_m'));
        $this->assertGreaterThan($feed->json('data.1.match_score'), $feed->json('data.0.match_score'));
        $this->assertStringNotContainsString('home_location', $feed->getContent());
        $this->assertStringNotContainsString('33.3128', $feed->getContent());
        $this->as($w, 'worker')->getJson("/api/v1/tasks/{$draft}")->assertNotFound();
        $this->as($w, 'worker')->getJson('/api/v1/tasks/feed?governorate_code=ERB')->assertJsonCount(1, 'data');
        $this->as($w, 'worker')->getJson('/api/v1/tasks/feed?near=36.19,44.01&radius_m=5000')->assertJsonCount(1, 'data');
        // Worker routes need the worker context.
        $this->as($w)->getJson('/api/v1/tasks/feed')->assertStatus(400)->assertJsonPath('code', 'context.worker_required');
    }

    /** Covers REQ-MAT-002 (feed filters, ADR-070). */
    public function test_feed_filters_by_pay_baghdad_day_service_type_and_distance(): void
    {
        [$org, $token] = $this->verifiedOrg();
        // 22:30 UTC is already the next day in Baghdad (01:30).
        $late = now()->utc()->addDays(3)->setTime(22, 30);
        $day = $late->copy()->addDay()->toDateString();
        $at = fn ($start) => ['starts_at' => $start->toIso8601String(), 'ends_at' => $start->copy()->addHours(2)->toIso8601String()];
        $a = $this->publishedTask($org, $token, ['pay_per_worker_iqd' => 40000, 'service_type' => 'promotion'] + $at($late));
        $b = $this->publishedTask($org, $token, ['pay_per_worker_iqd' => 15000, 'service_type' => 'price_check'] + $at($late->copy()->subHours(3)));
        [$w] = $this->verifiedWorker(33.3128, 44.4211);
        $ids = function (string $query) use ($w) {
            $got = array_column($this->as($w, 'worker')->getJson('/api/v1/tasks/feed?'.$query)->assertOk()->json('data'), 'id');
            sort($got);

            return $got;
        };
        $both = [$a, $b];
        sort($both);

        $this->assertSame($both, $ids(''));
        $this->assertSame([$a], $ids('min_pay_iqd=40000'));
        $this->assertSame([], $ids('min_pay_iqd=40001'));
        $this->assertSame([$a], $ids("day_from={$day}&day_to={$day}"));
        $this->assertSame([$b], $ids('day_to='.$late->toDateString()));
        $this->assertSame([$b], $ids('service_types[]=price_check'));
        $this->assertSame($both, $ids('service_types[]=price_check&service_types[]=promotion'));
        $this->assertSame([], $ids('service_types[]=price_check&min_pay_iqd=20000'));

        foreach (['min_pay_iqd=-1', 'day_from=22-12-2026', "day_from={$day}&day_to=".$late->toDateString(), 'service_types[]=nope', 'radius_m=100001'] as $bad) {
            $this->as($w, 'worker')->getJson('/api/v1/tasks/feed?'.$bad)->assertStatus(422);
        }
    }

    /** Covers REQ-MAT-002: an empty feed names the next distance that has matching tasks (ADR-070). */
    public function test_empty_feed_offers_a_wider_distance_only_when_it_has_matching_tasks(): void
    {
        [$org, $token] = $this->verifiedOrg();
        [$w] = $this->verifiedWorker(33.3128, 44.4211);
        $this->publishedTask($org, $token, ['location' => ['lat' => 33.5400, 'lng' => 44.4211], 'pay_per_worker_iqd' => 20000]);   // ~25 km
        $this->publishedTask($org, $token, ['location' => ['lat' => 33.7000, 'lng' => 44.4211], 'pay_per_worker_iqd' => 60000]);   // ~43 km
        $this->publishedTask($org, $token, ['location' => ['lat' => 36.19, 'lng' => 44.01], 'governorate_code' => 'ERB', 'pay_per_worker_iqd' => 90000]);
        $feed = fn (string $query = '') => $this->as($w, 'worker')->getJson('/api/v1/tasks/feed?'.$query)->assertOk();

        $feed()->assertJsonCount(0, 'data')->assertJsonPath('meta', ['radius_m' => 15000, 'wider' => ['radius_m' => 30000, 'count' => 1]]);
        $feed('radius_m=30000')->assertJsonCount(1, 'data')->assertJsonPath('meta', ['radius_m' => 30000, 'wider' => null]);
        $feed('min_pay_iqd=50000')->assertJsonPath('meta.wider', ['radius_m' => 50000, 'count' => 1]);
        $feed('min_pay_iqd=80000')->assertJsonPath('meta.wider', null);   // only Erbil pays that, beyond the largest distance
        $feed('governorate_code=ERB')->assertJsonCount(1, 'data')->assertJsonPath('meta', ['radius_m' => null, 'wider' => null]);
    }

    /** Covers REQ-MAT-003, REQ-NTF-003. */
    public function test_waves_expand_with_time_skip_ineligible_and_stop_when_filled(): void
    {
        [$org, $token] = $this->verifiedOrg();
        [, , $close] = $this->verifiedWorker(33.3125, 44.4205);     // ~60 m
        [, , $twoKm] = $this->verifiedWorker(33.3300, 44.4200);     // ~2 km
        [, , $fourKm] = $this->verifiedWorker(33.3480, 44.4200);    // ~4 km
        [, , $unskilled] = $this->verifiedWorker(33.3121, 44.4201, ['skills' => ['survey']]);
        [, , $erbil] = $this->verifiedWorker(36.19, 44.01);
        $task = $this->publishedTask($org, $token, ['required_workers' => 1, 'required_skills' => ['shelf_merchandising']]);
        $notified = fn () => DB::table('user_notifications')->where('type', 'task.available')->pluck('user_id')->sort()->values()->all();

        $this->artisan('rafgo:marketplace:tick');
        $this->assertSame([$close], $notified());                         // wave 0: 1 km
        $this->artisan('rafgo:marketplace:tick');
        $this->assertSame([$close], $notified());                         // dedup: no repeats
        Carbon::setTestNow(now()->addMinutes(6));
        $this->artisan('rafgo:marketplace:tick');
        $this->assertEqualsCanonicalizing([$close, $twoKm], $notified()); // wave 1: 3 km
        Carbon::setTestNow(now()->addMinutes(5));
        $this->artisan('rafgo:marketplace:tick');
        $this->assertEqualsCanonicalizing([$close, $twoKm, $fourKm], $notified());
        $this->assertNotContains($unskilled, $notified());
        $this->assertNotContains($erbil, $notified());
        $this->assertSame(2, (int) DB::table('matching_events')->where(['event' => 'notified'])->max('wave'));
        Carbon::setTestNow();

        // Filled tasks stop waving.
        $other = $this->publishedTask($org, $token, ['starts_at' => now()->addDays(5)->toIso8601String(), 'ends_at' => now()->addDays(5)->addHours(2)->toIso8601String()]);
        [$booker] = $this->verifiedWorker(33.3126, 44.4206);
        $this->book($booker, $other)->assertCreated();
        $before = DB::table('user_notifications')->count();
        $this->artisan('rafgo:marketplace:tick');
        $this->assertSame(0, DB::table('user_notifications')->where('type', 'task.available')->where('data->task_id', $other)->count());
        $this->assertGreaterThanOrEqual($before, DB::table('user_notifications')->count());
    }

    /** Covers REQ-MAT-003. */
    public function test_urgent_tasks_widen_faster_and_favorites_hear_first(): void
    {
        [$org, $token] = $this->verifiedOrg();
        [$fav, $favId, $favUser] = $this->verifiedWorker(33.40, 44.30);   // ~13 km away
        $first = $this->publishedTask($org, $token, ['starts_at' => now()->addDays(1)->toIso8601String(), 'ends_at' => now()->addDays(1)->addHours(2)->toIso8601String()]);
        $this->book($fav, $first)->assertCreated();
        $this->as($token, 'org:'.$org)->putJson("/api/v1/organizations/{$org}/favorites/{$favId}")->assertCreated();
        [, , $twoKm] = $this->verifiedWorker(33.3300, 44.4200);

        $urgent = $this->publishedTask($org, $token, ['is_urgent' => true, 'starts_at' => now()->addDays(3)->toIso8601String(), 'ends_at' => now()->addDays(3)->addHours(2)->toIso8601String()]);
        $this->artisan('rafgo:marketplace:tick');
        $forUrgent = fn () => DB::table('user_notifications')->where('type', 'task.available')->where('data->task_id', $urgent)->pluck('user_id')->all();
        $this->assertSame([$favUser], $forUrgent());
        Carbon::setTestNow(now()->addMinutes(3));   // urgent factor 0.5 → the 5-minute wave arrives at 2.5 minutes
        $this->artisan('rafgo:marketplace:tick');
        $this->assertEqualsCanonicalizing([$favUser, $twoKm], $forUrgent());
        Carbon::setTestNow();
    }

    /** Covers REQ-MAT-005. */
    public function test_new_worker_gets_neutral_prior_not_zero(): void
    {
        $weights = ['distance' => 0.3, 'rating' => 0.7];
        $newWorker = MatchScorer::combine(['distance' => 1.0, 'rating' => 4.0 / 5], $weights);
        $poorlyRated = MatchScorer::combine(['distance' => 1.0, 'rating' => 2.0 / 5], $weights);
        $this->assertGreaterThan($poorlyRated, $newWorker);
        $this->assertEqualsWithDelta(0.86, $newWorker, 0.0001);
        $this->assertSame(0.0, MatchScorer::combine(['distance' => 1.0], []));
    }

    /** Covers REQ-NTF-001, REQ-NTF-002, REQ-NTF-003. */
    public function test_notification_center_and_preferences(): void
    {
        [$org, $token] = $this->verifiedOrg();
        [$w] = $this->verifiedWorker(33.3125, 44.4205);
        $this->publishedTask($org, $token);
        $this->artisan('rafgo:marketplace:tick');

        $list = $this->as($w)->getJson('/api/v1/me/notifications')->assertOk()->assertJsonPath('meta.unread', 1)->assertJsonPath('data.0.type', 'task.available');
        $this->as($w)->postJson('/api/v1/me/notifications/'.$list->json('data.0.id').'/read')->assertNoContent();
        $this->as($w)->getJson('/api/v1/me/notifications?unread=1')->assertJsonCount(0, 'data')->assertJsonPath('meta.unread', 0);

        $this->as($w)->putJson('/api/v1/me/notification-preferences', ['preferences' => [['category' => 'tasks', 'push' => false], ['category' => 'booking', 'push' => false]]])
            ->assertOk()->assertJsonFragment(['category' => 'tasks', 'mandatory' => false, 'push' => false])
            ->assertJsonFragment(['category' => 'booking', 'mandatory' => true, 'push' => true]);
        // Other users cannot read or mark someone else's notifications.
        [$other] = $this->verifiedWorker();
        $this->as($other)->getJson('/api/v1/me/notifications')->assertJsonCount(0, 'data');
    }
}
