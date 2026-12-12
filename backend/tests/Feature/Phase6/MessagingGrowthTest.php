<?php

namespace Tests\Feature\Phase6;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Phase5\EnterpriseHelpers;
use Tests\TestCase;

/** Phase 6 Messaging (REQ-MSG-001..003), Referrals (REQ-REF-001) and CRM (REQ-CRM-001). */
class MessagingGrowthTest extends TestCase
{
    use EnterpriseHelpers, RefreshDatabase;

    public function test_task_conversation_read_receipts_attachments_and_privacy(): void
    {
        $c = $this->bookedWork();
        $w = fn () => $this->as($c['worker'], 'worker');
        $conv = $w()->postJson('/api/v1/conversations', ['type' => 'task', 'task_id' => $c['task'], 'body' => 'وصلت قرب المتجر، رقمي 07701234567'])
            ->assertCreated()->assertJsonPath('type', 'task')->assertJsonPath('phones_hidden', false)->json('id');
        // Booked → numbers are visible to the parties of the booking (REQ-MSG-002).
        $this->orgApi($c, 'GET', '')->assertOk();
        $list = $this->as($c['token'], 'org:'.$c['org'])->getJson('/api/v1/conversations')->assertOk()->assertJsonPath('unread', 1);
        $msgs = $this->as($c['token'], 'org:'.$c['org'])->getJson("/api/v1/conversations/$conv/messages")->assertOk();
        $this->assertStringContainsString('07701234567', $msgs->json('data.0.body'));
        $this->assertFalse($msgs->json('data.0.read'));
        $this->as($c['token'], 'org:'.$c['org'])->postJson("/api/v1/conversations/$conv/read", ['message_id' => $msgs->json('data.0.id')])->assertOk();
        $this->assertTrue($w()->getJson("/api/v1/conversations/$conv/messages")->json('data.0.read'));   // read receipt

        // Photo and voice note; bodies are encrypted at rest; offline retries are deduplicated.
        $this->as($c['token'], 'org:'.$c['org'])->post("/api/v1/conversations/$conv/messages", ['file' => UploadedFile::fake()->image('door.jpg')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('kind', 'image');
        $w()->post("/api/v1/conversations/$conv/messages", ['file' => UploadedFile::fake()->create('note.m4a', 50, 'audio/mp4')], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('kind', 'voice');
        $w()->postJson("/api/v1/conversations/$conv/messages", ['body' => 'تم', 'client_uuid' => 'u-1'])->assertCreated();
        $w()->postJson("/api/v1/conversations/$conv/messages", ['body' => 'تم', 'client_uuid' => 'u-1'])->assertCreated();
        $this->assertSame(4, DB::table('messages')->count());
        $this->assertStringNotContainsString('07701234567', (string) DB::table('messages')->orderBy('id')->value('body_enc'));

        // Outsiders see nothing and cannot join the live channel (REQ-MSG-003).
        [$other] = $this->verifiedWorker();
        $this->as($other, 'worker')->getJson("/api/v1/conversations/$conv/messages")->assertNotFound();
        $this->as($other, 'worker')->postJson('/api/v1/realtime/auth', ['socket_id' => '1.2', 'channel_name' => "private-conversation.$conv"])->assertForbidden();
        config(['rafgo.realtime.key' => 'k', 'rafgo.realtime.secret' => 's']);
        $auth = $w()->postJson('/api/v1/realtime/auth', ['socket_id' => '1.2', 'channel_name' => "private-conversation.$conv"])->assertOk()->json('auth');
        $this->assertSame('k:'.hash_hmac('sha256', "1.2:private-conversation.$conv", 's'), $auth);
        $this->assertDatabaseHas('user_notifications', ['type' => 'message.received']);
    }

    public function test_direct_messages_mask_phone_numbers_before_any_booking(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $task = $this->publishedTask($org, $token, ['assignment_method' => 'application']);
        [$w, $wUlid] = $this->verifiedWorker();
        // No relationship yet → cannot message.
        $this->as($token, 'org:'.$org)->postJson('/api/v1/conversations', ['type' => 'direct', 'worker_id' => $wUlid])->assertForbidden()->assertJsonPath('code', 'messages.no_relationship');
        $this->as($w, 'worker')->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson("/api/v1/tasks/$task/applications", ['note' => 'متاح'])->assertCreated();
        $conv = $this->as($token, 'org:'.$org)->postJson('/api/v1/conversations', ['type' => 'direct', 'worker_id' => $wUlid, 'body' => 'اتصل بي على 0770 123 4567'])
            ->assertCreated()->assertJsonPath('phones_hidden', true)->json('id');
        $m = $this->as($w, 'worker')->getJson("/api/v1/conversations/$conv/messages")->assertOk();
        $this->assertSame('اتصل بي على [•••]', $m->json('data.0.body'));
        $this->assertTrue($m->json('data.0.masked'));
        // Workers start conversations only from a booked task.
        $this->as($w, 'worker')->postJson('/api/v1/conversations', ['type' => 'task', 'task_id' => $task])->assertForbidden()->assertJsonPath('code', 'messages.not_booked');
    }

    public function test_report_reaches_support_and_block_stops_both_sides(): void
    {
        $c = $this->bookedWork();
        $w = fn () => $this->as($c['worker'], 'worker');
        $o = fn () => $this->as($c['token'], 'org:'.$c['org']);
        $conv = $w()->postJson('/api/v1/conversations', ['type' => 'task', 'task_id' => $c['task'], 'body' => 'مرحبا'])
            ->assertCreated()->assertJsonPath('can_block', true)->assertJsonPath('blocked', false)->json('id');
        $msg = $o()->postJson("/api/v1/conversations/$conv/messages", ['body' => 'رسالة مسيئة'])->assertCreated()->json('id');

        $sup = $w()->postJson("/api/v1/conversations/$conv/report", ['reason' => 'abuse', 'details' => 'كلام غير لائق', 'message_id' => $msg])->assertCreated()->json('support_conversation');
        $w()->postJson("/api/v1/conversations/$conv/report", ['reason' => 'nonsense'])->assertStatus(422);
        $w()->postJson("/api/v1/conversations/$sup/report", ['reason' => 'abuse'])->assertStatus(422)->assertJsonPath('code', 'messages.not_reportable');
        [, $cs] = $this->platformStaff('customer_support');
        $this->as($cs)->getJson('/api/v1/admin/support/conversations')->assertOk()->assertJsonPath('data.0.id', $sup);

        // The worker blocks: neither side can write, the organization cannot lift it, and the worker can.
        $w()->putJson("/api/v1/conversations/$conv/block")->assertOk()->assertJsonPath('blocked_by_me', true);
        $o()->postJson("/api/v1/conversations/$conv/messages", ['body' => 'مرة أخرى'])->assertForbidden()->assertJsonPath('code', 'messages.blocked');
        $w()->postJson("/api/v1/conversations/$conv/messages", ['body' => 'رد'])->assertForbidden();
        $o()->deleteJson("/api/v1/conversations/$conv/block")->assertOk()->assertJsonPath('blocked', true)->assertJsonPath('blocked_by_me', false);
        $w()->deleteJson("/api/v1/conversations/$conv/block")->assertOk()->assertJsonPath('blocked', false);
        $o()->postJson("/api/v1/conversations/$conv/messages", ['body' => 'شكراً'])->assertCreated();

        [$other] = $this->verifiedWorker();
        $this->as($other, 'worker')->postJson("/api/v1/conversations/$conv/report", ['reason' => 'spam'])->assertNotFound();
        $this->as($other, 'worker')->putJson("/api/v1/conversations/$conv/block")->assertNotFound();
    }

    public function test_support_conversation_reaches_support_staff_only(): void
    {
        [$u, $token] = $this->loginViaOtp();
        $conv = $this->as($token)->postJson('/api/v1/conversations', ['type' => 'support', 'subject' => 'مشكلة في الدخول', 'body' => 'لا يصلني الرمز'])->assertCreated()->json('id');
        [, $cs] = $this->platformStaff('customer_support');
        [, $fin] = $this->platformStaff('finance_manager');
        $this->as($fin)->getJson('/api/v1/admin/support/conversations')->assertForbidden();
        $this->as($cs)->getJson('/api/v1/admin/support/conversations')->assertOk()->assertJsonPath('data.0.id', $conv);
        $this->as($cs)->postJson("/api/v1/admin/support/conversations/$conv/messages", ['body' => 'جرّب مرة أخرى الآن'])->assertCreated();
        $this->as($token)->getJson("/api/v1/conversations/$conv/messages")->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_referral_rewards_only_after_qualification_and_never_as_money(): void
    {
        [, $mk] = $this->platformStaff('platform_marketing_manager');
        $this->as($mk)->postJson('/api/v1/admin/referral-programs', ['name' => ['ar' => 'ادعُ زميلاً'], 'audience' => 'worker',
            'qualification' => ['type' => 'approved_tasks', 'count' => 1], 'reward' => ['type' => 'non_cash', 'description' => 'حقيبة عمل رف كو'], 'starts_on' => today()->toDateString()])->assertCreated();
        [$refTok] = $this->verifiedWorker();
        $code = $this->as($refTok)->getJson('/api/v1/me/referral')->assertOk()->json('code');
        $this->as($refTok)->postJson('/api/v1/me/referral/apply', ['code' => $code])->assertStatus(422)->assertJsonPath('code', 'referral.self');

        // The new worker enters the code; nothing is earned by signing up.
        $c = $this->bookedWork();
        $this->as($c['worker'])->postJson('/api/v1/me/referral/apply', ['code' => $code])->assertCreated()->assertJsonPath('status', 'pending');
        $this->as($c['worker'])->postJson('/api/v1/me/referral/apply', ['code' => $code])->assertStatus(409);
        $this->artisan('rafgo:trust:sweep')->assertSuccessful();
        $this->assertSame('pending', DB::table('referrals')->value('status'));

        // After the first approved task it qualifies, and the reward is non-cash, fulfilled by staff.
        $this->approvedWork([], null, $c);
        $this->artisan('rafgo:trust:sweep')->assertSuccessful();
        $mine = $this->as($refTok)->getJson('/api/v1/me/referral')->assertOk()->assertJsonPath('data.0.status', 'qualified')->assertJsonPath('data.0.reward.kind', 'non_cash');
        [, $mk] = $this->platformStaff('platform_marketing_manager');   // staff sessions last 12 hours; the clock moved two days
        $this->as($mk)->postJson('/api/v1/admin/referral-rewards/'.$mine->json('data.0.reward.id').'/fulfil')->assertOk();
        $this->assertFalse(Schema::hasColumn('referral_rewards', 'amount_iqd'));
    }

    public function test_shared_device_sends_a_referral_to_review(): void
    {
        [, $mk] = $this->platformStaff('platform_marketing_manager');
        $this->as($mk)->postJson('/api/v1/admin/referral-programs', ['name' => ['ar' => 'برنامج'], 'audience' => 'worker',
            'qualification' => ['type' => 'approved_tasks', 'count' => 3], 'reward' => ['type' => 'non_cash', 'description' => 'شارة'], 'starts_on' => today()->toDateString()])->assertCreated();
        [, $a] = $this->loginViaOtp(null, 'same-phone');
        [, $b] = $this->loginViaOtp(null, 'same-phone');
        $code = $this->as($a)->getJson('/api/v1/me/referral')->json('code');
        $this->as($b)->postJson('/api/v1/me/referral/apply', ['code' => $code])->assertCreated()->assertJsonPath('status', 'review');
        $this->as($mk)->getJson('/api/v1/admin/referrals?status=review')->assertOk()->assertJsonPath('data.0.flags', ['shared_device']);
    }

    public function test_crm_pipeline_offers_and_conversion(): void
    {
        [, $sales] = $this->platformStaff('sales_manager');
        $lead = $this->as($sales)->postJson('/api/v1/admin/crm/leads', ['company_name' => 'شركة دجلة للأغذية', 'governorate' => 'BGD', 'source' => 'event',
            'next_follow_up_on' => today()->toDateString(), 'contacts' => [['name' => 'سارة', 'role' => 'مديرة المبيعات', 'phone' => '07801112222']]])->assertCreated();
        $id = $lead->json('id');
        $this->assertStringNotContainsString('07801112222', (string) DB::table('crm_contacts')->value('phone_enc'));
        $this->as($sales)->getJson('/api/v1/admin/crm/leads?due=1')->assertOk()->assertJsonPath('pipeline.follow_ups_due', 1)->assertJsonCount(1, 'data');
        $offer = $this->as($sales)->postJson("/api/v1/admin/crm/leads/$id/actions", ['action' => 'offer', 'title' => 'عمولة ترويجية 10% لثلاثة أشهر', 'commission_pct' => 10])->assertCreated()->json('offers.0.id');
        $this->as($sales)->postJson("/api/v1/admin/crm/offers/$offer/status", ['status' => 'accepted'])->assertStatus(409);   // must be sent first
        $this->as($sales)->postJson("/api/v1/admin/crm/offers/$offer/status", ['status' => 'sent'])->assertOk();
        $this->as($sales)->postJson("/api/v1/admin/crm/offers/$offer/status", ['status' => 'accepted'])->assertOk();
        [$org] = $this->verifiedOrg();
        $this->as($sales)->patchJson("/api/v1/admin/crm/leads/$id", ['stage' => 'lost', 'lock_version' => 0])->assertStatus(422);
        $this->as($sales)->patchJson("/api/v1/admin/crm/leads/$id", ['stage' => 'won', 'converted_organization' => $org, 'lock_version' => 0])->assertOk()->assertJsonPath('stage', 'won');
        $this->as($sales)->patchJson("/api/v1/admin/crm/leads/$id", ['stage' => 'lost', 'lost_reason' => 'x', 'lock_version' => 0])->assertStatus(409);   // stale version
        $p = $this->as($sales)->getJson('/api/v1/admin/crm/leads')->assertOk()->json('pipeline');
        $this->assertSame(100.0, (float) $p['conversion_rate']);
        $this->assertSame(1, $p['converted_registered']);
        $this->assertGreaterThanOrEqual(4, count($this->as($sales)->getJson("/api/v1/admin/crm/leads/$id")->json('activities')));
    }
}
