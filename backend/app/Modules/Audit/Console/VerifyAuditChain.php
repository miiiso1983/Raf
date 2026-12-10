<?php

namespace App\Modules\Audit\Console;

use App\Modules\Audit\Services\AuditLogger;
use Illuminate\Console\Command;

class VerifyAuditChain extends Command
{
    protected $signature = 'rafgo:audit:verify';

    protected $description = 'Verify the audit_events hash chain (nightly job).';

    public function handle(AuditLogger $audit): int
    {
        $r = $audit->verifyChain();
        if ($r['ok']) {
            $this->info("Audit chain OK ({$r['checked']} events).");

            return self::SUCCESS;
        }
        $this->error("Audit chain BROKEN at event id {$r['broken_at']} after {$r['checked']} valid events.");

        return self::FAILURE;
    }
}
