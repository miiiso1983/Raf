<?php

namespace App\Modules\Finance\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Marketplace\Models\Task;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\Organization;
use Illuminate\Support\Facades\DB;

/**
 * Credit limits (FINANCIAL_RULES §9, REQ-BIL-005…007).
 * exposure = unpaid issued invoices + earned uninvoiced commission + commission reserved on open bookings.
 * The organization's credit row is locked FOR UPDATE while checking and reserving, so two bookings cannot both
 * pass a check that only one of them fits (AT-39). Over the limit only new publishing / booking is blocked;
 * approvals, payments and collections always continue.
 */
class CreditControl
{
    public function __construct(private readonly Settings $settings, private readonly AuditLogger $audit) {}

    /** @return array{limit_iqd:int, policy:string, exposure_iqd:int, available_iqd:int, invoices_due_iqd:int, uninvoiced_iqd:int, reserved_iqd:int} */
    public function summary(int $orgId, bool $locking = false): array
    {
        $row = DB::table('credit_limits')->where('organization_id', $orgId)->first();
        $limit = $row ? (int) $row->limit_iqd : (int) $this->settings->get('billing.default_credit_limit_iqd');
        $policy = $row ? $row->policy : (string) $this->settings->get('billing.over_limit_policy');
        // Inside a check-and-reserve transaction the sums must be locking reads: a plain read under REPEATABLE READ uses the
        // snapshot taken before the credit-row lock wait and misses reservations committed meanwhile (found by ConcurrencyTest).
        $q = fn (string $table) => $locking ? DB::table($table)->sharedLock() : DB::table($table);
        $invoices = (int) $q('invoices')->where('organization_id', $orgId)->whereIn('status', ['issued', 'partially_paid'])
            ->sum(DB::raw('total_iqd - credited_iqd - paid_iqd'));
        $uninvoiced = (int) $q('commission_records')->where('organization_id', $orgId)->whereNull('invoice_line_id')->sum('amount_iqd');
        $reserved = (int) $q('credit_reservations')->where(['organization_id' => $orgId, 'status' => 'reserved'])->sum('amount_iqd');
        $exposure = $invoices + $uninvoiced + $reserved;

        return ['limit_iqd' => $limit, 'policy' => $policy, 'exposure_iqd' => $exposure, 'available_iqd' => $limit - $exposure,
            'invoices_due_iqd' => $invoices, 'uninvoiced_iqd' => $uninvoiced, 'reserved_iqd' => $reserved];
    }

    /** Publish check for required_workers × estimated commission (no reservation: bookings reserve the real amount). */
    public function assertCanPublish(Task $task, int $estimate): void
    {
        $this->lock($task->organization_id);
        $s = $this->summary($task->organization_id, true);
        if ($s['policy'] === 'block_publish_and_confirm' && $estimate > $s['available_iqd']) {
            throw DomainError::make('credit.limit_exceeded', 422, ['available' => max(0, $s['available_iqd'])], ['available_iqd' => $s['available_iqd'], 'required_iqd' => $estimate]);
        }
    }

    /** Inside the booking transaction, after task → slot → worker locks. */
    public function reserve(Assignment $a, int $orgId, int $amount): void
    {
        $this->lock($orgId);
        $s = $this->summary($orgId, true);
        if ($s['policy'] !== 'warn_only' && $amount > $s['available_iqd']) {
            throw DomainError::make('credit.limit_exceeded', 422, ['available' => max(0, $s['available_iqd'])], ['available_iqd' => $s['available_iqd'], 'required_iqd' => $amount]);
        }
        DB::table('credit_reservations')->insertOrIgnore([
            'organization_id' => $orgId, 'assignment_id' => $a->id, 'amount_iqd' => $amount, 'status' => 'reserved', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** REQ-BIL-007: cancellation, rejection and no-show give the reserved commission back. */
    public function release(int $assignmentId, string $reason): void
    {
        DB::table('credit_reservations')->where(['assignment_id' => $assignmentId, 'status' => 'reserved'])
            ->update(['status' => 'released', 'released_reason' => $reason, 'updated_at' => now()]);
    }

    public function convert(int $assignmentId): void
    {
        DB::table('credit_reservations')->where(['assignment_id' => $assignmentId, 'status' => 'reserved'])
            ->update(['status' => 'converted', 'updated_at' => now()]);
    }

    public function setLimit(int $orgId, int $limit, string $policy, string $reason, int $by, ?string $notes): array
    {
        return DB::transaction(function () use ($orgId, $limit, $policy, $reason, $by, $notes) {
            $before = $this->summary($orgId);
            $this->lock($orgId);
            DB::table('credit_limits')->where('organization_id', $orgId)->update([
                'limit_iqd' => $limit, 'policy' => $policy, 'set_by' => $by, 'set_at' => now(), 'notes' => $notes, 'updated_at' => now(),
            ]);
            DB::table('credit_limit_history')->insert(['organization_id' => $orgId, 'limit_iqd' => $limit, 'policy' => $policy, 'set_by' => $by, 'reason' => $reason, 'created_at' => now()]);
            $this->audit->record('finance.credit_limit_set', Organization::find($orgId),
                ['limit_iqd' => $before['limit_iqd'], 'policy' => $before['policy']], ['limit_iqd' => $limit, 'policy' => $policy, 'reason' => $reason]);

            return $this->summary($orgId);
        });
    }

    /**
     * Creates the row on first use (from the platform default), then locks it. Bookings take this lock right after the
     * task and slot locks, so bookings of one organization are serialized before any assignment range locks (lock order
     * task → slot → credit → worker); this also removes gap-lock deadlocks between them.
     */
    public function lock(int $orgId): void
    {
        if (! DB::table('credit_limits')->where('organization_id', $orgId)->exists()) {   // avoid INSERT IGNORE's shared lock on the hot path
            DB::table('credit_limits')->insertOrIgnore([
                'organization_id' => $orgId, 'limit_iqd' => (int) $this->settings->get('billing.default_credit_limit_iqd'),
                'policy' => (string) $this->settings->get('billing.over_limit_policy'), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('credit_limits')->where('organization_id', $orgId)->lockForUpdate()->first();
    }
}
