<?php

namespace Tests\Feature\Phase3;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Scenarios: AT-18 AT-19 AT-20 AT-21 */
class AttendanceTest extends TestCase
{
    use FieldOpsHelpers, RefreshDatabase;

    /** Covers REQ-ATT-001, REQ-ATT-002, REQ-ATT-003, REQ-ATT-005. */
    public function test_gps_check_in_inside_geofence_starts_work_and_is_idempotent(): void
    {
        $c = $this->bookedWork();
        $this->travelTo($c['starts']->copy()->subMinutes(30));
        $this->checkIn($c)->assertStatus(409)->assertJsonPath('code', 'attendance.too_early');

        $this->travelTo($c['starts']->copy()->subMinutes(10));
        $uuid = (string) Str::uuid();
        $this->checkIn($c, ['client_uuid' => $uuid, 'device_time' => now()->subMinutes(3)->toIso8601String()])
            ->assertCreated()->assertJsonPath('execution_status', 'in_progress');
        $this->checkIn($c, ['client_uuid' => $uuid])->assertOk()->assertJsonPath('replayed', true);   // offline retry, same UUID
        $this->checkIn($c)->assertStatus(409)->assertJsonPath('code', 'attendance.invalid_state');

        $e = DB::table('attendance_events')->sole();
        $this->assertTrue((bool) $e->within_geofence);
        $this->assertLessThan(10, $e->distance_m);
        $this->assertNotEquals($e->device_time, $e->server_time);   // both kept; server time is authoritative
        $work = $this->work($c)->json();
        $this->assertNotNull($work['timeline']['arrived_at']);
        $this->assertNotNull($work['timeline']['work_started_at']);
        $this->assertSame(2, DB::table('task_state_transitions')->where('dimension', 'execution')->count());
    }

    /** Covers REQ-ATT-001, REQ-ATT-008. GPS mismatch is refused with fallbacks and recorded as a low risk signal, not fraud. */
    public function test_outside_geofence_or_poor_accuracy_is_refused_with_fallbacks_and_a_risk_signal(): void
    {
        $c = $this->bookedWork();
        $this->travelTo($c['starts']->copy()->subMinutes(5));
        $this->checkIn($c, ['lat' => 33.3140])   // ~220 m north
            ->assertStatus(422)->assertJsonPath('code', 'attendance.outside_geofence')->assertJsonPath('fallbacks', ['qr', 'supervisor']);
        $this->checkIn($c, ['accuracy_m' => 400])->assertStatus(422)->assertJsonPath('code', 'attendance.low_accuracy');
        // 15 m away with 10 m accuracy passes: distance − accuracy ≤ 20 m
        $this->checkIn($c, ['lat' => 33.31213, 'accuracy_m' => 10])->assertCreated();

        $this->assertSame(['gps_outside_geofence', 'low_accuracy'], DB::table('risk_signals')->orderBy('id')->pluck('kind')->all());
        $this->assertSame(['low'], DB::table('risk_signals')->distinct()->pluck('severity')->all());
    }

    /** Covers REQ-ATT-004. Rotating signed QR from the site works when GPS does not; a stale or forged code does not. */
    public function test_rotating_qr_fallback_and_supervisor_exception(): void
    {
        $c = $this->bookedWork();
        $this->travelTo($c['starts']->copy()->subMinutes(5));
        $qr = $this->as($c['token'], 'org:'.$c['org'])->getJson("/api/v1/organizations/{$c['org']}/tasks/{$c['task']}/check-in-qr")->assertOk();
        $this->assertSame(30, $qr->json('ttl'));
        $this->checkIn($c, ['method' => 'qr', 'qr_token' => $c['task'].'.1.forged'])->assertStatus(422)->assertJsonPath('code', 'attendance.invalid_qr');

        $this->travel(31)->seconds();   // previous window is still accepted
        $this->checkIn($c, ['method' => 'qr', 'qr_token' => $qr->json('token'), 'lat' => 33.40, 'accuracy_m' => 15])->assertCreated();
        $this->assertSame('qr', DB::table('attendance_events')->value('method'));
        $this->assertSame('gps_outside_geofence', DB::table('risk_signals')->value('kind'));

        // A second booking: indoor, no GPS, no QR → supervisor records arrival with a reason (audited).
        $d = $this->bookedWork();
        $this->travelTo($d['starts']->copy()->subMinutes(5));
        $this->requester($d, 'POST', '/supervisor-check-in', ['reason' => 'x'])->assertStatus(422);
        $this->requester($d, 'POST', '/supervisor-check-in', ['reason' => 'هاتف العامل لا يلتقط الموقع داخل المخزن'])->assertCreated()->assertJsonPath('execution_status', 'in_progress');
        $this->assertSame(1, DB::table('audit_events')->where('action', 'attendance.supervisor_check_in')->count());
    }

