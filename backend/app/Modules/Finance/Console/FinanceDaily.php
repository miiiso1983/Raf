<?php

namespace App\Modules\Finance\Console;

use App\Modules\Finance\Services\Receivables;
use Illuminate\Console\Command;

/** Daily finance housekeeping: flag overdue worker receivables and notify both parties. */
class FinanceDaily extends Command
{
    protected $signature = 'rafgo:finance:daily';

    protected $description = 'Flag overdue receivables';

    public function handle(Receivables $receivables): int
    {
        $this->info('overdue flagged: '.$receivables->sweepOverdue());

        return self::SUCCESS;
    }
}
