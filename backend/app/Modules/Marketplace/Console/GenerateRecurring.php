<?php

namespace App\Modules\Marketplace\Console;

use App\Modules\Marketplace\Models\RecurringSchedule;
use App\Modules\Marketplace\Services\Recurring;
use Illuminate\Console\Command;

/** Hourly: keep each active recurring schedule generated up to its horizon (REQ-TSK-004). */
class GenerateRecurring extends Command
{
    protected $signature = 'rafgo:tasks:generate-recurring';

    protected $description = 'Generate recurring task occurrences within the horizon';

    public function handle(Recurring $recurring): int
    {
        $n = 0;
        foreach (RecurringSchedule::where('status', 'active')->where('end_date', '>=', today())->get() as $s) {
            $n += $recurring->generate($s);
        }
        $this->line("created {$n}");

        return self::SUCCESS;
    }
}