    /** Covers REQ-ATT-006. With site approval, the wait is visible separately (arrival → approval). */
    public function test_site_approval_gate(): void
    {
        $c = $this->bookedWork(['requires_site_approval' => true]);
        $this->travelTo($c['starts']->copy()->subMinutes(2));
        $this->checkIn($c)->assertCreated()->assertJsonPath('execution_status', 'start_approval_pending');
        $this->as($c['worker'], 'worker')->postJson("/api/v1/me/assignments/{$c['assignment']}/submit", ['answers' => []])
            ->assertStatus(409)->assertJsonPath('code', 'work.invalid_state');
        $this->travel(7)->minutes();
        $this->requester($c, 'POST', '/site-approval')->assertOk()->assertJsonPath('execution_status', 'in_progress');
        $t = $this->work($c)->json('timeline');
        $this->assertSame(7, (int) round((strtotime($t['site_approved_at']) - strtotime($t['arrived_at'])) / 60));
        $this->requester($c, 'POST', '/site-approval')->assertStatus(409);
    }

    /** Covers REQ-CAN-002. No check-in by start + grace → provisional no-show; requester confirms or reverses. */
    public function test_no_show_detection_and_confirmation(): void
    {
        $c = $this->bookedWork();
        $this->travelTo($c['starts']->copy()->addMinutes(20));
        $this->artisan('rafgo:marketplace:tick')->assertSuccessful();
        $this->assertSame('booked', $this->work($c)->json('execution_status'));   // still inside the 30-minute grace

        $this->travelTo($c['starts']->copy()->addMinutes(31));
        $this->artisan('rafgo:marketplace:tick')->assertSuccessful();
        $this->assertSame('no_show', $this->work($c)->json('execution_status'));
        $this->requester($c, 'POST', '/no-show', ['confirm' => false, 'note' => 'العامل وصل والمدير أخطأ'])->assertOk()->assertJsonPath('execution_status', 'booked');
        $this->checkIn($c)->assertCreated();   // reversed: the worker can still check in

        $d = $this->bookedWork();
        $this->travelTo($d['starts']->copy()->addMinutes(31));
        $this->artisan('rafgo:marketplace:tick')->assertSuccessful();
        $this->requester($d, 'POST', '/no-show', ['confirm' => true])->assertOk()->assertJsonPath('assignment_status', 'no_show');
        $this->assertGreaterThanOrEqual(2, DB::table('user_notifications')->where('type', 'work.no_show')->count());
    }

    /** Covers REQ-CAN-001. Every cancellation is recorded with its timing bucket and the policy in force. */
    public function test_cancellation_records_bucket_and_policy(): void
    {
        $early = $this->bookedWork();
        $this->as($early['worker'], 'worker')->withHeaders($this->key())->postJson("/api/v1/me/assignments/{$early['assignment']}/cancel", ['reason' => 'ظرف عائلي'])->assertOk();
        $late = $this->bookedWork();
        $this->travelTo($late['starts']->copy()->subMinutes(60));
        $this->as($late['worker'], 'worker')->withHeaders($this->key())->postJson("/api/v1/me/assignments/{$late['assignment']}/cancel", ['reason' => 'مرض مفاجئ'])->assertOk();

        $rows = DB::table('cancellations')->orderBy('id')->get();
        $this->assertSame(['early', 'very_late'], $rows->pluck('timing_bucket')->all());
        $this->assertSame(['none', 'major'], $rows->pluck('reliability_effect')->all());
        $this->assertArrayHasKey('worker', json_decode($rows[0]->policy_snapshot, true));
    }
}
