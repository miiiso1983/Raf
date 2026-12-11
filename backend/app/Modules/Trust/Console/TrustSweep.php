<?php

namespace App\Modules\Trust\Console;

use App\Modules\Growth\Services\Referrals;
use App\Modules\Trust\Services\DisputeCenter;
use App\Modules\Trust\Services\Ratings;
use App\Modules\Trust\Services\Reliability;
use App\Modules\Trust\Services\RiskCenter;
use Illuminate\Console\Command;

/**
 * Phase 6 housekeeping: reveal ratings whose window closed (BR-RAT-01), refresh reliability and levels,
 * close enforced disputes after the appeal window, qualify referrals, and run the Risk Center detectors.
 */
class TrustSweep extends Command
{
    protected $signature = 'rafgo:trust:sweep';

    protected $description = 'Reveal ratings, refresh reliability, close disputes, qualify referrals, scan for risk patterns';

    public function handle(Ratings $ratings, Reliability $reliability, DisputeCenter $disputes, Referrals $referrals, RiskCenter $risk): int
    {
        $this->info('ratings revealed: '.$ratings->sweep());
        $this->info('workers refreshed: '.$reliability->refreshDue());
        $this->info('disputes closed: '.$disputes->sweep());
        $this->info('referrals qualified: '.$referrals->sweep());
        $this->info('risk signals: '.json_encode($risk->scan()));

        return self::SUCCESS;
    }
}
