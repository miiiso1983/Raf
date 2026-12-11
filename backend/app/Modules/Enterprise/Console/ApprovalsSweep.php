<?php

namespace App\Modules\Enterprise\Console;

use App\Modules\Enterprise\Services\Approvals;
use Illuminate\Console\Command;

/** Escalates approval steps past their deadline once, then expires them (REQ-APR-001). */
class ApprovalsSweep extends Command
{
    protected $signature = 'rafgo:approvals:sweep';

    protected $description = 'Escalate or expire overdue approval requests';

    public function handle(Approvals $approvals): int
    {
        $n = $approvals->sweep();
        $this->info("escalated: {$n['escalated']}, expired: {$n['expired']}");

        return self::SUCCESS;
    }
}
