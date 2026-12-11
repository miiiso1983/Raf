<?php

namespace Tests\Feature\Phase6;

use App\Modules\Trust\Services\Reliability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Phase5\EnterpriseHelpers;
use Tests\TestCase;

/** Phase 6: mutual double-blind ratings (REQ-RAT-001, AT-43), reliability (REQ-RAT-003), Dispute Center (REQ-DSP-001..003). */
class RatingsDisputesTest extends TestCase
{
    use EnterpriseHelpers, RefreshDatabase;

    private const W = ['quality' => 5, 'punctuality' => 4, 'sop_compliance' => 5, 'conduct' => 5, 'completion' => 4];

    private const O = ['payment_reliability' => 3, 'instruction_clarity' => 4, 'conduct' => 5, 'working_conditions' => 4, 'approval_speed' => 4];

    public function test_ratings_are_double_blind_and_count_only_once_revealed(): void
    {
        $c = $this->approvedWork();
        $path = "/tasks/{$c['task']}/assignments/{$c['assignment']}/rating";

        // Before the work is approved nothing can be rated; here it is approved, so the requester rates first.
        $this->orgApi($c, 'POST', $path, ['scores' => ['quality' => 6] + self::W])->assertStatus(422);
        $this->orgApi($c, 'POST', $path, ['scores' => self::W, 'comment' => 'عمل ممتاز'])->assertCreated()
            ->assertJsonPath('mine.overall', 4.6)->assertJsonPath('theirs', null);
        $this->orgApi($c, 'POST', $path, ['scores' => self::W])->assertStatus(409)->assertJsonPath('code', 'rating.already_submitted');

        // The worker sees that a rating exists but not its content, and the worker's average is unchanged.
        $mine = $this->workerApi($c, 'GET', "/me/assignments/{$c['assignment']}/rating")->assertOk();
        $mine->assertJsonPath('theirs.revealed', false)->assertJsonPath('theirs.scores', null)->assertJsonPath('can_rate', true);
        $this->assertNull(DB::table('worker_profiles')->where('id', DB::table('assignments')->where('ulid', $c['assignment'])->value('worker_profile_id'))->value('rating_avg'));
        $this->workerApi($c, 'GET', '/me/ratings')->assertOk()->assertJsonPath('count', 0);

        // The worker rates back → both are revealed together.
        $this->workerApi($c, 'POST', "/me/assignments/{$c['assignment']}/rating", ['scores' => self::O])->assertCreated()
            ->assertJsonPath('theirs.overall', 4.6)->assertJsonPath('theirs.comment', 'عمل ممتاز');
        $this->workerApi($c, 'GET', '/me/ratings')->assertOk()->assertJsonPath('count', 1)->assertJsonPath('average', 4.6)->assertJsonPath('criteria.punctuality', 4);
        $this->orgApi($c, 'GET', '/ratings/summary')->assertOk()->assertJsonPath('average', 4)->assertJsonPath('count', 1);
    }

    public function test_rating_window_close_reveals_a_single_rating(): void
    {
        $c = $this->approvedWork();
        $this->orgApi($c, 'POST', "/tasks/{$c['task']}/assignments/{$c['assignment']}/rating", ['scores' => self::W])->assertCreated();
        $this->travel(8)->days();
        $this->workerApi($c, 'POST', "/me/assignments/{$c['assignment']}/rating", ['scores' => self::O])->assertStatus(409)->assertJsonPath('code', 'rating.window_closed');
        $this->artisan('rafgo:trust:sweep')->assertSuccessful();
        $this->workerApi($c, 'GET', '/me/ratings')->assertOk()->assertJsonPath('count', 1);
    }

    public function test_reliability_uses_facts_and_the_documented_formula(): void
    {
        $c = $this->approvedWork();
        $wid = (int) DB::table('assignments')->where('ulid', $c['assignment'])->value('worker_profile_id');
        // One on-time approved booking: 100 × (5 × 0.85 + 1) / (5 + 1) = 87.5
        $this->assertSame('87.50', DB::table('worker_profiles')->where('id', $wid)->value('reliability_score'));
        $this->assertSame(1, (int) DB::table('worker_profiles')->where('id', $wid)->value('completed_slots'));
        // Declining offers and inactivity are not facts that count (BR-REL-01): refreshing again changes nothing.
        $this->assertSame(87.5, app(Reliability::class)->refresh($wid));
        $this->assertSame(['completed_on_time' => 1], app(Reliability::class)->explain($wid));
    }

