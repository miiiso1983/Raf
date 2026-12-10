<?php

namespace Tests\Feature\Phase2;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Scenarios: AT-12 AT-13 AT-14 AT-15 AT-49 AT-57 */
class BookingTest extends TestCase
{
    use MarketplaceHelpers, RefreshDatabase;

    /** Covers REQ-ASG-001, REQ-TSK-006, REQ-ASG-013. */
    public function test_instant_booking_with_terms_snapshot_and_idempotent_replay(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $task = $this->publishedTask($org, $token, ['required_workers' => 2]);
        [$w] = $this->verifiedWorker();

        $terms = $this->as($w, 'worker')->getJson("/api/v1/tasks/{$task}/terms")->assertOk();
        $terms->assertJsonPath('terms.pay_per_worker_iqd', 25000)->assertJsonPath('terms.money_handling', 'direct_between_parties');
        $hash = $terms->json('terms_hash');
        $this->as($w, 'worker')->postJson("/api/v1/tasks/{$task}/bookings", ['terms_hash' => $hash])->assertStatus(400);   // no Idempotency-Key
        $this->as($w, 'worker')->withHeaders($this->key())->postJson("/api/v1/tasks/{$task}/bookings", ['terms_hash' => str_repeat('0', 64)])
            ->assertStatus(409)->assertJsonPath('code', 'booking.terms_changed');

        $key = $this->key();
        $first = $this->as($w, 'worker')->withHeaders($key)->postJson("/api/v1/tasks/{$task}/bookings", ['terms_hash' => $hash])->assertCreated();
        $first->assertJsonPath('status', 'active')->assertJsonPath('terms_hash', $hash);
        $this->as($w, 'worker')->withHeaders($key)->postJson("/api/v1/tasks/{$task}/bookings", ['terms_hash' => $hash])
            ->assertCreated()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('id', $first->json('id'));
        $this->assertSame(1, DB::table('assignments')->count());
        $this->as($w, 'worker')->withHeaders($this->key())->postJson("/api/v1/tasks/{$task}/bookings", ['terms_hash' => $hash])
            ->assertStatus(409)->assertJsonPath('code', 'booking.already_booked');

        $snap = DB::table('task_terms_snapshots')->first();
        $this->assertSame($hash, $snap->terms_hash);
        $this->assertSame(1, (int) DB::table('tasks')->where('ulid', $task)->value('booked_count'));
        $this->as($w, 'worker')->getJson('/api/v1/me/assignments')->assertOk()->assertJsonCount(1, 'data');
    }

    /** Covers REQ-ASG-005. */
    public function test_full_task_refuses_and_becomes_filled(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $task = $this->publishedTask($org, $token);
        [$a] = $this->verifiedWorker();
        [$b] = $this->verifiedWorker();
        $this->book($a, $task)->assertCreated();
        $this->assertSame('filled', DB::table('tasks')->where('ulid', $task)->value('posting_status'));
        $this->book($b, $task)->assertStatus(409)->assertJsonPath('code', 'booking.full');
    }

    /** Covers REQ-ASG-005, REQ-ASG-006. */
    public function test_overlapping_and_travel_buffer_conflicts_are_refused(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $day = now()->addDays(3)->setTimezone('Asia/Baghdad')->startOfDay();
        $at = fn ($h, $m = 0) => $day->copy()->setTime($h, $m)->toIso8601String();
        $t1 = $this->publishedTask($org, $token, ['starts_at' => $at(9), 'ends_at' => $at(12)]);
        $overlap = $this->publishedTask($org, $token, ['starts_at' => $at(11), 'ends_at' => $at(14)]);
        $tooClose = $this->publishedTask($org, $token, ['starts_at' => $at(12, 15), 'ends_at' => $at(15)]);   // 15 min after, buffer is 30
        $fine = $this->publishedTask($org, $token, ['starts_at' => $at(12, 30), 'ends_at' => $at(15)]);
        [$w] = $this->verifiedWorker();
        $this->book($w, $t1)->assertCreated();
        $this->book($w, $overlap)->assertStatus(409)->assertJsonPath('code', 'booking.schedule_conflict');
        $this->book($w, $tooClose)->assertStatus(409)->assertJsonPath('code', 'booking.schedule_conflict');
        $this->book($w, $fine)->assertCreated();
    }

