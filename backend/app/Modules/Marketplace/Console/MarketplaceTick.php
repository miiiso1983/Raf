<?php

namespace App\Modules\Marketplace\Console;

use App\Modules\FieldOps\Services\FieldSweeper;
use App\Modules\Marketplace\Services\Sweeper;
use App\Modules\Marketplace\Services\Waves;
use Illuminate\Console\Command;

/** Every minute: expire holds, move posting states with time, run field timers (no-show, auto-approval), then send due waves. */
class MarketplaceTick extends Command
{
    protected $signature = 'rafgo:marketplace:tick';

    protected $description = 'Expire offers, advance task states and send notification waves';

    public function handle(Sweeper $sweeper, Waves $waves, FieldSweeper $field): int
    {
        $r = $sweeper->run() + $field->run();
        $r['notifications_sent'] = $waves->run();
        $this->line(json_encode($r));

        return self::SUCCESS;
    }
}
