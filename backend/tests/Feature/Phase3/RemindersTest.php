<?php

namespace Tests\Feature\Phase3;

use App\Modules\Settings\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** ADR-075: reminders before a booking and "on my way". */
class RemindersTest extends TestCase
{
    use FieldOpsHelpers, RefreshDatabase;

    /** A booking three days ahead, so both reminders are still to come. */
    private function upcoming(): array
    {
        $c = $this->bookedWork(['starts_at' => now()->addDays(3)->startOfHour()->toIso8601String(), 'ends_at' => now()->addDays(3)->startOfHour()->addHours(4)->toIso8601String()]);

        return $c;
    }

    private function tickAt(Carbon $at): void
    {
        $this->travelTo($at);
        $this->artisan('rafgo:marketplace:tick')->assertSuccessful();
    }

    private function reminders(): array
    {
        return DB::table('user_notifications')->whereIn('type', ['work.reminder', 'work.reminder_soon'])->orderBy('id')->pluck('type')->all();
    }

    private function onTheWay(array $c)
    {
        return $this->as($c['worker'], 'worker')->postJson("/api/v1/me/assignments/{$c['assignment']}/on-the-way");
    }

    /** Covers REQ-NTF-001, REQ-NTF-003. */
    public function test_worker_is_reminded_once_a_day_before_and_once_two_hours_before(): void
    {
        $c = $this->upcoming();
        $this->tickAt($c['starts']->copy()->subHours(25));
        $this->assertSame([], $this->reminders());

        $this->tickAt($c['starts']->copy()->subHours(24));
        $this->tickAt($c['starts']->copy()->subHours(23));
        $this->assertSame(['work.reminder'], $this->reminders());
        $data = json_decode(DB::table('user_notifications')->where('type', 'work.reminder')->value('data'), true);
        $this->assertSame($c['assignment'], $data['assignment_id']);
        $this->assertStringContainsString($c['starts']->copy()->setTimezone('Asia/Baghdad')->format('d/m H:i'), $data['name']);

        $this->tickAt($c['starts']->copy()->subMinutes(120));
        $this->tickAt($c['starts']->copy()->subMinutes(60));
        $this->assertSame(['work.reminder', 'work.reminder_soon'], $this->reminders());
    }

    public function test_a_late_run_sends_only_the_closest_reminder(): void
    {
        $c = $this->upcoming();
        $this->tickAt($c['starts']->copy()->subMinutes(90));
        $this->tickAt($c['starts']->copy()->subMinutes(80));
        $this->assertSame(['work.reminder_soon'], $this->reminders());
    }

    public function test_no_reminder_for_a_cancelled_booking_a_last_minute_booking_or_when_switched_off(): void
    {
        $cancelled = $this->upcoming();
        $this->as($cancelled['worker'], 'worker')->withHeaders($this->key())->postJson("/api/v1/me/assignments/{$cancelled['assignment']}/cancel", ['reason' => 'ظرف عائلي'])->assertOk();
        $late = $this->upcoming();
        DB::table('assignments')->where('ulid', $late['assignment'])->update(['booked_at' => $late['starts']->copy()->subMinutes(100)]);
        $this->tickAt($late['starts']->copy()->subMinutes(90));
        $this->assertSame([], $this->reminders());

        $this->travelBack();
        $off = $this->upcoming();
        DB::table('settings')->whereIn('key', ['attendance.reminder_first_min', 'attendance.reminder_second_min'])->update(['value' => '0']);
        app(Settings::class)->flush();
        $this->tickAt($off['starts']->copy()->subMinutes(90));
        $this->assertSame([], $this->reminders());
    }

    /** The company sees it and is told once; the check-in and the no-show timer are unchanged. */
    public function test_on_the_way_is_shown_to_the_company_once_and_does_not_replace_check_in(): void
    {
        $c = $this->upcoming();
        $this->travelTo($c['starts']->copy()->subMinutes(181));
        $this->onTheWay($c)->assertStatus(409)->assertJsonPath('code', 'attendance.on_the_way_too_early');
        $this->travelTo($c['starts']->copy()->subMinutes(150));
        $at = $this->onTheWay($c)->assertOk()->json('on_the_way_at');
        $this->travel(5)->minutes();
        $this->onTheWay($c)->assertOk()->assertJsonPath('on_the_way_at', $at)->assertJsonPath('replayed', true);
        $this->assertSame(1, DB::table('user_notifications')->where('type', 'work.on_the_way')->count());

        $this->requester($c, 'GET', '')->assertOk()->assertJsonPath('timeline.on_the_way_at', $at);
        $this->as($c['token'], 'org:'.$c['org'])->getJson("/api/v1/organizations/{$c['org']}/tasks/{$c['task']}")->assertOk()->assertJsonPath('assignments.0.on_the_way_at', $at);

        // Someone already on the way needs no reminder.
        $this->tickAt($c['starts']->copy()->subMinutes(100));
        $this->assertSame([], $this->reminders());
        $this->tickAt($c['starts']->copy()->addMinutes(31));
        $this->assertSame('no_show', $this->work($c)->json('execution_status'));
    }

    public function test_only_the_booked_worker_can_use_it_and_not_after_check_in(): void
    {
        $c = $this->upcoming();
        [$other] = $this->verifiedWorker();
        $this->travelTo($c['starts']->copy()->subMinutes(10));
        $this->as($other, 'worker')->postJson("/api/v1/me/assignments/{$c['assignment']}/on-the-way")->assertNotFound();
        $this->checkIn($c)->assertCreated();
        $this->onTheWay($c)->assertStatus(409)->assertJsonPath('code', 'work.invalid_state');
    }
}
