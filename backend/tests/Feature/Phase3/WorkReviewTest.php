<?php

namespace Tests\Feature\Phase3;

use App\Models\User;
use App\Modules\FieldOps\Services\Work;
use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Shared\Support\DomainError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Scenarios: AT-22 AT-23 AT-24 AT-25 AT-26 AT-27 AT-28 AT-29 */
class WorkReviewTest extends TestCase
{
    use FieldOpsHelpers, RefreshDatabase;

    private function startedMerchandising(): array
    {
        $c = $this->bookedWork(['sop_template_id' => $this->templateId('merchandising')]);
        $this->travelTo($c['starts']->copy()->subMinutes(5));
        $this->checkIn($c)->assertCreated();

        return $c;
    }

    private function completeEvidence(array $c, int $seed = 1): void
    {
        $this->upload($c, 'before', 'before_photos', $seed)->assertCreated();
        $this->upload($c, 'after', 'after_photos', $seed + 100)->assertCreated();
    }

    private function submit(array $c, array $answers)
    {
        return $this->as($c['worker'], 'worker')->postJson("/api/v1/me/assignments/{$c['assignment']}/submit", ['answers' => $answers]);
    }

    /** Covers REQ-SOP-004, REQ-EVD-006, REQ-SOP-006. Submission is blocked until required fields and photos are complete. */
    public function test_submission_validates_frozen_sop_and_evidence(): void
    {
        $c = $this->startedMerchandising();
        $work = $this->work($c)->json();
        $this->assertSame('in_progress', $work['execution_status']);
        $this->assertSame('shelf_checklist', $work['sop']['sections'][1]['fields'][0]['key']);

        $r = $this->submit($c, ['facings' => -1, 'shelf_checklist' => ['clean']])->assertStatus(422)->assertJsonPath('code', 'work.incomplete');
        $this->assertSame([
            'before_photos' => 'photos_missing', 'shelf_checklist' => 'checklist_incomplete', 'facings' => 'out_of_range',
            'stock_level' => 'required', 'after_photos' => 'photos_missing',
        ], $r->json('fields'));

        $this->as($c['worker'], 'worker')->putJson("/api/v1/me/assignments/{$c['assignment']}/form", ['answers' => ['facings' => 5, 'unknown' => 'x']])->assertOk();
        $this->assertSame(['facings' => 5], $this->work($c)->json('answers'));   // drafts keep only known fields

        $this->completeEvidence($c);
        $ok = $this->submit($c, $this->merchandisingAnswers(['stock_level' => 'empty']))->assertOk();
        $ok->assertJsonPath('review_status', 'under_review')->assertJsonPath('alerts.0.key', 'shelf_empty');
        $this->assertSame(1, DB::table('form_alerts')->count());
        $this->assertSame(1, DB::table('user_notifications')->where('type', 'work.submitted')->count());

        // The company's review queue (mobile company view) lists it with its photo count.
        $q = $this->as($c['token'], 'org:'.$c['org'])->getJson("/api/v1/organizations/{$c['org']}/work/review-queue")->assertOk();
        $q->assertJsonCount(1, 'data')->assertJsonPath('data.0.assignment_id', $c['assignment'])->assertJsonPath('data.0.task_id', $c['task'])->assertJsonPath('data.0.photos', 2);
        $this->submit($c, $this->merchandisingAnswers())->assertStatus(409);   // already submitted

        // A newer published version of the template never changes this booking (REQ-SOP-004).
        $tpl = DB::table('sop_templates')->where('key', 'merchandising')->first();
        $v2 = DB::table('sop_versions')->insertGetId(['ulid' => (string) Str::ulid(), 'sop_template_id' => $tpl->id, 'version' => 2, 'schema' => '{"sections":[]}', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sop_templates')->where('id', $tpl->id)->update(['latest_version_id' => $v2]);
        $this->assertSame('shelf_checklist', $this->work($c)->json('sop.sections.1.fields.0.key'));
    }

    /** Covers REQ-REV-001, REQ-REV-003. Corrections name the items and are capped; approval completes the booking. */
    public function test_correction_rounds_then_approval(): void
    {
        $c = $this->startedMerchandising();
        $this->completeEvidence($c);
        $v = $this->submit($c, $this->merchandisingAnswers())->assertOk();
        $version = $this->work($c)->json('review_version');

        $this->requester($c, 'POST', '/request-correction', ['review_version' => $version, 'items' => ['nope'], 'reason' => 'صورة غير واضحة'])->assertStatus(422);
        $r = $this->requester($c, 'POST', '/request-correction', ['review_version' => $version, 'items' => ['after_photos'], 'reason' => 'صورة الرف بعد العمل غير واضحة'])->assertOk();
        $r->assertJsonPath('review_status', 'correction_requested')->assertJsonPath('correction_rounds', 1);
        $work = $this->work($c)->json();
        $this->assertSame(['items' => ['after_photos'], 'reason' => 'صورة الرف بعد العمل غير واضحة'], $work['correction']);
        $this->assertSame('in_progress', $work['execution_status']);

        // Worker replaces the photo and resubmits; the shorter resubmission window applies.
        $old = collect($work['evidence'])->firstWhere('category', 'after')['id'];
        $this->as($c['worker'], 'worker')->post("/api/v1/me/assignments/{$c['assignment']}/photos", [
            'file' => $this->photo(77), 'category' => 'after', 'form_field_key' => 'after_photos', 'client_uuid' => (string) Str::uuid(), 'replaces' => $old,
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->assertCount(2, $this->work($c)->json('evidence'));   // replaced photo no longer counts
        $re = $this->submit($c, $this->merchandisingAnswers())->assertOk();
        $this->assertEqualsWithDelta(now()->addHours(12)->timestamp, strtotime($re->json('review_due_at')), 5);

        $version = $this->work($c)->json('review_version');
        $this->requester($c, 'POST', '/request-correction', ['review_version' => $version, 'items' => ['facings'], 'reason' => 'العدد لا يطابق الصورة'])->assertOk();
        $this->submit($c, $this->merchandisingAnswers(['facings' => 14]))->assertOk();
        $version = $this->work($c)->json('review_version');
        $this->requester($c, 'POST', '/request-correction', ['review_version' => $version, 'items' => ['facings'], 'reason' => 'مرة ثالثة'])
            ->assertStatus(409)->assertJsonPath('code', 'review.max_rounds');

        $this->requester($c, 'POST', '/approve', ['review_version' => $version - 1])->assertStatus(409)->assertJsonPath('code', 'review.version_conflict');
        $this->requester($c, 'POST', '/approve', ['review_version' => $version, 'note' => 'ممتاز'])->assertOk()->assertJsonPath('review_status', 'approved');
        $this->assertSame('completed', DB::table('assignments')->where('ulid', $c['assignment'])->value('status'));
        $this->assertSame(['request_correction', 'request_correction', 'approve'], DB::table('review_actions')->orderBy('id')->pluck('action')->all());
        $this->assertSame(1, DB::table('user_notifications')->where('type', 'work.approved')->count());

        // The task completes once its end time passes and every booking is decided.
        $this->travelTo($c['starts']->copy()->addHours(5));
        $this->artisan('rafgo:marketplace:tick')->assertSuccessful();
        $this->assertSame('completed', DB::table('tasks')->where('ulid', $c['task'])->value('posting_status'));
    }

    /** Covers REQ-REV-002, REQ-REV-004. The window closes → auto-approval; the late manual decision loses cleanly. */
    public function test_auto_approval_after_window_and_race_with_manual_decision(): void
    {
        $c = $this->startedMerchandising();
        $this->completeEvidence($c);
        $this->submit($c, $this->merchandisingAnswers())->assertOk();
        $version = $this->work($c)->json('review_version');

        $this->travel(23)->hours();
        $this->artisan('rafgo:marketplace:tick')->assertSuccessful();
        $this->assertSame('under_review', $this->work($c)->json('review_status'));
        $this->travel(61)->minutes();
        $this->artisan('rafgo:marketplace:tick')->assertSuccessful();
        $this->assertSame('approved', $this->work($c)->json('review_status'));
        $this->assertSame('system', DB::table('task_slots')->value('approved_by_type'));

        $this->requester($c, 'POST', '/reject', ['review_version' => $version, 'reason' => 'متأخر جداً'])->assertStatus(409)->assertJsonPath('code', 'review.version_conflict');
        $this->assertSame(1, DB::table('review_actions')->count());
        $this->assertSame('auto_approve', DB::table('review_actions')->value('action'));
    }

    /** Covers REQ-REV-002, REQ-DSP-004. A dispute or risk hold pauses auto-approval. */
    public function test_open_dispute_or_risk_hold_blocks_auto_approval(): void
    {
        $c = $this->startedMerchandising();
        $this->completeEvidence($c);
        $this->submit($c, $this->merchandisingAnswers())->assertOk();
        DB::table('task_slots')->update(['dispute_open' => true]);
        $this->travel(25)->hours();
        $this->artisan('rafgo:marketplace:tick')->assertSuccessful();
        $this->assertSame('under_review', $this->work($c)->json('review_status'));
        DB::table('task_slots')->update(['dispute_open' => false, 'risk_hold' => true]);
        $this->artisan('rafgo:marketplace:tick')->assertSuccessful();
        $this->assertSame('under_review', $this->work($c)->json('review_status'));
    }

    /** Covers REQ-REV-005. Nobody approves work they performed. */
    public function test_reviewer_cannot_approve_own_work(): void
    {
        $c = $this->startedMerchandising();
        $this->completeEvidence($c);
        $this->submit($c, $this->merchandisingAnswers())->assertOk();
        $a = Assignment::where('ulid', $c['assignment'])->first();
        $workerUser = User::find(DB::table('worker_profiles')->where('id', $a->worker_profile_id)->value('user_id'));
        $this->actingAs($workerUser);
        try {
            app(Work::class)->approve($a, (int) DB::table('task_slots')->value('review_version'));
            $this->fail('self-approval must be refused');
        } catch (DomainError $e) {
            $this->assertSame('review.self_review', $e->errorCode);
        }
    }

    /** Covers REQ-REV-001. Rejection needs a reason and closes the booking. Lapsed corrections are not auto-approved (R-REV-4). */
    public function test_reject_and_lapsed_correction(): void
    {
        $c = $this->startedMerchandising();
        $this->completeEvidence($c);
        $this->submit($c, $this->merchandisingAnswers())->assertOk();
        $v = $this->work($c)->json('review_version');
        $this->requester($c, 'POST', '/reject', ['review_version' => $v])->assertStatus(422);
        $this->requester($c, 'POST', '/reject', ['review_version' => $v, 'reason' => 'العمل لم يُنفّذ في الفرع الصحيح'])->assertOk()->assertJsonPath('review_status', 'rejected');

        $d = $this->startedMerchandising();
        $this->completeEvidence($d, 5);
        $this->submit($d, $this->merchandisingAnswers())->assertOk();
        $this->requester($d, 'POST', '/request-correction', ['review_version' => $this->work($d)->json('review_version'), 'items' => ['facings'], 'reason' => 'أعد العد'])->assertOk();
        $this->travel(13)->hours();
        $this->artisan('rafgo:marketplace:tick')->assertSuccessful();
        $this->assertSame('rejected_pending_confirmation', $this->work($d)->json('review_status'));
    }

    /** Covers REQ-OVT-001. Extension needs both sides; totals are shown; one pending at a time. */
    public function test_extension_requires_both_sides(): void
    {
        $c = $this->startedMerchandising();
        $e = $this->requester($c, 'POST', '/extensions', ['additional_minutes' => 60, 'additional_pay_iqd' => 7500])->assertCreated();
        $e->assertJsonPath('original_minutes', 240)->assertJsonPath('original_pay_iqd', 25000)->assertJsonPath('new_total_iqd', 32500);
        $this->requester($c, 'POST', '/extensions', ['additional_minutes' => 30, 'additional_pay_iqd' => 1000])->assertStatus(409)->assertJsonPath('code', 'extension.pending_exists');
        $this->requester($c, 'POST', "/extensions/{$e->json('id')}/decision", ['accept' => true])->assertStatus(409);   // requester already gave their side

        $before = DB::table('assignments')->value('ends_at');
        $this->as($c['worker'], 'worker')->postJson("/api/v1/me/assignments/{$c['assignment']}/extensions/{$e->json('id')}/decision", ['accept' => true])
            ->assertOk()->assertJsonPath('status', 'accepted');
        $this->assertSame(60, (int) round((strtotime(DB::table('assignments')->value('ends_at')) - strtotime($before)) / 60));

        // Worker-initiated request; the requester declines.
        $w = $this->as($c['worker'], 'worker')->postJson("/api/v1/me/assignments/{$c['assignment']}/extensions", ['additional_minutes' => 30, 'additional_pay_iqd' => 3000])->assertCreated();
        $w->assertJsonPath('original_pay_iqd', 32500)->assertJsonPath('new_total_iqd', 35500);
        $this->requester($c, 'POST', "/extensions/{$w->json('id')}/decision", ['accept' => false])->assertOk()->assertJsonPath('status', 'declined');
    }
}
