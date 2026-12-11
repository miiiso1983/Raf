<?php

namespace App\Modules\Enterprise\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * KPIs (REQ-RPT-001, MDP §37) from real data only.
 *
 * Additive counts and sums come from `kpi_daily`, a summary table rebuilt by `rafgo:reports:refresh` (REQ-RPT-002):
 * one row per day × organization × governorate × branch × campaign × brand × service type, keyed on the task's local
 * start date. Distinct counts (active workers, repeat bookings, coverage) cannot be summed across days, so they are
 * read with one indexed query each. KPIs that need data RafGo does not collect yet (marketing spend, cost data, shelf
 * audit answers) are returned as `unavailable` with the reason instead of a made-up number.
 */
class Reports
{
    public const TZ_OFFSET_HOURS = 3;   // Asia/Baghdad, no daylight saving

    public const UNAVAILABLE = [
        'customer_acquisition_cost' => 'needs_marketing_spend',
        'contribution_margin' => 'needs_cost_data',
        'product_availability' => 'needs_shelf_audit_forms',
        'stock_out_rate' => 'needs_shelf_audit_forms',
        'planogram_compliance' => 'needs_shelf_audit_forms',
        'price_compliance' => 'needs_shelf_audit_forms',
    ];

    /** Rebuilds the summary rows for task start dates in [from, to] (local dates). Idempotent. */
    public function refresh(string $from, string $to): int
    {
        $h = self::TZ_OFFSET_HOURS;
        $startUtc = Carbon::parse($from.' 00:00:00', 'Asia/Baghdad')->utc();
        $endUtc = Carbon::parse($to.' 23:59:59', 'Asia/Baghdad')->utc();

        return DB::transaction(function () use ($from, $to, $h, $startUtc, $endUtc) {
            DB::table('kpi_daily')->whereBetween('day', [$from, $to])->delete();
            $sql = "
                INSERT INTO kpi_daily (day, organization_id, governorate_id, branch_id, campaign_id, brand_id, service_type_id,
                    slots_posted, slots_filled, fill_minutes_sum, slots_completed, slots_no_show, slots_cancelled, gmv_iqd, commission_iqd, disputes, refreshed_at)
                SELECT DATE(DATE_ADD(t.starts_at, INTERVAL $h HOUR)), t.organization_id, t.governorate_id, COALESCE(t.branch_id, 0), COALESCE(t.campaign_id, 0),
                    COALESCE(t.brand_id, 0), t.service_type_id,
                    COUNT(*),
                    SUM(fb.first_booked IS NOT NULL),
                    SUM(IF(fb.first_booked IS NOT NULL, GREATEST(TIMESTAMPDIFF(MINUTE, t.published_at, fb.first_booked), 0), 0)),
                    SUM(s.review_status = 'approved'),
                    SUM(COALESCE(fb.no_show, 0) > 0),
                    SUM(COALESCE(fb.cancelled, 0)),
                    COALESCE(SUM(r.gmv), 0),
                    COALESCE(SUM(c.commission), 0),
                    COALESCE(SUM(d.disputes), 0),
                    NOW()
                FROM task_slots s
                JOIN tasks t ON t.id = s.task_id
                LEFT JOIN (SELECT task_slot_id, MIN(booked_at) AS first_booked,
                                  SUM(status = 'no_show') AS no_show, SUM(status LIKE 'cancelled_by_%') AS cancelled
                           FROM assignments GROUP BY task_slot_id) fb ON fb.task_slot_id = s.id
                LEFT JOIN (SELECT task_slot_id, SUM(total_iqd) AS gmv FROM worker_receivables GROUP BY task_slot_id) r ON r.task_slot_id = s.id
                LEFT JOIN (SELECT task_slot_id, SUM(amount_iqd) AS commission FROM commission_records GROUP BY task_slot_id) c ON c.task_slot_id = s.id
                LEFT JOIN (SELECT COALESCE(d.task_slot_id, wr.task_slot_id) AS task_slot_id, COUNT(*) AS disputes
                           FROM disputes d LEFT JOIN worker_receivables wr ON wr.id = d.receivable_id GROUP BY COALESCE(d.task_slot_id, wr.task_slot_id)) d ON d.task_slot_id = s.id
                WHERE t.starts_at BETWEEN ? AND ? AND t.published_at IS NOT NULL
                GROUP BY 1, 2, 3, 4, 5, 6, 7";
            DB::insert($sql, [$startUtc, $endUtc]);

            return DB::table('kpi_daily')->whereBetween('day', [$from, $to])->count();
        });
    }

