<?php

namespace App\Modules\Finance\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Enterprise\Services\Budgets;
use App\Modules\Finance\Models\Dispute;
use App\Modules\Finance\Models\Receivable;
use App\Modules\Finance\Models\WriteOff;
use App\Modules\Finance\Support\Money;
use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Marketplace\Models\Task;
use App\Modules\Marketplace\Models\TaskSlot;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Worker receivables (FINANCIAL_RULES §3–5, REQ-FIN-001…006).
 * RafGo records what the requester owes the worker and what each side says was paid; it never holds or moves the money.
 * Lines, payment records and confirmations are append-only; totals and status are recomputed from them.
 */
class Receivables
{
    public const TZ = 'Asia/Baghdad';

    public function __construct(
        private readonly Settings $settings,
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
        private readonly CreditControl $credit,
        private readonly CommissionEngine $commission,
        private readonly Budgets $budgets,
    ) {}

    /** Approval (manual or automatic) → exactly one receivable and the earned commission, inside the approval transaction. */
    public function onApproved(TaskSlot $slot, Assignment $a): void
    {
        if (DB::table('worker_receivables')->where('assignment_id', $a->id)->exists()) {
            return;
        }
        $terms = $this->terms($a);
        $task = DB::table('tasks')->where('id', $a->task_id)->first(['id', 'ulid', 'organization_id', 'ends_at']);
        $approvedAt = now();
        $anchor = $this->anchor($approvedAt, Carbon::parse($task->ends_at, 'UTC'), (int) ($terms['review_auto_approve_hours'] ?? 24));
        $rid = $this->create($a, $slot->id, (int) $task->organization_id, $terms, $anchor);

        $this->line($rid, 'agreed', (int) $terms['pay_per_worker_iqd'], 'assignment', $a->id);
        $extensions = DB::table('extension_requests')->where(['assignment_id' => $a->id, 'status' => 'accepted'])->get();
        foreach ($extensions as $e) {
            $this->line($rid, 'overtime', (int) $e->additional_pay_iqd, 'extension', $e->id);
        }

        // Commission is earned at approval, independent of the worker's receipt confirmation (REQ-COM-004).
        $snap = DB::table('commission_snapshots')->where('assignment_id', $a->id)->first();
        if (! $snap) {   // bookings made before Phase 4 had no snapshot: compute once now
            $this->commission->snapshot($a, Task::withoutGlobalScope('tenant')->find($a->task_id));
            $snap = DB::table('commission_snapshots')->where('assignment_id', $a->id)->first();
        }
        $period = $approvedAt->copy()->setTimezone(self::TZ)->format('Y-m');
        $this->commissionRecord($slot->id, $a, (int) $task->organization_id, 'task', 'assignment:'.$a->id, (int) $snap->base_iqd, $snap->rate_pct, (int) $snap->requester_share_iqd, $snap->payer_model, $period);
        foreach ($extensions as $e) {
            // Overtime is charged at the booking's percentage; fixed-fee and exempt bookings add nothing (FINANCIAL_RULES §6.3).
            $amount = $snap->rate_pct !== null ? Money::percent((int) $e->additional_pay_iqd, $snap->rate_pct, Money::unit($snap->rounding)) : 0;
            $this->commissionRecord($slot->id, $a, (int) $task->organization_id, 'overtime', 'extension:'.$e->id, (int) $e->additional_pay_iqd, $snap->rate_pct, $amount, $snap->payer_model, $period);
        }
        $this->credit->convert($a->id);
        $r = $this->recompute($rid);
        $this->budgets->approve($a->id, $rid, (int) $r->total_iqd);   // reserved → approved (+ overtime), REQ-CMP-003
        $this->audit->record('receivable.created', Receivable::find($rid), null, ['total_iqd' => $r->total_iqd, 'due_at' => $r->due_at]);
        $this->notifyWorker($r, 'receivable.created', ['amount_iqd' => (int) $r->total_iqd, 'due_at' => $this->iso($r->due_at)]);
    }

