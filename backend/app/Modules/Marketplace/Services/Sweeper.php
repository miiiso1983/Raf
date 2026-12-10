<?php

namespace App\Modules\Marketplace\Services;

use Illuminate\Support\Facades\DB;

/** Time-driven posting transitions (TASK_LIFECYCLE §2) and expiry of holds (REQ-ASG-011). */
class Sweeper
{
    public function __construct(private Booking $booking) {}

    /** @return array{offers_expired: int, tasks_expired: int, tasks_started: int} */
    public function run(): array
    {
        $offers = $this->booking->expireOffers();
        // Started with nobody booked → expired; started with at least one booking → in execution (Phase 3 takes over).
        $expired = DB::table('tasks')->whereIn('posting_status', ['published'])->where('starts_at', '<=', now())->where('booked_count', 0)
            ->update(['posting_status' => 'expired', 'updated_at' => now()]);
        $started = DB::table('tasks')->whereIn('posting_status', ['published', 'filled'])->where('starts_at', '<=', now())->where('booked_count', '>', 0)
            ->update(['posting_status' => 'in_execution', 'updated_at' => now()]);
        DB::table('tasks')->where('posting_status', 'draft')->where('starts_at', '<=', now())->update(['posting_status' => 'expired', 'updated_at' => now()]);

        return ['offers_expired' => $offers, 'tasks_expired' => $expired, 'tasks_started' => $started];
    }
}
