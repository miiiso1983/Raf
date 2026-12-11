<?php

namespace App\Modules\Finance\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** JSON shapes for receivables and invoices. Money is whole IQD integers; times are ISO-8601 UTC. */
class FinancePresenter
{
    public function receivable(object $r, string $side, bool $detail = false): array
    {
        $task = DB::table('task_slots as s')->join('tasks as t', 't.id', '=', 's.task_id')->where('s.id', $r->task_slot_id)
            ->first(['t.ulid', 't.title', 't.starts_at', 't.ends_at', 't.branch_id', 's.slot_no']);
        $out = [
            'id' => $r->ulid, 'status' => $r->status, 'currency' => $r->currency,
            'total_iqd' => (int) $r->total_iqd, 'recorded_paid_iqd' => (int) $r->recorded_paid_iqd, 'confirmed_paid_iqd' => (int) $r->confirmed_paid_iqd,
            'outstanding_iqd' => max(0, (int) $r->total_iqd - (int) $r->confirmed_paid_iqd),
            'unrecorded_iqd' => max(0, (int) $r->total_iqd - max((int) $r->recorded_paid_iqd, (int) $r->confirmed_paid_iqd)),
            'payment_term' => $r->payment_term, 'due_at' => self::iso($r->due_at), 'overdue' => (bool) $r->overdue, 'dispute_open' => (bool) $r->dispute_open,
            'created_at' => self::iso($r->created_at), 'closed_at' => self::iso($r->closed_at),
            'task' => $task ? ['id' => $task->ulid, 'title' => $task->title, 'starts_at' => self::iso($task->starts_at), 'slot_no' => (int) $task->slot_no] : null,
            'assignment_id' => DB::table('assignments')->where('id', $r->assignment_id)->value('ulid'),
        ];
        if ($side === 'requester') {
            $w = DB::table('worker_profiles')->where('id', $r->worker_profile_id)->first(['first_name', 'family_name']);
            $out['worker'] = ['name' => trim(($w->first_name ?? '').' '.($w->family_name ?? ''))];
        } else {
            $o = DB::table('organizations')->where('id', $r->organization_id)->first(['legal_name', 'trade_name']);
            $out['organization'] = ['name' => self::orgName($o)];
        }
        if (! $detail) {
            return $out;
        }
        $records = DB::table('direct_payment_records')->where('receivable_id', $r->id)->orderBy('id')->get();
        $voided = $records->whereNotNull('voids_record_id')->pluck('voids_record_id')->all();
        $confirmations = DB::table('payment_confirmations')->where('receivable_id', $r->id)->orderBy('id')->get();
        $byRecord = $confirmations->whereNotNull('direct_payment_record_id')->keyBy('direct_payment_record_id');

        return $out + [
            'lines' => DB::table('receivable_lines')->where('receivable_id', $r->id)->orderBy('id')->get()
                ->map(fn ($l) => ['kind' => $l->kind, 'amount_iqd' => (int) $l->amount_iqd, 'note' => $l->note, 'created_at' => self::iso($l->created_at)])->all(),
            'payments' => $records->where('amount_iqd', '>', 0)->values()->map(fn ($p) => [
                'id' => $p->ulid, 'amount_iqd' => (int) $p->amount_iqd, 'method' => $p->method, 'paid_on' => Carbon::parse($p->paid_on)->toDateString(),
                'reference' => $p->reference, 'note' => $p->note, 'voided' => in_array((int) $p->id, array_map('intval', $voided), true), 'recorded_at' => self::iso($p->created_at),
                'confirmation' => ($c = $byRecord->get($p->id)) ? ['outcome' => $c->outcome, 'amount_iqd' => (int) $c->confirmed_amount_iqd, 'note' => $c->note, 'at' => self::iso($c->created_at)] : null,
            ])->all(),
            'voids' => $records->whereNotNull('voids_record_id')->values()->map(fn ($v) => [
                'payment_id' => $records->firstWhere('id', $v->voids_record_id)?->ulid, 'reason' => $v->note, 'at' => self::iso($v->created_at),
            ])->all(),
            'confirmations' => $confirmations->map(fn ($c) => [
                'outcome' => $c->outcome, 'amount_iqd' => (int) $c->confirmed_amount_iqd, 'note' => $c->note, 'at' => self::iso($c->created_at),
                'payment_id' => $c->direct_payment_record_id ? $records->firstWhere('id', $c->direct_payment_record_id)?->ulid : null,
            ])->all(),
            'disputes' => DB::table('disputes')->where('receivable_id', $r->id)->orderBy('id')->get()->map(fn ($d) => [
                'id' => $d->ulid, 'status' => $d->status, 'reason' => $d->reason, 'claim_amount_iqd' => $d->claim_amount_iqd !== null ? (int) $d->claim_amount_iqd : null,
                'decision' => $d->decision ? json_decode($d->decision, true) : null, 'opened_at' => self::iso($d->created_at), 'decided_at' => self::iso($d->decided_at),
            ])->all(),
        ];
    }

