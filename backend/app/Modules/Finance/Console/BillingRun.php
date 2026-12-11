<?php

namespace App\Modules\Finance\Console;

use App\Modules\Finance\Services\Billing;
use Illuminate\Console\Command;

/** Issues commission invoices for a closed month (default: previous month, Baghdad time). Safe to run again. */
class BillingRun extends Command
{
    protected $signature = 'rafgo:billing:run {period? : YYYY-MM, defaults to the previous month}';

    protected $description = 'Issue monthly commission invoices (idempotent)';

    public function handle(Billing $billing): int
    {
        $r = $billing->run($this->argument('period') ?? Billing::previousPeriod());
        $this->info(json_encode($r));

        return self::SUCCESS;
    }
}
