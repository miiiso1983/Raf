<?php

namespace Tests\Feature\Phase7;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Phase2\MarketplaceHelpers;
use Tests\TestCase;

/** Phase 7 performance (REQ-NFR-003): list endpoints must not run one query per row (N+1). */
class QueryScalingTest extends TestCase
{
    use MarketplaceHelpers, RefreshDatabase;

    private function queries(callable $call): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $call();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    }

    public function test_feed_and_task_list_query_counts_do_not_grow_with_rows(): void
    {
        [$org, $owner] = $this->verifiedOrg();
        [$worker] = $this->verifiedWorker();
        $feed = fn () => $this->as($worker, 'worker')->getJson('/api/v1/tasks/feed')->assertOk();
        $list = fn () => $this->as($owner, 'org:'.$org)->getJson("/api/v1/organizations/{$org}/tasks")->assertOk();

        for ($i = 0; $i < 2; $i++) {
            $this->publishedTask($org, $owner, ['title' => "مهمة $i"]);
        }
        [$feedSmall, $listSmall] = [$this->queries($feed), $this->queries($list)];

        for ($i = 2; $i < 12; $i++) {
            $this->publishedTask($org, $owner, ['title' => "مهمة $i"]);
        }
        $this->assertCount(12, $feed()->json('data'));
        [$feedBig, $listBig] = [$this->queries($feed), $this->queries($list)];

        // Ten more rows may add at most a couple of queries (distinct reference data), never one per row.
        $this->assertLessThanOrEqual($feedSmall + 2, $feedBig, "feed: $feedSmall → $feedBig queries");
        $this->assertLessThanOrEqual($listSmall + 2, $listBig, "task list: $listSmall → $listBig queries");
    }
}