    public function invoice(object $i, bool $detail = false): array
    {
        $o = DB::table('organizations')->where('id', $i->organization_id)->first(['ulid', 'legal_name', 'trade_name']);
        $out = [
            'id' => $i->ulid, 'number' => $i->number, 'kind' => $i->kind, 'period' => $i->period, 'status' => $i->status,
            'issue_date' => Carbon::parse($i->issue_date)->toDateString(), 'due_date' => Carbon::parse($i->due_date)->toDateString(),
            'subtotal_iqd' => (int) $i->subtotal_iqd, 'tax_rate_pct' => $i->tax_rate_pct, 'tax_iqd' => (int) $i->tax_iqd, 'total_iqd' => (int) $i->total_iqd,
            'credited_iqd' => (int) $i->credited_iqd, 'paid_iqd' => (int) $i->paid_iqd,
            'open_iqd' => (int) $i->total_iqd - (int) $i->credited_iqd - (int) $i->paid_iqd,
            'organization' => ['id' => $o->ulid, 'name' => self::orgName($o), 'legal_name' => $o->legal_name],
        ];
        if (! $detail) {
            return $out;
        }

        return $out + [
            'issuer' => json_decode($i->issuer, true),
            'lines' => DB::table('invoice_lines')->where('invoice_id', $i->id)->orderBy('id')->get()->map(fn ($l) => [
                'description' => json_decode($l->description, true), 'quantity' => (int) $l->quantity, 'unit_iqd' => (int) $l->unit_iqd,
                'amount_iqd' => (int) $l->amount_iqd, 'task_id' => $l->task_ulid, 'earned_period' => $l->earned_period,
            ])->all(),
            'credit_notes' => DB::table('credit_notes')->where('invoice_id', $i->id)->orderBy('id')->get()
                ->map(fn ($c) => ['number' => $c->number, 'amount_iqd' => (int) $c->amount_iqd, 'reason' => $c->reason, 'issued_at' => self::iso($c->issued_at)])->all(),
            'collections' => DB::table('collection_allocations as a')->join('platform_collections as c', 'c.id', '=', 'a.collection_id')->where('a.invoice_id', $i->id)
                ->orderBy('a.id')->get(['c.ulid', 'c.method', 'c.received_on', 'c.reference', 'a.amount_iqd'])
                ->map(fn ($c) => ['id' => $c->ulid, 'method' => $c->method, 'received_on' => Carbon::parse($c->received_on)->toDateString(), 'reference' => $c->reference, 'amount_iqd' => (int) $c->amount_iqd])->all(),
        ];
    }

    public static function orgName(?object $o): ?string
    {
        if (! $o) {
            return null;
        }
        $trade = json_decode($o->trade_name ?? 'null', true);

        return (is_array($trade) ? ($trade[app()->getLocale()] ?? $trade['ar'] ?? null) : null) ?: $o->legal_name;
    }

    public static function iso($ts): ?string
    {
        return $ts ? Carbon::parse($ts, 'UTC')->toIso8601String() : null;
    }
}