    /** Requester cancellation with a compensation percentage (BUSINESS_RULES §6). No commission on compensation (OD-07). */
    public function onCancellation(Assignment $a, int $pct): void
    {
        if ($pct <= 0 || DB::table('worker_receivables')->where('assignment_id', $a->id)->exists()) {
            return;
        }
        $terms = $this->terms($a);
        $amount = Money::percent((int) $terms['pay_per_worker_iqd'], (string) $pct);
        if ($amount <= 0) {
            return;
        }
        $orgId = (int) DB::table('tasks')->where('id', $a->task_id)->value('organization_id');
        $rid = $this->create($a, $a->task_slot_id, $orgId, $terms, now());
        $this->line($rid, 'cancellation_compensation', $amount, 'assignment', $a->id, $pct.'%');
        $r = $this->recompute($rid);
        $this->budgets->compensate($a->id, $rid, $amount);
        $this->audit->record('receivable.created', Receivable::find($rid), null, ['total_iqd' => $amount, 'kind' => 'cancellation_compensation']);
        $this->notifyWorker($r, 'receivable.compensation', ['amount_iqd' => $amount, 'due_at' => $this->iso($r->due_at)]);
    }

    /** REQ-FIN-003: requester records an off-platform payment (partial allowed, never more than outstanding). */
    public function recordPayment(Receivable $r, int $userId, array $data, string $key): array
    {
        return DB::transaction(function () use ($r, $userId, $data, $key) {
            $row = $this->lock($r->id);
            if ($dup = DB::table('direct_payment_records')->where(['receivable_id' => $row->id, 'idempotency_key' => $key])->first()) {
                return ['payment' => $dup->ulid, 'receivable' => $this->recompute($row->id)];
            }
            if ($row->status === 'written_off') {
                throw DomainError::make('payment.invalid_state', 409);
            }
            $outstanding = (int) $row->total_iqd - max((int) $row->recorded_paid_iqd, (int) $row->confirmed_paid_iqd);
            if ($data['amount_iqd'] > $outstanding) {
                throw DomainError::make('payment.exceeds_outstanding', 422, ['outstanding' => $outstanding], ['outstanding_iqd' => $outstanding]);
            }
            $ulid = (string) Str::ulid();
            $id = DB::table('direct_payment_records')->insertGetId([
                'ulid' => $ulid, 'receivable_id' => $row->id, 'recorded_by_user_id' => $userId, 'amount_iqd' => $data['amount_iqd'],
                'method' => $data['method'], 'paid_on' => $data['paid_on'], 'reference' => $data['reference'] ?? null, 'note' => $data['note'] ?? null,
                'idempotency_key' => $key, 'created_at' => now(),
            ]);
            $after = $this->recompute($row->id);
            $this->audit->record('payment.recorded', Receivable::find($row->id), ['recorded_paid_iqd' => (int) $row->recorded_paid_iqd], ['recorded_paid_iqd' => (int) $after->recorded_paid_iqd, 'record' => $ulid]);
            $this->notifyWorker($after, 'payment.recorded', ['amount_iqd' => (int) $data['amount_iqd'], 'payment_id' => $ulid], 'payment.recorded:'.$ulid);

            return ['payment' => $ulid, 'receivable' => $after, 'id' => $id];
        });
    }

    /** A recorded payment can be cancelled by a new void record, only before the worker has confirmed it (§4.5). */
    public function voidPayment(Receivable $r, string $recordUlid, int $userId, string $reason): object
    {
        return DB::transaction(function () use ($r, $recordUlid, $userId, $reason) {
            $row = $this->lock($r->id);
            $rec = DB::table('direct_payment_records')->where(['receivable_id' => $row->id, 'ulid' => $recordUlid])->where('amount_iqd', '>', 0)->first()
                ?? throw DomainError::make('resource.not_found', 404);
            if (DB::table('direct_payment_records')->where('voids_record_id', $rec->id)->exists()) {
                throw DomainError::make('payment.already_voided', 409);
            }
            if (DB::table('payment_confirmations')->where('direct_payment_record_id', $rec->id)->exists()) {
                throw DomainError::make('payment.already_confirmed', 409);
            }
            $ulid = (string) Str::ulid();
            DB::table('direct_payment_records')->insert([
                'ulid' => $ulid, 'receivable_id' => $row->id, 'recorded_by_user_id' => $userId, 'amount_iqd' => -$rec->amount_iqd,
                'method' => $rec->method, 'paid_on' => now()->setTimezone(self::TZ)->toDateString(), 'note' => $reason,
                'voids_record_id' => $rec->id, 'idempotency_key' => 'void:'.$rec->ulid, 'created_at' => now(),
            ]);
            $after = $this->recompute($row->id);
            $this->audit->record('payment.voided', Receivable::find($row->id), ['record' => $rec->ulid], ['reason' => $reason]);
            $this->notifyWorker($after, 'payment.voided', ['amount_iqd' => (int) $rec->amount_iqd, 'reason' => $reason], 'payment.voided:'.$rec->ulid);

            return $after;
        });
    }

