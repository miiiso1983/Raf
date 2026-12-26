<?php

namespace App\Modules\Finance\Services;

use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\Memo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * How a company has paid its workers so far, shown to workers before they book (REQ-RAT-004, ADR-072).
 * Facts only, from the receivables ledger over a rolling window:
 *  - counted: receivables the worker confirmed as fully paid, unpaid ones past their due date, and written-off ones;
 *  - not counted: not due yet, under an open dispute, or recorded by the company and still waiting for the worker's answer;
 *  - a payment is dated by the server time of the company's record (never the typed `paid_on`, which could be backdated), or by the
 *    worker's confirmation when there is no record, so a worker who confirms late does not make the company look slow.
 * Below the minimum sample only the count is returned: one or two payments say little about a company.
 */
class PaymentTrack
{
    private const CACHE_MINUTES = 60;

    public function __construct(private readonly Settings $settings) {}

    /** @return array{sample: int, on_time_pct: int|null, typical_days: int|null} */
    public function forOrganization(int $orgId): array
    {
        return Memo::get()->remember("org.payment_track.$orgId", fn () => $this->load([$orgId])[$orgId]);
    }

    /** Loads many companies with one query, before a list calls forOrganization() per row. */
    public function preload(array $orgIds): void
    {
        foreach ($orgIds ? $this->load($orgIds) : [] as $id => $track) {
            Memo::get()->put("org.payment_track.$id", $track);
        }
    }

    private function load(array $orgIds): array
    {
        $out = [];
        foreach (array_unique($orgIds) as $id) {
            $out[$id] = Cache::get("org.payment_track.$id");
        }
        $missing = array_keys(array_filter($out, fn ($v) => $v === null));
        foreach ($missing ? $this->compute($missing) : [] as $id => $track) {
            Cache::put("org.payment_track.$id", $track, now()->addMinutes(self::CACHE_MINUTES));
            $out[$id] = $track;
        }

        return $out;
    }

    /** @param list<int> $orgIds */
    private function compute(array $orgIds): array
    {
        $now = now();
        $settled = DB::table('payment_confirmations as c')->leftJoin('direct_payment_records as p', 'p.id', '=', 'c.direct_payment_record_id')
            ->whereColumn('c.receivable_id', 'r.id')->where('c.confirmed_amount_iqd', '>', 0)->selectRaw('MAX(COALESCE(p.created_at, c.created_at))');
        $unanswered = DB::table('direct_payment_records as p')->whereColumn('p.receivable_id', 'r.id')->where('p.amount_iqd', '>', 0)
            ->whereNotExists(fn ($q) => $q->from('direct_payment_records as v')->whereColumn('v.voids_record_id', 'p.id'))
            ->whereNotExists(fn ($q) => $q->from('payment_confirmations as c')->whereColumn('c.direct_payment_record_id', 'p.id'))
            ->selectRaw('COUNT(*)');
        $rows = DB::table('worker_receivables as r')->whereIn('r.organization_id', $orgIds)->where('r.dispute_open', false)
            ->where('r.created_at', '>=', $now->copy()->subDays((int) $this->settings->get('trust.payment_window_days')))
            ->where(fn ($q) => $q->whereIn('r.status', ['paid', 'written_off'])->orWhere('r.due_at', '<', $now))
            ->select(['r.organization_id', 'r.status', 'r.created_at', 'r.due_at'])->selectSub($settled, 'settled_at')->selectSub($unanswered, 'unanswered')
            ->get()->groupBy('organization_id');

        $min = max(1, (int) $this->settings->get('trust.payment_min_sample'));
        $out = [];
        foreach ($orgIds as $id) {
            $days = [];
            $onTime = 0;
            foreach ($rows[$id] ?? [] as $r) {
                $paid = $r->status === 'paid';
                if (! $paid && $r->status !== 'written_off' && $r->unanswered > 0) {
                    continue;
                }
                $end = $paid ? Carbon::parse($r->settled_at, 'UTC') : $now;
                $onTime += $paid && $end->lessThanOrEqualTo(Carbon::parse($r->due_at, 'UTC')) ? 1 : 0;
                $days[] = [$this->days(Carbon::parse($r->created_at, 'UTC'), $end), $paid];
            }
            $n = count($days);
            // Median, with unpaid work at its age so far: when the middle one is unpaid there is no honest "usually pays within" to show.
            sort($days);
            $middle = $days[intdiv($n, 2)] ?? null;
            $out[$id] = [
                'sample' => $n,
                'on_time_pct' => $n >= $min ? intdiv($onTime * 100, $n) : null,
                'typical_days' => $n >= $min && $middle[1] ? $middle[0] : null,
            ];
        }

        return $out;
    }

    /** Baghdad calendar days from approval to payment: 0 = same day. */
    private function days(Carbon $from, Carbon $to): int
    {
        $day = fn (Carbon $c) => $c->copy()->setTimezone(Receivables::TZ)->startOfDay();

        return max(0, (int) round($day($from)->diffInDays($day($to))));
    }
}
