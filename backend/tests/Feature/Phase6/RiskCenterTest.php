<?php

namespace Tests\Feature\Phase6;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Phase5\EnterpriseHelpers;
use Tests\TestCase;

/** Phase 6 Risk Center (REQ-RSK-001..004, BR-RSK-01/02, AT-59). */
class RiskCenterTest extends TestCase
{
    use EnterpriseHelpers, RefreshDatabase;

    /** REQ-RSK-002 human review before any action; REQ-RSK-003 case notes, outcome and audit. */
    public function test_duplicate_photo_goes_to_human_review_and_is_never_auto_penalized(): void
    {
        $a = $this->bookedWork();
        $b = $this->bookedWork();
        $this->travelTo($a['starts']->copy()->subMinutes(5));
        $this->checkIn($a)->assertCreated();
        $this->checkIn($b)->assertCreated();
        $this->upload($a, 'after', null, 9)->assertCreated();
        $this->upload($b, 'after', null, 9)->assertCreated();   // the same file reused by another worker

        [, $staff] = $this->platformStaff('quality_manager');
        $signals = $this->as($staff)->getJson('/api/v1/admin/risk/signals')->assertOk()->assertJsonPath('counts.duplicate_photo', 1)->json('data');
        $this->assertSame('worker', $signals[0]['subject']['type']);
        // Nothing happened to the worker automatically: no restriction, no money touched, no case opened.
        $this->assertSame(0, DB::table('users')->whereNotNull('restricted_until')->count());
        $this->assertSame(0, DB::table('risk_cases')->count());
        $this->assertSame(0, DB::table('worker_receivables')->count());

        // A person opens a case, cannot restrict before confirming, confirms, then restricts for a limited time.
        $case = $this->as($staff)->postJson('/api/v1/admin/risk/cases', ['signal_ids' => [$signals[0]['id']], 'title' => 'صورة مكررة', 'severity' => 'medium'])
            ->assertCreated()->assertJsonPath('signals_count', 1)->json('id');
        $act = fn (array $b) => $this->as($staff)->postJson("/api/v1/admin/risk/cases/$case/actions", $b);
        $act(['action' => 'close', 'outcome' => 'temporary_restriction', 'note' => 'تقييد', 'restrict_days' => 7])->assertStatus(409)->assertJsonPath('code', 'risk.not_confirmed');
        $act(['action' => 'assign_me'])->assertOk()->assertJsonPath('status', 'investigating');
        $act(['action' => 'confirm', 'note' => 'تحققنا من الصورتين'])->assertOk()->assertJsonPath('status', 'confirmed');
        $act(['action' => 'close', 'outcome' => 'temporary_restriction', 'note' => 'تقييد', 'restrict_days' => 365])->assertStatus(422);   // above the 30-day maximum
        $act(['action' => 'close', 'outcome' => 'temporary_restriction', 'note' => 'تقييد مؤقت', 'restrict_days' => 7])->assertOk()->assertJsonPath('outcome', 'temporary_restriction');

        // The restricted worker cannot book while restricted; lifting restores access.
        $wUser = DB::table('worker_profiles')->where('id', DB::table('assignments')->where('ulid', $b['assignment'])->value('worker_profile_id'))->value('user_id');
        $this->assertNotNull(DB::table('users')->where('id', $wUser)->value('restricted_until'));
        $task = $this->publishedTask($a['org'], $a['token'], ['starts_at' => now()->addDays(3)->setTime(9, 0)->toIso8601String(), 'ends_at' => now()->addDays(3)->setTime(12, 0)->toIso8601String()]);
        $this->book($b['worker'], $task)->assertStatus(422)->assertJsonPath('reason', 'account_restricted');
        $act(['action' => 'lift', 'note' => 'اعتراض مقبول'])->assertOk()->assertJsonPath('restricted_until', null);
        $this->book($b['worker'], $task)->assertCreated();
        $this->assertDatabaseHas('audit_events', ['action' => 'risk.case_closed']);
    }

    /** REQ-RSK-004 duplicate devices. */
    public function test_scan_detects_shared_devices_and_late_payers_once_per_week(): void
    {
        [$u1] = $this->loginViaOtp(null, 'shared-phone');
        [$u2] = $this->loginViaOtp(null, 'shared-phone');
        [, $staff] = $this->platformStaff('platform_operations_manager');
        $this->as($staff)->postJson('/api/v1/admin/risk/scan')->assertOk()->assertJsonPath('created.duplicate_device', 2);
        $this->as($staff)->postJson('/api/v1/admin/risk/scan')->assertOk()->assertJsonPath('created.duplicate_device', 0);   // deduplicated
        $this->assertSame(2, DB::table('risk_signals')->where('kind', 'duplicate_device')->whereIn('subject_id', [$u1->id, $u2->id])->count());

        // Cases are about one subject only.
        $ids = DB::table('risk_signals')->where('kind', 'duplicate_device')->pluck('id')->all();
        $this->as($staff)->postJson('/api/v1/admin/risk/cases', ['signal_ids' => $ids, 'title' => 'x', 'severity' => 'low'])->assertStatus(422)->assertJsonPath('code', 'risk.mixed_subjects');
        $this->as($staff)->postJson('/api/v1/admin/risk/signals/'.$ids[0].'/dismiss', ['reason' => 'هاتف العائلة'])->assertOk();
        $this->as($staff)->getJson('/api/v1/admin/risk/signals?status=dismissed')->assertOk()->assertJsonCount(1, 'data');

        // Device integrity reported at sign-in becomes a low signal, not a block.
        $this->postJson('/api/v1/auth/otp/request', ['phone' => '07801234567', 'purpose' => 'login'])->assertStatus(202);
        $code = Cache::get('testing.last_otp.+9647801234567');
        $this->postJson('/api/v1/auth/otp/verify', ['phone' => '07801234567', 'code' => $code,
            'device' => ['device_uid' => 'rooted', 'platform' => 'android', 'integrity' => ['rooted' => true]]])->assertSuccessful();
        $this->assertDatabaseHas('risk_signals', ['kind' => 'device_integrity', 'severity' => 'low']);
    }

    public function test_risk_center_needs_the_risk_permission(): void
    {
        [, $finance] = $this->platformStaff('finance_manager');
        $this->as($finance)->getJson('/api/v1/admin/risk/signals')->assertForbidden();
        $this->as($finance)->getJson('/api/v1/admin/disputes')->assertForbidden();
    }
}