    /** Covers REQ-ASG-007, REQ-MAT-005. */
    public function test_eligibility_rules_and_new_worker_fairness(): void
    {
        [$org, $token] = $this->verifiedOrg();
        [$unverified] = $this->verifiedWorker();
        DB::table('worker_profiles')->latest('id')->limit(1)->update(['verification_status' => 'under_review']);
        $plain = $this->publishedTask($org, $token);
        $this->book($unverified, $plain)->assertStatus(422)->assertJsonPath('code', 'booking.not_eligible')->assertJsonPath('reason', 'not_verified');

        [$newbie] = $this->verifiedWorker();
        $rated = $this->publishedTask($org, $token, ['min_rating' => 4.5]);
        $this->book($newbie, $rated)->assertCreated();   // no ratings yet → allowed by default
        $strict = $this->publishedTask($org, $token, ['min_rating' => 4.5, 'allow_unrated' => false, 'starts_at' => now()->addDays(5)->toIso8601String(), 'ends_at' => now()->addDays(5)->addHours(2)->toIso8601String()]);
        $this->book($newbie, $strict)->assertStatus(422)->assertJsonPath('reason', 'rating_insufficient');

        $skilled = $this->publishedTask($org, $token, ['required_skills' => ['sampling'], 'starts_at' => now()->addDays(6)->toIso8601String(), 'ends_at' => now()->addDays(6)->addHours(2)->toIso8601String()]);
        $this->book($newbie, $skilled)->assertStatus(422)->assertJsonPath('reason', 'skills_missing');

        $near = $this->publishedTask($org, $token, ['max_distance_m' => 500, 'starts_at' => now()->addDays(7)->toIso8601String(), 'ends_at' => now()->addDays(7)->addHours(2)->toIso8601String()]);
        [$far] = $this->verifiedWorker(33.40, 44.30);
        $this->book($far, $near)->assertStatus(422)->assertJsonPath('reason', 'too_far');
    }

    /** Covers REQ-TEN-006. */
    public function test_members_cannot_take_their_own_organizations_tasks(): void
    {
        [$org, $token, $owner] = $this->verifiedOrg();
        $task = $this->publishedTask($org, $token);
        $this->as($token)->putJson('/api/v1/me/worker-profile', [
            'first_name' => 'م', 'father_name' => 'م', 'grandfather_name' => 'م', 'family_name' => 'م', 'birth_date' => '1995-01-01', 'governorate_code' => 'BGD',
            'home_location' => ['lat' => 33.31, 'lng' => 44.42], 'transport_mode' => 'car', 'experience_years' => 1,
        ])->assertCreated();
        DB::table('worker_profiles')->where('user_id', $owner->id)->update(['verification_status' => 'verified']);
        $this->book($token, $task)->assertStatus(422)->assertJsonPath('reason', 'conflict_of_interest');
    }