    /** REQ-FIN-004: only the worker's confirmation makes a receivable paid; a requester record alone is not proof. */
    public function confirm(Receivable $r, int $workerUserId, array $data, string $key): object
    {
        return DB::transaction(function () use ($r, $workerUserId, $data, $key) {
            $row = $this->lock($r->id);
            if (DB::table('payment_confirmations')->where(['receivable_id' => $row->id, 'idempotency_key' => $key])->exists()) {
                return $this->recompute($row->id);
            }
            if ($row->status === 'written_off') {
                throw DomainError::make('payment.invalid_state', 409);
            }
            $remaining = (int) $row->total_iqd - (int) $row->confirmed_paid_iqd;
            $outcome = $data['outcome'];
            $rec = null;
            if (! empty($data['payment_id'])) {
                $rec = DB::table('direct_payment_records')->where(['receivable_id' => $row->id, 'ulid' => $data['payment_id']])->where('amount_iqd', '>', 0)->first()
                    ?? throw DomainError::make('resource.not_found', 404);
                if (DB::table('direct_payment_records')->where('voids_record_id', $rec->id)->exists()) {
                    throw DomainError::make('payment.already_voided', 409);
                }
                if (DB::table('payment_confirmations')->where('direct_payment_record_id', $rec->id)->exists()) {
                    throw DomainError::make('payment.already_confirmed', 409);
                }
            } elseif ($outcome === 'not_received') {
                throw DomainError::make('validation.failed', 422, [], ['errors' => ['payment_id' => ['required']]]);
            } elseif ($outcome === 'confirmed_full' && ! isset($data['amount_iqd'])) {
                // "I received everything" with no record named: settle the oldest open record (if any) so the requester sees it confirmed.
                $rec = DB::table('direct_payment_records as p')->where('p.receivable_id', $row->id)->where('p.amount_iqd', '>', 0)
                    ->whereNotExists(fn ($q) => $q->from('direct_payment_records as v')->whereColumn('v.voids_record_id', 'p.id'))
                    ->whereNotExists(fn ($q) => $q->from('payment_confirmations as c')->whereColumn('c.direct_payment_record_id', 'p.id'))
                    ->where('p.amount_iqd', '<=', $remaining)->orderBy('p.id')->first();
            }
            $amount = match ($outcome) {
                'confirmed_full' => $rec ? (int) $rec->amount_iqd : (int) ($data['amount_iqd'] ?? $remaining),
                'confirmed_partial' => (int) ($data['amount_iqd'] ?? 0),
                default => 0,
            };
            if ($outcome === 'confirmed_partial' && ($amount <= 0 || ($rec && $amount >= (int) $rec->amount_iqd))) {
                throw DomainError::make('validation.failed', 422, [], ['errors' => ['amount_iqd' => ['partial amount must be above 0 and below the recorded amount']]]);
            }
            if ($amount > $remaining) {
                throw DomainError::make('payment.exceeds_outstanding', 422, ['outstanding' => $remaining], ['outstanding_iqd' => $remaining]);
            }
            DB::table('payment_confirmations')->insert([
                'ulid' => (string) Str::ulid(), 'receivable_id' => $row->id, 'direct_payment_record_id' => $rec?->id, 'worker_user_id' => $workerUserId,
                'confirmed_amount_iqd' => $amount, 'outcome' => $outcome, 'note' => $data['note'] ?? null, 'idempotency_key' => $key, 'created_at' => now(),
            ]);
            $after = $this->recompute($row->id);
            $this->audit->record('payment.confirmation', Receivable::find($row->id), ['confirmed_paid_iqd' => (int) $row->confirmed_paid_iqd], ['confirmed_paid_iqd' => (int) $after->confirmed_paid_iqd, 'outcome' => $outcome]);
            // A mismatch with the requester's record is flagged to the requester (§4.6); opening a dispute stays the worker's choice.
            $type = ($rec && $outcome !== 'confirmed_full') ? 'payment.discrepancy' : 'payment.confirmed';
            $this->notifyRequester($after, $type, ['amount_iqd' => $amount, 'recorded_iqd' => $rec ? (int) $rec->amount_iqd : null, 'outcome' => $outcome]);

            return $after;
        });
    }