    /** REQ-DSP-002 lifecycle, REQ-DSP-003 append-only events, REQ-RAT-002 rating appeal. */
    public function test_dispute_lifecycle_with_clarification_decision_enforcement_and_appeal(): void
    {
        $c = $this->approvedWork();
        [$officer, $officerToken] = $this->platformStaff('dispute_officer');
        [$second, $secondToken] = $this->platformStaff('dispute_officer');
        DB::table('users')->where('id', $officer->id)->update(['full_name_ar' => 'موظف النزاعات']);

        // The requester rates the worker unfairly; the worker rates back; both revealed.
        $this->orgApi($c, 'POST', "/tasks/{$c['task']}/assignments/{$c['assignment']}/rating", ['scores' => array_map(fn () => 1, self::W)])->assertCreated();
        $theirs = $this->workerApi($c, 'POST', "/me/assignments/{$c['assignment']}/rating", ['scores' => self::O])->assertCreated()->json('theirs.id');

        // Rating appeal by the rated worker (REQ-RAT-002). Only the rated side can appeal; the requester cannot appeal its own rating.
        $this->orgApi($c, 'POST', '/disputes', ['type' => 'rating_appeal', 'assignment_id' => $c['assignment'], 'rating_id' => $theirs, 'reason' => 'تقييم غير منصف'])->assertStatus(422);
        $d = $this->workerApi($c, 'POST', '/me/disputes', ['type' => 'rating_appeal', 'assignment_id' => $c['assignment'], 'rating_id' => $theirs, 'reason' => 'التقييم لا يعكس العمل المعتمد'])
            ->assertCreated()->assertJsonPath('status', 'open')->json('id');
        $this->workerApi($c, 'POST', '/me/disputes', ['type' => 'rating_appeal', 'assignment_id' => $c['assignment'], 'rating_id' => $theirs, 'reason' => 'مكرر مرة أخرى'])->assertStatus(409);

        // Evidence is stored with its hash and can never be removed (no delete route exists).
        $this->as($c['worker'], 'worker')->post("/api/v1/me/disputes/$d/messages", ['body' => 'صورة الرف بعد العمل', 'file' => UploadedFile::fake()->image('shelf.jpg')])->assertCreated();
        $events = $this->workerApi($c, 'GET', "/me/disputes/$d")->assertOk()->json('events');
        $this->assertSame(64, strlen(collect($events)->firstWhere('kind', 'evidence')['file']['sha256']));

        $this->as($officerToken)->postJson("/api/v1/admin/disputes/$d/assign", ['assignee' => $officer->ulid])->assertOk()->assertJsonPath('status', 'under_review');
        $this->as($officerToken)->postJson("/api/v1/admin/disputes/$d/clarification", ['to' => 'requester', 'question' => 'ما سبب التقييم؟'])->assertOk()->assertJsonPath('status', 'awaiting_parties');
        $this->as($officerToken)->postJson("/api/v1/admin/disputes/$d/notes", ['body' => 'ملاحظة داخلية', 'internal' => true])->assertCreated();
        // Parties never see internal notes; the requester answering puts the case back under review.
        $this->assertNull(collect($this->workerApi($c, 'GET', "/me/disputes/$d")->json('events'))->firstWhere('kind', 'internal_note'));
        $this->orgApi($c, 'POST', "/disputes/$d/messages", ['body' => 'تأخر في البدء'])->assertCreated()->assertJsonPath('status', 'under_review');

        // Decision: upheld → the rating is hidden and no longer counts.
        $this->as($officerToken)->postJson("/api/v1/admin/disputes/$d/decision", ['outcome' => 'upheld', 'note' => 'العمل معتمد بلا ملاحظات'])->assertOk()
            ->assertJsonPath('status', 'resolved')->assertJsonPath('outcome', 'upheld')->assertJsonPath('enforced', true);
        $this->assertNotNull(DB::table('ratings')->where('ulid', $theirs)->value('hidden_at'));
        $this->workerApi($c, 'GET', '/me/ratings')->assertOk()->assertJsonPath('count', 0);

        // The requester appeals; the officer who decided cannot decide the appeal.
        $appeal = $this->orgApi($c, 'POST', "/disputes/$d/appeal", ['reason' => 'لدينا ملاحظات على الالتزام'])->assertCreated()->json('id');
        $this->orgApi($c, 'POST', "/disputes/$d/appeal", ['reason' => 'اعتراض ثانٍ'])->assertStatus(409);
        $this->as($officerToken)->postJson("/api/v1/admin/disputes/$appeal/decision", ['outcome' => 'rejected', 'note' => 'محاولة'])->assertStatus(403)->assertJsonPath('code', 'dispute.appeal_same_officer');
        $this->as($secondToken)->postJson("/api/v1/admin/disputes/$appeal/decision", ['outcome' => 'rejected', 'note' => 'القرار الأول صحيح'])->assertOk()->assertJsonPath('can_appeal', false);

        // Closing after the appeal window; the history is append-only.
        $this->travel(8)->days();
        $this->artisan('rafgo:trust:sweep')->assertSuccessful();
        $this->assertSame('closed', DB::table('disputes')->where('ulid', $d)->value('status'));
        $this->assertGreaterThanOrEqual(8, DB::table('dispute_events')->where('dispute_id', DB::table('disputes')->where('ulid', $d)->value('id'))->count());
        $this->assertDatabaseHas('audit_events', ['action' => 'dispute.decided']);
    }