    /** Covers REQ-ASG-002, REQ-ASG-011. */
    public function test_apply_select_accept_and_selection_expiry(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $task = $this->publishedTask($org, $token, ['assignment_method' => 'application', 'required_workers' => 1]);
        [$a, $aId] = $this->verifiedWorker();
        [$b, $bId] = $this->verifiedWorker(33.35, 44.40, ['experience_years' => 6]);
        $this->book($a, $task)->assertStatus(409)->assertJsonPath('code', 'booking.method_mismatch');
        $this->as($a, 'worker')->withHeaders($this->key())->postJson("/api/v1/tasks/{$task}/applications", ['note' => 'متوفر'])->assertCreated();
        $this->as($b, 'worker')->withHeaders($this->key())->postJson("/api/v1/tasks/{$task}/applications")->assertCreated();
        $this->as($a, 'worker')->withHeaders($this->key())->postJson("/api/v1/tasks/{$task}/applications")->assertStatus(409);

        $apps = $this->as($token, 'org:'.$org)->getJson("/api/v1/organizations/{$org}/tasks/{$task}/applications")->assertOk();
        $apps->assertJsonCount(2, 'data')->assertJsonMissingPath('data.0.worker.phone')->assertJsonPath('data.0.worker.is_new', true);
        $appB = collect($apps->json('data'))->firstWhere('worker.id', $bId)['id'];
        $appA = collect($apps->json('data'))->firstWhere('worker.id', $aId)['id'];

        // Selection holds the slot; it expires and returns to the pool.
        $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/tasks/{$task}/applications/{$appB}/select")->assertCreated();
        $this->as($b, 'worker')->getJson('/api/v1/me/offers')->assertJsonCount(1, 'data');
        Carbon::setTestNow(now()->addMinutes(61));
        $this->artisan('rafgo:marketplace:tick')->assertSuccessful();
        Carbon::setTestNow();
        $this->assertSame('open', DB::table('task_slots')->value('execution_status'));
        $this->assertSame('expired', DB::table('applications')->where('ulid', $appB)->value('status'));

        $offer = $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/tasks/{$task}/applications/{$appA}/select")->assertCreated()->json('offer_id');
        $hash = $this->as($a, 'worker')->getJson("/api/v1/tasks/{$task}/terms")->json('terms_hash');
        $this->as($a, 'worker')->withHeaders($this->key())->postJson("/api/v1/offers/{$offer}/accept", ['terms_hash' => $hash])->assertCreated()->assertJsonPath('method', 'application');
        $this->assertSame('filled', DB::table('tasks')->where('ulid', $task)->value('posting_status'));
    }

    /** Covers REQ-ASG-003, REQ-ASG-009. */
    public function test_direct_offer_decline_frees_slot_and_favorites_need_prior_work(): void
    {
        [$org, $token] = $this->verifiedOrg();
        [$w, $wId] = $this->verifiedWorker();
        $this->as($token, 'org:'.$org)->putJson("/api/v1/organizations/{$org}/favorites/{$wId}")->assertStatus(422)->assertJsonPath('code', 'favorites.not_worked_together');
        $first = $this->publishedTask($org, $token);
        $this->book($w, $first)->assertCreated();
        $this->as($token, 'org:'.$org)->putJson("/api/v1/organizations/{$org}/favorites/{$wId}")->assertCreated();
        $this->as($token, 'org:'.$org)->getJson("/api/v1/organizations/{$org}/favorites")->assertJsonPath('data.0.id', $wId);

        $direct = $this->publishedTask($org, $token, ['assignment_method' => 'direct', 'starts_at' => now()->addDays(4)->toIso8601String(), 'ends_at' => now()->addDays(4)->addHours(3)->toIso8601String()]);
        $offer = $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/tasks/{$direct}/offers", ['worker_id' => $wId])->assertCreated()->json('offer_id');
        $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/tasks/{$direct}/offers", ['worker_id' => $wId])->assertStatus(409);
        $this->assertSame('held', DB::table('task_slots')->where('task_id', DB::table('tasks')->where('ulid', $direct)->value('id'))->value('execution_status'));
        $this->assertDatabaseHas('user_notifications', ['type' => 'offer.received']);
        $this->as($w, 'worker')->postJson("/api/v1/offers/{$offer}/decline")->assertOk();
        $this->assertSame('open', DB::table('task_slots')->where('task_id', DB::table('tasks')->where('ulid', $direct)->value('id'))->value('execution_status'));
        $this->as($w, 'worker')->postJson("/api/v1/offers/{$offer}/decline")->assertStatus(409);
    }