    public function openDispute(Receivable $r, int $userId, string $reason, ?int $claim): object
    {
        return DB::transaction(function () use ($r, $userId, $reason, $claim) {
            $row = $this->lock($r->id);
            if ($row->status === 'paid' || $row->status === 'written_off') {
                throw DomainError::make('payment.invalid_state', 409);
            }
            try {
                $id = DB::table('disputes')->insertGetId([
                    'ulid' => (string) Str::ulid(), 'type' => 'payment', 'task_slot_id' => $row->task_slot_id, 'receivable_id' => $row->id,
                    'organization_id' => $row->organization_id, 'worker_profile_id' => $row->worker_profile_id, 'assignment_id' => $row->assignment_id,
                    'opened_by_user_id' => $userId, 'opened_by_side' => 'worker', 'against_party_type' => 'requester', 'claim_amount_iqd' => $claim, 'reason' => $reason,
                    'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw DomainError::make('dispute.already_open', 409);
            }
            DB::table('worker_receivables')->where('id', $row->id)->update(['dispute_open' => true, 'overdue' => false]);
            $after = $this->recompute($row->id);
            $this->audit->record('dispute.opened', Dispute::find($id), null, ['receivable' => $row->ulid, 'claim_amount_iqd' => $claim]);
            $this->notifyRequester($after, 'payment.disputed', ['claim_amount_iqd' => $claim]);

            return $after;
        });
    }

    /** Finance / dispute officer decision: optional signed adjustment line, then the receivable is open for settlement again. */
    public function resolveDispute(Dispute $d, int $staffId, string $note, int $adjustment): object
    {
        return DB::transaction(function () use ($d, $staffId, $note, $adjustment) {
            $row = $this->lock($d->receivable_id);
            $n = DB::table('disputes')->where('id', $d->id)->whereIn('status', ['open', 'awaiting_parties', 'under_review'])->update([
                'status' => 'resolved', 'decision' => json_encode(['note' => $note, 'adjustment_iqd' => $adjustment], JSON_UNESCAPED_UNICODE),
                'decided_by' => $staffId, 'decided_at' => now(), 'updated_at' => now(),
            ]);
            if ($n !== 1) {
                throw DomainError::make('dispute.invalid_state', 409);
            }
            if ($adjustment !== 0) {
                if ((int) $row->total_iqd + $adjustment < (int) $row->confirmed_paid_iqd) {
                    throw DomainError::make('payment.exceeds_outstanding', 422, ['outstanding' => (int) $row->total_iqd - (int) $row->confirmed_paid_iqd]);
                }
                $this->line($row->id, 'adjustment', $adjustment, 'dispute', $d->id, $note);
            }
            DB::table('worker_receivables')->where('id', $row->id)->update(['dispute_open' => false]);
            $after = $this->recompute($row->id);
            $this->audit->record('dispute.resolved', $d, ['status' => 'open'], ['status' => 'resolved', 'adjustment_iqd' => $adjustment, 'note' => $note]);
            $this->notifyWorker($after, 'payment.dispute_resolved', ['adjustment_iqd' => $adjustment, 'note' => $note]);
            $this->notifyRequester($after, 'payment.dispute_resolved', ['adjustment_iqd' => $adjustment, 'note' => $note]);

            return $after;
        });
    }

    /** Write-off needs a second finance approver (PERMISSIONS_MATRIX: receivables.write_off, 2-person). */
    public function requestWriteOff(Receivable $r, int $staffId, string $reason): WriteOff
    {
        return DB::transaction(function () use ($r, $staffId, $reason) {
            $row = $this->lock($r->id);
            $amount = (int) $row->total_iqd - (int) $row->confirmed_paid_iqd;
            if ($amount <= 0 || $row->status === 'written_off') {
                throw DomainError::make('payment.invalid_state', 409);
            }
            try {
                $w = WriteOff::create(['ulid' => (string) Str::ulid(), 'receivable_id' => $row->id, 'amount_iqd' => $amount, 'reason' => $reason, 'requested_by' => $staffId, 'status' => 'pending']);
            } catch (UniqueConstraintViolationException) {
                throw DomainError::make('write_off.pending_exists', 409);
            }
            $this->audit->record('receivable.write_off_requested', $w, null, ['amount_iqd' => $amount, 'reason' => $reason]);

            return $w;
        });
    }

    public function decideWriteOff(WriteOff $w, int $staffId, bool $approve, ?string $note): object
    {
        if ((int) $w->requested_by === $staffId) {
            throw DomainError::make('finance.second_approver_required', 403);
        }

        return DB::transaction(function () use ($w, $staffId, $approve, $note) {
            $row = $this->lock($w->receivable_id);
            $n = DB::table('receivable_write_offs')->where(['id' => $w->id, 'status' => 'pending'])
                ->update(['status' => $approve ? 'approved' : 'declined', 'decided_by' => $staffId, 'decided_at' => now(), 'updated_at' => now()]);
            if ($n !== 1) {
                throw DomainError::make('write_off.invalid_state', 409);
            }
            if ($approve) {
                $amount = (int) $row->total_iqd - (int) $row->confirmed_paid_iqd;
                $this->line($row->id, 'write_off', -$amount, 'write_off', $w->id, $w->reason);
            }
            $after = $this->recompute($row->id);
            $this->audit->record('receivable.write_off_'.($approve ? 'approved' : 'declined'), $w, ['status' => 'pending'], ['status' => $approve ? 'approved' : 'declined', 'note' => $note]);

            return $after;
        });
    }

    /** Daily: flag receivables past their due date (§4.4). Disputed ones are not overdue. */
    public function sweepOverdue(): int
    {
        $due = DB::table('worker_receivables')->where('overdue', false)->where('dispute_open', false)->where('due_at', '<', now())
            ->whereIn('status', ['payment_pending', 'partially_paid', 'receipt_confirmation_pending'])->limit(1000)->get();
        foreach ($due as $r) {
            if (DB::table('worker_receivables')->where(['id' => $r->id, 'overdue' => false])->update(['overdue' => true])) {
                $this->notifyRequester($r, 'receivable.overdue', ['amount_iqd' => (int) $r->total_iqd - (int) $r->confirmed_paid_iqd], 'receivable.overdue:'.$r->ulid);
                $this->notifyWorker($r, 'receivable.overdue', ['amount_iqd' => (int) $r->total_iqd - (int) $r->confirmed_paid_iqd], 'receivable.overdue:'.$r->ulid);
            }
        }

        return $due->count();
    }

    /** Totals and status from the append-only children (§4.1–4.3, REQ-FIN-005). */
    public function recompute(int $id): object
    {
        $total = (int) DB::table('receivable_lines')->where('receivable_id', $id)->sum('amount_iqd');
        $recorded = (int) DB::table('direct_payment_records')->where('receivable_id', $id)->sum('amount_iqd');
        $confirmed = (int) DB::table('payment_confirmations')->where('receivable_id', $id)->sum('confirmed_amount_iqd');
        $writtenOff = DB::table('receivable_lines')->where(['receivable_id' => $id, 'kind' => 'write_off'])->exists();
        $status = match (true) {
            $writtenOff => 'written_off',
            $total > 0 && $confirmed >= $total => 'paid',
            $total > 0 && $recorded >= $total => 'receipt_confirmation_pending',
            $recorded > 0 || $confirmed > 0 => 'partially_paid',
            default => 'payment_pending',
        };
        $row = DB::table('worker_receivables')->where('id', $id)->first();
        if ($status === 'paid' && $row->status !== 'paid') {
            $this->budgets->paid((int) $row->assignment_id, $id);   // approved → paid once the worker confirms receipt
        }
        $closed = in_array($status, ['paid', 'written_off'], true);
        DB::table('worker_receivables')->where('id', $id)->update([
            'total_iqd' => $total, 'recorded_paid_iqd' => $recorded, 'confirmed_paid_iqd' => $confirmed, 'status' => $status,
            'overdue' => ! $closed && ! $row->dispute_open && $row->overdue,   // only the daily sweep raises the flag (and notifies)
            'closed_at' => $closed ? ($row->closed_at ?? now()) : null, 'lock_version' => $row->lock_version + 1, 'updated_at' => now(),
        ]);

        return DB::table('worker_receivables')->where('id', $id)->first();
    }

    /** Due date from the payment term in the booking's terms snapshot (§5, REQ-FIN-002). */
    public function dueAt(array $terms, Carbon $anchor): Carbon
    {
        $local = $anchor->copy()->setTimezone(self::TZ);
        $endOfDay = fn (Carbon $d) => $d->copy()->setTime(23, 59, 0);
        $weekday = (int) $this->settings->get('finance.weekly_due_weekday');   // ISO-8601: 1 = Monday … 7 = Sunday
        $nextWeekday = function (Carbon $d) use ($weekday) {
            $d = $d->copy();
            while ($d->dayOfWeekIso !== $weekday) {
                $d->addDay();
            }

            return $d;
        };
        $due = match ($terms['payment_term'] ?? 'end_of_day') {
            'immediate' => $local->copy()->addHours((int) $this->settings->get('finance.immediate_due_hours')),
            'weekly' => $endOfDay($nextWeekday($local)),
            'biweekly' => $endOfDay($nextWeekday($local)->addDays(7)),
            'monthly' => $endOfDay(($local->day > $local->daysInMonth - 3 ? $local->copy()->addMonthNoOverflow() : $local->copy())->endOfMonth()),
            'custom_days' => $endOfDay($local->copy()->addDays((int) ($terms['payment_term_days'] ?? 0))),
            default => $endOfDay($local),
        };

        return $due->setTimezone('UTC');
    }

    /** OD-18 (recommended answer): anchor = min(approval, scheduled end + review window), so a slow approval never delays pay. */
    public function anchor(Carbon $approvedAt, Carbon $scheduledEnd, int $reviewHours): Carbon
    {
        $latest = $scheduledEnd->copy()->addHours($reviewHours);

        return $approvedAt->lessThan($latest) ? $approvedAt : $latest;
    }

    private function create(Assignment $a, int $slotId, int $orgId, array $terms, Carbon $anchor): int
    {
        DB::table('worker_receivables')->insertOrIgnore([
            'ulid' => (string) Str::ulid(), 'task_slot_id' => $slotId, 'assignment_id' => $a->id, 'organization_id' => $orgId,
            'worker_profile_id' => $a->worker_profile_id, 'currency' => 'IQD', 'payment_term' => $terms['payment_term'] ?? 'end_of_day',
            'due_at' => $this->dueAt($terms, $anchor), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return (int) DB::table('worker_receivables')->where('assignment_id', $a->id)->value('id');
    }

    private function line(int $rid, string $kind, int $amount, string $sourceType, int $sourceId, ?string $note = null): void
    {
        DB::table('receivable_lines')->insertOrIgnore([
            'receivable_id' => $rid, 'kind' => $kind, 'amount_iqd' => $amount, 'source_type' => $sourceType, 'source_id' => $sourceId,
            'note' => $note, 'created_at' => now(),
        ]);
    }

    private function commissionRecord(int $slotId, Assignment $a, int $orgId, string $kind, string $key, int $base, ?string $rate, int $amount, string $payer, string $period): void
    {
        if ($amount <= 0) {
            return;   // exempt or nothing to charge: no zero lines on invoices
        }
        DB::table('commission_records')->insertOrIgnore([
            'ulid' => (string) Str::ulid(), 'task_slot_id' => $slotId, 'assignment_id' => $a->id, 'organization_id' => $orgId, 'kind' => $kind,
            'source_key' => $key, 'base_iqd' => $base, 'rate_pct' => $rate, 'amount_iqd' => $amount, 'payer_model' => $payer,
            'earned_at' => now(), 'period' => $period, 'created_at' => now(),
        ]);
    }

    private function terms(Assignment $a): array
    {
        $json = DB::table('task_terms_snapshots')->where('assignment_id', $a->id)->value('terms');

        return $json ? json_decode($json, true) : ['pay_per_worker_iqd' => (int) DB::table('tasks')->where('id', $a->task_id)->value('pay_per_worker_iqd'), 'payment_term' => 'end_of_day'];
    }

    private function lock(int $id): object
    {
        return DB::table('worker_receivables')->where('id', $id)->lockForUpdate()->first() ?? throw DomainError::make('resource.not_found', 404);
    }

    private function iso($ts): ?string
    {
        return $ts ? Carbon::parse($ts, 'UTC')->toIso8601String() : null;
    }

    private function notifyWorker(object $r, string $type, array $data, ?string $dedup = null): void
    {
        $userId = (int) DB::table('worker_profiles')->where('id', $r->worker_profile_id)->value('user_id');
        $this->send($userId, $r, $type, $data, $dedup);
    }

    private function notifyRequester(object $r, string $type, array $data, ?string $dedup = null): void
    {
        $membership = DB::table('tasks as t')->join('task_slots as s', 's.task_id', '=', 't.id')->where('s.id', $r->task_slot_id)->value('t.created_by_membership_id');
        $userId = (int) DB::table('organization_memberships')->where('id', $membership)->value('user_id');
        $this->send($userId, $r, $type, $data, $dedup);
    }

    private function send(int $userId, object $r, string $type, array $data, ?string $dedup): void
    {
        if (! $userId) {
            return;
        }
        $data += ['receivable_id' => $r->ulid];
        $dedup ??= $type.':'.$r->ulid.':'.$r->lock_version;
        DB::afterCommit(fn () => $this->notifier->notify($userId, 'payments', $type, $data, $dedup));
    }
}
