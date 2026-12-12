<?php

namespace Tests\Feature\Staging;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Phase2\MarketplaceHelpers;
use Tests\TestCase;

/** ADR-068: store-review demo accounts sign in with a password, see their demo data, and never meet real users. */
class ReviewDemoTest extends TestCase
{
    use MarketplaceHelpers, RefreshDatabase;

    private array $device = ['device_uid' => 'review-phone', 'platform' => 'ios'];

    public function test_review_accounts_work_and_stay_apart_from_real_data(): void
    {
        $this->seed();
        // A real company with a real task nearby, and a real worker nearby.
        [$realOrg, $realOwner] = $this->verifiedOrg();
        $realTask = $this->publishedTask($realOrg, $realOwner);
        [$realWorker] = $this->verifiedWorker(33.3125, 44.4205);

        $this->assertSame(0, Artisan::call('rafgo:review-demo'));
        preg_match_all('/PASSWORD (\S+) (\S+)/', Artisan::output(), $m, PREG_SET_ORDER);
        $pw = collect($m)->mapWithKeys(fn ($r) => [$r[1] => $r[2]]);
        $this->assertCount(3, $pw);
        $this->assertSame(0, DB::table('personal_access_tokens')->where('name', 'like', 'web:%')->whereIn('tokenable_id', DB::table('users')->where('username', 'like', 'review_%')->pluck('id'))->count(), 'setup sessions removed');

        // Worker: password sign-in, three demo tasks, no real task.
        $w = $this->postJson('/api/v1/auth/login', ['login' => 'review_worker', 'password' => $pw['review_worker'], 'device' => $this->device])->assertOk()->json('token');
        $feed = $this->as($w, 'worker')->getJson('/api/v1/tasks/feed')->assertOk()->json('data');
        $this->assertCount(3, $feed);
        $this->assertNotContains($realTask, array_column($feed, 'id'));
        $this->assertTrue($feed[0]['eligible'], $feed[0]['ineligible_reason'] ?? '');

        // Company owner: password sign-in, verified, one approval waiting.
        $c = $this->postJson('/api/v1/auth/login', ['login' => 'review_company', 'password' => $pw['review_company'], 'device' => ['device_uid' => 'review-phone-2', 'platform' => 'ios']])->assertOk()->json('token');
        $me = $this->as($c)->getJson('/api/v1/me')->assertOk()->json();
        $org = $me['contexts'][0]['organization_id'];
        $this->assertSame('verified', $me['contexts'][0]['verification_status']);
        $this->as($c, "org:$org")->getJson("/api/v1/organizations/$org/approvals")->assertOk()->assertJsonPath('counts.inbox', 1);

        // One conversation from the demo company, which the worker can report and block.
        $this->as($w, 'worker')->getJson('/api/v1/conversations')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.can_block', true)->assertJsonPath('unread', 1);

        // Real workers never see or get demo tasks.
        $realFeed = $this->as($realWorker, 'worker')->getJson('/api/v1/tasks/feed')->assertOk()->json('data');
        $this->assertSame([$realTask], array_column($realFeed, 'id'));

        // Running again keeps passwords and does not duplicate anything.
        $this->assertSame(0, Artisan::call('rafgo:review-demo'));
        $this->assertStringNotContainsString('PASSWORD', Artisan::output());
        $this->assertSame(4, DB::table('tasks')->where('organization_id', DB::table('organizations')->where('ulid', $org)->value('id'))->count());
        $this->assertSame(1, DB::table('messages')->count());
    }
}