    /**
     * @param  array{from:string, to:string, organization_id?:?int, governorate_id?:?int, region_id?:?int, branch_ids?:?array, campaign_id?:?int, brand_id?:?int, service_type_id?:?int}  $f
     */
    public function kpis(array $f, bool $platform = false): array
    {
        $s = $this->summary($f)->selectRaw('COALESCE(SUM(slots_posted),0) posted, COALESCE(SUM(slots_filled),0) filled, COALESCE(SUM(fill_minutes_sum),0) fill_min,
            COALESCE(SUM(slots_completed),0) completed, COALESCE(SUM(slots_no_show),0) no_show, COALESCE(SUM(slots_cancelled),0) cancelled,
            COALESCE(SUM(gmv_iqd),0) gmv, COALESCE(SUM(commission_iqd),0) commission, COALESCE(SUM(disputes),0) disputes')->first();
        $posted = (int) $s->posted;
        $filled = (int) $s->filled;
        $pct = fn (int $a, int $b) => $b > 0 ? round(100 * $a / $b, 1) : null;

        $assign = $this->liveAssignments($f);
        $bookedWorkers = (clone $assign)->distinct()->count('a.worker_profile_id');
        $repeat = DB::query()->fromSub((clone $assign)->groupBy('a.worker_profile_id', 't.organization_id')->havingRaw('COUNT(*) > 1')
            ->select('a.worker_profile_id'), 'x')->distinct()->count('worker_profile_id');
        $active = (clone $assign)->whereIn('a.status', ['active', 'completed'])->distinct()->count('a.worker_profile_id');
        $tasks = $this->liveTasks($f);

        $k = [
            'fill_rate' => $pct($filled, $posted),
            'time_to_fill_minutes' => $filled > 0 ? (int) round((int) $s->fill_min / $filled) : null,
            'completion_rate' => $pct((int) $s->completed, $filled),
            'no_show_rate' => $pct((int) $s->no_show, $filled),
            'cancellation_rate' => $pct((int) $s->cancelled, $filled),
            'repeat_booking_rate' => $pct($repeat, $bookedWorkers),
            'active_workers' => $active,
            'gross_merchandise_value_iqd' => (int) $s->gmv,
            'worker_earnings_iqd' => $this->paidWages($f),
            'dispute_rate' => $pct((int) $s->disputes, (int) $s->completed),
            'slots_posted' => $posted, 'slots_filled' => $filled, 'slots_completed' => (int) $s->completed,
            'geographic_coverage' => ['governorates' => (clone $tasks)->distinct()->count('t.governorate_id'),
                'retail_locations' => (clone $tasks)->whereNotNull('t.retail_location_id')->distinct()->count('t.retail_location_id')],
            'commission_iqd' => (int) $s->commission,
        ];
        $k += $this->billingKpis($f);
        if ($platform) {
            $k['platform_revenue_iqd'] = (int) $s->commission;
            $k['active_companies'] = (clone $tasks)->distinct()->count('t.organization_id');
            $k['active_retailers'] = (clone $tasks)->join('organizations as o', 'o.id', '=', 't.organization_id')->whereIn('o.type', ['retailer', 'retail_chain'])->distinct()->count('t.organization_id');
            $k['customer_retention_rate'] = $this->retention($f);
        }
        foreach (self::UNAVAILABLE as $key => $reason) {
            $k[$key] = ['unavailable' => $reason];
        }

        return $k;
    }

    /** Daily series for charts. */
    public function series(array $f): array
    {
        return $this->summary($f)->groupBy('day')->orderBy('day')
            ->selectRaw('day, SUM(slots_posted) posted, SUM(slots_filled) filled, SUM(slots_completed) completed, SUM(slots_no_show) no_show, SUM(gmv_iqd) gmv, SUM(commission_iqd) commission')
            ->get()->map(fn ($r) => ['day' => Carbon::parse($r->day)->toDateString(), 'posted' => (int) $r->posted, 'filled' => (int) $r->filled,
                'completed' => (int) $r->completed, 'no_show' => (int) $r->no_show, 'gmv_iqd' => (int) $r->gmv, 'commission_iqd' => (int) $r->commission])->all();
    }

    /** Breakdown by one dimension (governorate, branch, campaign, brand, service_type, organization). */
    public function breakdown(array $f, string $by): array
    {
        $col = ['governorate' => 'governorate_id', 'branch' => 'branch_id', 'campaign' => 'campaign_id', 'brand' => 'brand_id', 'service_type' => 'service_type_id', 'organization' => 'organization_id'][$by] ?? 'governorate_id';
        $rows = $this->summary($f)->groupBy($col)->selectRaw("$col AS dim, SUM(slots_posted) posted, SUM(slots_filled) filled, SUM(slots_completed) completed, SUM(slots_no_show) no_show, SUM(gmv_iqd) gmv")
            ->orderByDesc('posted')->limit(50)->get();
        $label = fn ($id) => match ($col) {
            'governorate_id' => $this->name(DB::table('governorates')->where('id', $id)->value('name')),
            'branch_id' => $id ? $this->name(DB::table('branches')->where('id', $id)->value('name')) : null,
            'campaign_id' => $id ? DB::table('campaigns')->where('id', $id)->value('name') : null,
            'brand_id' => $id ? DB::table('brands')->where('id', $id)->value('name') : null,
            'service_type_id' => $this->name(DB::table('service_types')->where('id', $id)->value('name')),
            'organization_id' => $this->name(DB::table('organizations')->where('id', $id)->value('trade_name')),
        };

        return $rows->map(fn ($r) => ['label' => $label((int) $r->dim), 'posted' => (int) $r->posted, 'filled' => (int) $r->filled,
            'completed' => (int) $r->completed, 'no_show' => (int) $r->no_show, 'gmv_iqd' => (int) $r->gmv,
            'fill_rate' => $r->posted > 0 ? round(100 * $r->filled / $r->posted, 1) : null])->all();
    }

    public function lastRefreshedAt(): ?string
    {
        $t = DB::table('kpi_daily')->max('refreshed_at');

        return $t ? Carbon::parse($t)->toIso8601String() : null;
    }

    // ---------------------------------------------------------------------------------------------

    private function summary(array $f)
    {
        $q = DB::table('kpi_daily')->whereBetween('day', [$f['from'], $f['to']]);
        foreach (['organization_id', 'governorate_id', 'campaign_id', 'brand_id', 'service_type_id'] as $k) {
            if (! empty($f[$k])) {
                $q->where($k, $f[$k]);
            }
        }
        if (($branches = $this->branchFilter($f)) !== null) {
            $q->whereIn('branch_id', $branches);
        }

        return $q;
    }

    /** Tasks in range with the same filters, for distinct counts. */
    private function liveTasks(array $f)
    {
        [$a, $b] = $this->utcRange($f);
        $q = DB::table('tasks as t')->whereBetween('t.starts_at', [$a, $b])->whereNotNull('t.published_at');
        foreach (['organization_id', 'governorate_id', 'campaign_id', 'brand_id', 'service_type_id'] as $k) {
            if (! empty($f[$k])) {
                $q->where("t.$k", $f[$k]);
            }
        }
        if (($branches = $this->branchFilter($f)) !== null) {
            $q->whereIn(DB::raw('COALESCE(t.branch_id, 0)'), $branches);
        }

        return $q;
    }

    private function liveAssignments(array $f)
    {
        return $this->liveTasks($f)->join('assignments as a', 'a.task_id', '=', 't.id');
    }

    private function paidWages(array $f): int
    {
        return (int) $this->liveAssignments($f)->join('worker_receivables as r', 'r.assignment_id', '=', 'a.id')->sum('r.confirmed_paid_iqd');
    }

    /** Collection rate and outstanding commission for invoices issued in the period (organization filter only). */
    private function billingKpis(array $f): array
    {
        $q = DB::table('invoices')->where('status', '!=', 'void')->whereBetween('issued_at', $this->utcRange($f));
        if (! empty($f['organization_id'])) {
            $q->where('organization_id', $f['organization_id']);
        }
        $r = $q->selectRaw('COALESCE(SUM(total_iqd - credited_iqd),0) billed, COALESCE(SUM(paid_iqd),0) paid')->first();
        $open = DB::table('invoices')->whereIn('status', ['issued', 'partially_paid']);
        $unbilled = DB::table('commission_records')->whereNull('invoice_line_id');
        if (! empty($f['organization_id'])) {
            $open->where('organization_id', $f['organization_id']);
            $unbilled->where('organization_id', $f['organization_id']);
        }

        return [
            'collection_rate' => (int) $r->billed > 0 ? round(100 * (int) $r->paid / (int) $r->billed, 1) : null,
            'outstanding_commission_iqd' => (int) $open->sum(DB::raw('total_iqd - credited_iqd - paid_iqd')) + (int) $unbilled->sum('amount_iqd'),
        ];
    }

    /** Share of organizations active in the previous equal-length period that are active again in this one. */
    private function retention(array $f): ?float
    {
        $days = Carbon::parse($f['from'])->diffInDays(Carbon::parse($f['to'])) + 1;
        $prev = ['from' => Carbon::parse($f['from'])->subDays($days)->toDateString(), 'to' => Carbon::parse($f['from'])->subDay()->toDateString()] + $f;
        $before = $this->liveTasks($prev)->distinct()->pluck('t.organization_id')->all();
        if (! $before) {
            return null;
        }
        $now = $this->liveTasks($f)->whereIn('t.organization_id', $before)->distinct()->count('t.organization_id');

        return round(100 * $now / count($before), 1);
    }

    private function branchFilter(array $f): ?array
    {
        $ids = $f['branch_ids'] ?? null;
        if (! empty($f['region_id'])) {
            $inRegion = DB::table('branches')->where('region_id', $f['region_id'])->pluck('id')->all();
            $ids = $ids === null ? $inRegion : array_values(array_intersect($ids, $inRegion));
        }

        return $ids === null ? null : ($ids ?: [-1]);
    }

    private function utcRange(array $f): array
    {
        return [Carbon::parse($f['from'].' 00:00:00', 'Asia/Baghdad')->utc(), Carbon::parse($f['to'].' 23:59:59', 'Asia/Baghdad')->utc()];
    }

    private function name(?string $json): ?string
    {
        $n = $json ? json_decode($json, true) : null;

        return is_array($n) ? ($n[app()->getLocale()] ?? $n['ar'] ?? reset($n)) : $json;
    }
}
