<?php

namespace App\Modules\Enterprise\Console;

use App\Modules\Enterprise\Services\Reports;
use Illuminate\Console\Command;

/** Rebuilds the KPI summary table (REQ-RPT-002). Default window: 60 days back to 30 days ahead (local dates). */
class ReportsRefresh extends Command
{
    protected $signature = 'rafgo:reports:refresh {--from=} {--to=}';

    protected $description = 'Rebuild kpi_daily for a date range';

    public function handle(Reports $reports): int
    {
        $from = $this->option('from') ?: now('Asia/Baghdad')->subDays(60)->toDateString();
        $to = $this->option('to') ?: now('Asia/Baghdad')->addDays(30)->toDateString();
        $this->info("kpi_daily rows for $from..$to: ".$reports->refresh($from, $to));

        return self::SUCCESS;
    }
}