    /** Covers REQ-MSG-002, REQ-TEN-005. */
    public function test_phone_hidden_until_booking_and_after_cancellation(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $task = $this->publishedTask($org, $token, ['required_workers' => 2]);
        [$w] = $this->verifiedWorker();
        $this->as($w, 'worker')->getJson("/api/v1/tasks/{$task}")->assertOk()->assertJsonPath('site_contact', null);
        $assignment = $this->book($w, $task)->json('id');
        $view = $this->as($token, 'org:'.$org)->getJson("/api/v1/organizations/{$org}/tasks/{$task}")->assertOk();
        $this->assertStringStartsWith('+9647', $view->json('assignments.0.worker.phone'));
        $this->assertNotNull($this->as($w, 'worker')->getJson("/api/v1/tasks/{$task}")->json('site_contact.phone'));
        // Worker-facing payloads never carry the requester's internal fields.
        $card = $this->as($w, 'worker')->getJson("/api/v1/tasks/{$task}")->json();
        $this->assertArrayNotHasKey('created_by_membership_id', $card);
        $this->assertArrayNotHasKey('assignments', $card);

        $this->as($w, 'worker')->withHeaders($this->key())->postJson("/api/v1/me/assignments/{$assignment}/cancel", ['reason' => 'ظرف طارئ'])->assertOk()->assertJsonPath('status', 'cancelled_by_worker');
        $this->assertNull($this->as($token, 'org:'.$org)->getJson("/api/v1/organizations/{$org}/tasks/{$task}")->json('assignments.0.worker.phone'));
    }

    /** Covers REQ-ASG-008, REQ-ASG-010. */
    public function test_worker_cancellation_reopens_slot_and_offers_waitlist(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $task = $this->publishedTask($org, $token);
        [$a] = $this->verifiedWorker();
        [$b, $bId] = $this->verifiedWorker();
        $assignment = $this->book($a, $task)->assertCreated()->json('id');
        $this->as($b, 'worker')->postJson("/api/v1/tasks/{$task}/waitlist")->assertCreated();
        $this->as($a, 'worker')->withHeaders($this->key())->postJson("/api/v1/me/assignments/{$assignment}/cancel", ['reason' => 'مرض'])->assertOk();

        $this->assertSame('published', DB::table('tasks')->where('ulid', $task)->value('posting_status'));
        $offers = $this->as($b, 'worker')->getJson('/api/v1/me/offers')->assertJsonCount(1, 'data')->assertJsonPath('data.0.kind', 'waitlist_hold');
        $hash = $this->as($b, 'worker')->getJson("/api/v1/tasks/{$task}/terms")->json('terms_hash');
        $this->as($b, 'worker')->withHeaders($this->key())->postJson("/api/v1/offers/{$offers->json('data.0.id')}/accept", ['terms_hash' => $hash])
            ->assertCreated()->assertJsonPath('method', 'waitlist');
        $this->assertSame(1, (int) DB::table('assignments')->whereNotNull('cancel_notice_minutes')->count());
    }

    public function test_requester_cancellation_ends_bookings_and_notifies(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $task = $this->publishedTask($org, $token, ['required_workers' => 2]);
        [$w, , $uid] = $this->verifiedWorker();
        $this->book($w, $task)->assertCreated();
        $this->as($token, 'org:'.$org)->postJson("/api/v1/organizations/{$org}/tasks/{$task}/cancel", ['reason' => 'تأجيل الحملة'])->assertOk()->assertJsonPath('posting_status', 'cancelled');
        $this->assertSame('cancelled_by_requester', DB::table('assignments')->value('status'));
        $this->assertDatabaseHas('user_notifications', ['user_id' => $uid, 'type' => 'assignment.cancelled_by_requester']);
        $this->as($w, 'worker')->getJson("/api/v1/tasks/{$task}")->assertOk()->assertJsonPath('posting_status', 'cancelled');
        $this->book($w, $task)->assertStatus(409);
    }

    public function test_sweeper_moves_started_tasks(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $empty = $this->publishedTask($org, $token);
        $booked = $this->publishedTask($org, $token, ['required_workers' => 2, 'starts_at' => now()->addDays(2)->setTime(15, 0)->toIso8601String(), 'ends_at' => now()->addDays(2)->setTime(18, 0)->toIso8601String()]);
        [$w] = $this->verifiedWorker();
        $this->book($w, $booked)->assertCreated();
        Carbon::setTestNow(now()->addDays(3));
        $this->artisan('rafgo:marketplace:tick')->assertSuccessful();
        Carbon::setTestNow();
        $this->assertSame('expired', DB::table('tasks')->where('ulid', $empty)->value('posting_status'));
        $this->assertSame('in_execution', DB::table('tasks')->where('ulid', $booked)->value('posting_status'));
    }
}