    public function test_upheld_attendance_dispute_excludes_the_no_show_from_reliability(): void
    {
        $c = $this->bookedWork();
        $wid = (int) DB::table('assignments')->where('ulid', $c['assignment'])->value('worker_profile_id');
        // No check-in → no-show flagged, then confirmed by the requester.
        $this->travelTo($c['starts']->copy()->addMinutes(45));
        $this->artisan('rafgo:marketplace:tick')->assertSuccessful();
        $this->requester($c, 'POST', '/no-show', ['confirm' => true, 'note' => 'لم يحضر'])->assertOk();
        [, $officer] = $this->platformStaff('dispute_officer');   // staff sessions last 12 hours, so sign in after the clock moved
        $before = (float) DB::table('worker_profiles')->where('id', $wid)->value('reliability_score');
        $this->assertSame(70.83, $before);   // 100 × (4.25 + 0) / 6

        // The worker shows the site was closed; the dispute is upheld and the no-show stops counting.
        $d = $this->workerApi($c, 'POST', '/me/disputes', ['type' => 'attendance', 'assignment_id' => $c['assignment'], 'reason' => 'المتجر كان مغلقاً عند وصولي'])->assertCreated()->json('id');
        $this->assertTrue((bool) DB::table('task_slots')->where('id', DB::table('assignments')->where('ulid', $c['assignment'])->value('task_slot_id'))->value('dispute_open'));
        $this->as($officer)->postJson("/api/v1/admin/disputes/$d/decision", ['outcome' => 'upheld', 'note' => 'صورة الإغلاق مؤرخة'])->assertOk()->assertJsonPath('enforced', true);
        $this->assertNull(DB::table('worker_profiles')->where('id', $wid)->value('reliability_score'));
        $this->assertSame(1, DB::table('reliability_exclusions')->count());
    }

    public function test_only_parties_see_a_dispute(): void
    {
        $c = $this->approvedWork();
        $d = $this->workerApi($c, 'POST', '/me/disputes', ['type' => 'quality', 'assignment_id' => $c['assignment'], 'reason' => 'اعتراض على ملاحظات الجودة'])->assertCreated()->json('id');
        [$otherWorker] = $this->verifiedWorker();
        $this->as($otherWorker, 'worker')->getJson("/api/v1/me/disputes/$d")->assertNotFound();
        [$org2, $token2] = $this->verifiedOrg();
        $this->api($token2, $org2, 'GET', "/disputes/$d")->assertNotFound();
        [$viewer] = $this->member($c['org'], 'viewer');
        $this->api($viewer, $c['org'], 'GET', '/disputes')->assertForbidden();
    }
}
