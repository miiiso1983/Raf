<?php

namespace App\Modules\Finance\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Models\CreditNote;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\PlatformCollection;
use App\Modules\Finance\Support\Money;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Platform revenue: monthly commission invoices (REQ-BIL-001), credit notes (REQ-BIL-002), collections and ageing (REQ-BIL-003)
 * (FINANCIAL_RULES §7–8).
 * Issued invoices are never edited; corrections are credit notes. Re-running a period never duplicates anything (REQ-BIL-008):
 * one regular invoice per organization and period (unique key), one invoice line per commission record (unique key).
 */
class Billing
{
    public const TZ = 'Asia/Baghdad';

    public function __construct(private readonly Settings $settings, private readonly AuditLogger $audit) {}

    /** @return array{period:string, invoices_created:int, lines_created:int, invoices:list<string>} */
    public function run(string $period, ?int $startedBy = null): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            throw DomainError::make('validation.failed', 422, [], ['errors' => ['period' => ['YYYY-MM']]]);
        }
        $periodEnd = Carbon::createFromFormat('Y-m-d', $period.'-01', self::TZ)->endOfMonth();
        if ($periodEnd->isFuture()) {
            throw DomainError::make('billing.period_open', 422, ['period' => $period]);
        }
        $orgs = DB::table('commission_records')->whereNull('invoice_line_id')->where('period', '<=', $period)->distinct()->pluck('organization_id');
        $created = [];
        $lines = 0;
        foreach ($orgs as $orgId) {
            try {
                $r = $this->invoiceOrg((int) $orgId, $period);
            } catch (UniqueConstraintViolationException) {
                $r = null;   // a parallel run issued it first
            }
            if ($r) {
                $created[] = $r['number'];
                $lines += $r['lines'];
            }
        }
        DB::table('billing_runs')->insert(['ulid' => (string) Str::ulid(), 'period' => $period, 'started_by' => $startedBy,
            'invoices_created' => count($created), 'lines_created' => $lines, 'created_at' => now()]);

        return ['period' => $period, 'invoices_created' => count($created), 'lines_created' => $lines, 'invoices' => $created];
    }

    /** Previous month in Baghdad time, for the scheduler (1st of the month, 02:00). */
    public static function previousPeriod(): string
    {
        return now()->setTimezone(self::TZ)->startOfMonth()->subMonth()->format('Y-m');
    }

    private function invoiceOrg(int $orgId, string $period): ?array
    {
        // The sequence row is created outside the transaction: INSERT IGNORE on an existing key takes a shared lock,
        // and two runs upgrading it to FOR UPDATE would deadlock (found by the parallel billing test).
        $seqName = 'INV-'.str_replace('-', '', $period);
        $this->ensureSequence($seqName);

        return DB::transaction(function () use ($orgId, $period, $seqName) {
            // Serialize invoice creation per period on the number sequence row: gap-free numbers, never two invoices for one period.
            $seq = DB::table('document_sequences')->where('name', $seqName)->lockForUpdate()->first();
            if (DB::table('invoices')->where(['organization_id' => $orgId, 'period' => $period, 'kind' => 'regular'])->exists()) {
                return null;   // already invoiced; later records go to the next period as prior-period lines
            }
            $records = DB::table('commission_records')->where('organization_id', $orgId)->whereNull('invoice_line_id')
                ->where('period', '<=', $period)->orderBy('earned_at')->lockForUpdate()->get();
            if ($records->isEmpty()) {
                return null;
            }
            $subtotal = (int) $records->sum('amount_iqd');
            $issue = now()->setTimezone(self::TZ);
            $taxRate = $this->settings->get('billing.tax_enabled') ? (string) $this->settings->get('billing.tax_rate_pct') : null;
            $tax = $taxRate !== null ? Money::percent($subtotal, $taxRate) : 0;   // REQ-BIL-010: disabled until counsel advises (OD-09)
            $number = sprintf('RG-INV-%s-%06d', str_replace('-', '', $period), $seq->last_value + 1);
            DB::table('document_sequences')->where('name', $seqName)->update(['last_value' => $seq->last_value + 1]);
            $id = DB::table('invoices')->insertGetId([
                'ulid' => (string) Str::ulid(), 'number' => $number, 'organization_id' => $orgId, 'kind' => 'regular', 'period' => $period,
                'sequence_in_period' => 1, 'issue_date' => $issue->toDateString(),
                'due_date' => $issue->copy()->addDays((int) $this->settings->get('billing.invoice_due_days'))->toDateString(),
                'subtotal_iqd' => $subtotal, 'tax_rate_pct' => $taxRate, 'tax_iqd' => $tax, 'total_iqd' => $subtotal + $tax,
                'status' => 'issued', 'issuer' => json_encode($this->settings->get('billing.legal_entity'), JSON_UNESCAPED_UNICODE),
                'issued_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($records as $c) {
                $task = DB::table('task_slots as s')->join('tasks as t', 't.id', '=', 's.task_id')->where('s.id', $c->task_slot_id)->first(['t.ulid', 't.title', 's.slot_no']);
                $lineId = DB::table('invoice_lines')->insertGetId([
                    'invoice_id' => $id, 'commission_record_id' => $c->id, 'quantity' => 1, 'unit_iqd' => $c->amount_iqd, 'amount_iqd' => $c->amount_iqd,
                    'description' => json_encode(['kind' => $c->kind, 'title' => $task?->title, 'slot' => $task?->slot_no, 'base_iqd' => (int) $c->base_iqd,
                        'rate_pct' => $c->rate_pct, 'prior_period' => $c->period !== $period ? $c->period : null], JSON_UNESCAPED_UNICODE),
                    'task_ulid' => $task?->ulid, 'earned_period' => $c->period, 'created_at' => now(),
                ]);
                DB::table('commission_records')->where('id', $c->id)->update(['invoice_line_id' => $lineId]);
            }
            $this->audit->record('invoice.issued', Invoice::find($id), null, ['number' => $number, 'total_iqd' => $subtotal + $tax, 'lines' => $records->count()]);

            return ['number' => $number, 'lines' => $records->count()];
        }, 3);
    }

    /** REQ-BIL-002: corrections never edit an issued invoice. */
    public function creditNote(Invoice $inv, int $amount, string $reason, int $by): array
    {
        $ym = now()->setTimezone(self::TZ)->format('Ym');
        $this->ensureSequence('CN-'.$ym);

        return DB::transaction(function () use ($inv, $amount, $reason, $by, $ym) {
            $row = DB::table('invoices')->where('id', $inv->id)->lockForUpdate()->first();
            $creditable = (int) $row->total_iqd - (int) $row->credited_iqd - (int) $row->paid_iqd;
            if ($amount <= 0 || $amount > $creditable) {
                throw DomainError::make('invoice.amount_exceeds_open', 422, ['open' => $creditable], ['open_iqd' => $creditable]);
            }
            $seq = DB::table('document_sequences')->where('name', 'CN-'.$ym)->lockForUpdate()->first();
            DB::table('document_sequences')->where('name', 'CN-'.$ym)->update(['last_value' => $seq->last_value + 1]);
            $number = sprintf('RG-CN-%s-%06d', $ym, $seq->last_value + 1);
            $id = DB::table('credit_notes')->insertGetId(['ulid' => (string) Str::ulid(), 'number' => $number, 'invoice_id' => $row->id,
                'organization_id' => $row->organization_id, 'amount_iqd' => $amount, 'reason' => $reason, 'issued_by' => $by, 'issued_at' => now()]);
            $this->recomputeInvoice($row->id);
            $this->audit->record('invoice.credit_note', CreditNote::find($id), ['credited_iqd' => (int) $row->credited_iqd], ['number' => $number, 'amount_iqd' => $amount, 'reason' => $reason]);

            return ['number' => $number, 'invoice' => DB::table('invoices')->where('id', $row->id)->first()];
        });
    }

    /**
     * REQ-BIL-003: a collection (money the organization paid to RafGo) is allocated oldest invoice first,
     * or to the invoices named. Any remainder stays on account.
     *
     * @param  list<array{invoice:string, amount_iqd:int}>|null  $allocations
     */
    public function recordCollection(int $orgId, array $data, ?array $allocations, string $key, int $by): array
    {
        return DB::transaction(function () use ($orgId, $data, $allocations, $key, $by) {
            if ($dup = DB::table('platform_collections')->where('idempotency_key', $key)->first()) {
                return $this->collectionView($dup->id);
            }
            $open = DB::table('invoices')->where('organization_id', $orgId)->whereIn('status', ['issued', 'partially_paid'])
                ->orderBy('due_date')->orderBy('id')->lockForUpdate()->get()->keyBy('ulid');
            $plan = [];
            $left = (int) $data['amount_iqd'];
            if ($allocations) {
                foreach ($allocations as $al) {
                    $inv = $open[$al['invoice']] ?? throw DomainError::make('resource.not_found', 404);
                    $due = (int) $inv->total_iqd - (int) $inv->credited_iqd - (int) $inv->paid_iqd;
                    if ($al['amount_iqd'] <= 0 || $al['amount_iqd'] > $due || $al['amount_iqd'] > $left) {
                        throw DomainError::make('invoice.amount_exceeds_open', 422, ['open' => min($due, $left)]);
                    }
                    $plan[$inv->id] = $al['amount_iqd'];
                    $left -= $al['amount_iqd'];
                }
            } else {
                foreach ($open as $inv) {
                    if ($left <= 0) {
                        break;
                    }
                    $take = min($left, (int) $inv->total_iqd - (int) $inv->credited_iqd - (int) $inv->paid_iqd);
                    if ($take > 0) {
                        $plan[$inv->id] = $take;
                        $left -= $take;
                    }
                }
            }
            $id = DB::table('platform_collections')->insertGetId([
                'ulid' => (string) Str::ulid(), 'organization_id' => $orgId, 'amount_iqd' => $data['amount_iqd'], 'method' => $data['method'],
                'received_on' => $data['received_on'], 'reference' => $data['reference'] ?? null, 'recorded_by' => $by, 'idempotency_key' => $key, 'created_at' => now(),
            ]);
            foreach ($plan as $invoiceId => $amount) {
                DB::table('collection_allocations')->insert(['collection_id' => $id, 'invoice_id' => $invoiceId, 'amount_iqd' => $amount, 'created_at' => now()]);
                $this->recomputeInvoice($invoiceId);
            }
            $this->audit->record('collection.recorded', PlatformCollection::find($id), null, ['amount_iqd' => (int) $data['amount_iqd'], 'allocated' => $plan, 'unallocated_iqd' => $left]);

            return $this->collectionView($id);
        });
    }

    public function recomputeInvoice(int $id): void
    {
        $inv = DB::table('invoices')->where('id', $id)->first();
        $paid = (int) DB::table('collection_allocations')->where('invoice_id', $id)->sum('amount_iqd');
        $credited = (int) DB::table('credit_notes')->where('invoice_id', $id)->sum('amount_iqd');
        $open = (int) $inv->total_iqd - $paid - $credited;
        $status = match (true) {
            $open <= 0 && $paid === 0 => 'void',
            $open <= 0 => 'paid',
            $paid > 0 => 'partially_paid',
            default => 'issued',
        };
        DB::table('invoices')->where('id', $id)->update(['paid_iqd' => $paid, 'credited_iqd' => $credited, 'status' => $status, 'updated_at' => now()]);
    }

    /** Ageing by days past due (§8): not yet due, 0–30, 31–60, 61–90, 90+. */
    public function aging(?int $orgId = null): array
    {
        $today = now()->setTimezone(self::TZ)->startOfDay();
        $q = DB::table('invoices as i')->join('organizations as o', 'o.id', '=', 'i.organization_id')->whereIn('i.status', ['issued', 'partially_paid']);
        if ($orgId) {
            $q->where('i.organization_id', $orgId);
        }
        $rows = [];
        foreach ($q->get(['i.*', 'o.ulid as org_ulid', 'o.legal_name as org_name']) as $inv) {
            $open = (int) $inv->total_iqd - (int) $inv->credited_iqd - (int) $inv->paid_iqd;
            $late = (int) Carbon::parse($inv->due_date, self::TZ)->diffInDays($today, false);
            $bucket = match (true) {
                $late <= 0 => 'current', $late <= 30 => 'd0_30', $late <= 60 => 'd31_60', $late <= 90 => 'd61_90', default => 'd90_plus',
            };
            $rows[$inv->org_ulid] ??= ['organization' => ['id' => $inv->org_ulid, 'name' => $inv->org_name], 'current' => 0, 'd0_30' => 0, 'd31_60' => 0, 'd61_90' => 0, 'd90_plus' => 0, 'total' => 0];
            $rows[$inv->org_ulid][$bucket] += $open;
            $rows[$inv->org_ulid]['total'] += $open;
        }
        $totals = ['current' => 0, 'd0_30' => 0, 'd31_60' => 0, 'd61_90' => 0, 'd90_plus' => 0, 'total' => 0];
        foreach ($rows as $r) {
            foreach ($totals as $k => $_) {
                $totals[$k] += $r[$k];
            }
        }

        return ['data' => array_values($rows), 'totals' => $totals];
    }

    /** Customer statement: invoices (+), credit notes (−), collections (−), with opening and closing balance. */
    public function statement(int $orgId, string $from, string $to): array
    {
        $entries = collect()
            ->concat(DB::table('invoices')->where('organization_id', $orgId)->get()->map(fn ($i) => ['date' => $i->issue_date, 'type' => 'invoice', 'number' => $i->number, 'amount_iqd' => (int) $i->total_iqd]))
            ->concat(DB::table('credit_notes')->where('organization_id', $orgId)->get()->map(fn ($c) => ['date' => Carbon::parse($c->issued_at, 'UTC')->setTimezone(self::TZ)->toDateString(), 'type' => 'credit_note', 'number' => $c->number, 'amount_iqd' => -(int) $c->amount_iqd]))
            ->concat(DB::table('platform_collections')->where('organization_id', $orgId)->get()->map(fn ($c) => ['date' => Carbon::parse($c->received_on)->toDateString(), 'type' => 'collection', 'number' => $c->reference ?? $c->ulid, 'amount_iqd' => -(int) $c->amount_iqd]))
            ->sortBy([['date', 'asc'], ['type', 'desc']])->values();
        $opening = (int) $entries->filter(fn ($e) => $e['date'] < $from)->sum('amount_iqd');
        $balance = $opening;
        $lines = $entries->filter(fn ($e) => $e['date'] >= $from && $e['date'] <= $to)->map(function ($e) use (&$balance) {
            $balance += $e['amount_iqd'];

            return $e + ['balance_iqd' => $balance];
        })->values()->all();

        return ['from' => $from, 'to' => $to, 'opening_balance_iqd' => $opening, 'entries' => $lines, 'closing_balance_iqd' => $balance];
    }

    private function ensureSequence(string $name): void
    {
        if (! DB::table('document_sequences')->where('name', $name)->exists()) {
            DB::table('document_sequences')->insertOrIgnore(['name' => $name, 'last_value' => 0]);
        }
    }

    private function collectionView(int $id): array
    {
        $c = DB::table('platform_collections')->where('id', $id)->first();
        $alloc = DB::table('collection_allocations as a')->join('invoices as i', 'i.id', '=', 'a.invoice_id')->where('a.collection_id', $id)->get(['i.number', 'i.ulid', 'a.amount_iqd']);

        return ['id' => $c->ulid, 'amount_iqd' => (int) $c->amount_iqd, 'method' => $c->method, 'received_on' => Carbon::parse($c->received_on)->toDateString(),
            'reference' => $c->reference, 'allocations' => $alloc->map(fn ($a) => ['invoice' => $a->ulid, 'number' => $a->number, 'amount_iqd' => (int) $a->amount_iqd])->all(),
            'unallocated_iqd' => (int) $c->amount_iqd - (int) $alloc->sum('amount_iqd')];
    }
}
