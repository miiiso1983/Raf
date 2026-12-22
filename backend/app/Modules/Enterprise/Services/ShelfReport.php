<?php

namespace App\Modules\Enterprise\Services;

use App\Modules\FieldOps\Services\Evidence;
use App\Modules\Settings\Services\Settings;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Shelf condition report (ADR-073): product availability, shelf prices against the reference price, and before/after photos
 * for each store. Reads `shelf_checks`, and only work the company approved (or that was auto-approved) counts.
 *
 * Every method takes the task query built by Reports::liveTasks(), so tenant, branch scope and filters are applied in one place.
 */
class ShelfReport
{
    /** The same place across tasks: directory store (merged duplicates follow the survivor), else branch, else the exact map point. */
    private const STORE_KEY = "COALESCE(CONCAT('r-', COALESCE(rm.ulid, rl.ulid)), CONCAT('b-', b.ulid), CONCAT('p-', MD5(ST_AsText(t.location))))";

    public const PRODUCT_LIMIT = 200;

    private ?int $productId = null;

    public function __construct(private Settings $settings, private Evidence $evidence) {}

    /** The same report for one product only. */
    public function forProduct(?int $productId): static
    {
        $copy = clone $this;
        $copy->productId = $productId;

        return $copy;
    }

    /** The four shelf KPIs, each a percentage or `unavailable` with the reason. */
    public function kpis(Builder $tasks, ?int $orgId): array
    {
        $r = $this->checks($tasks)->selectRaw($this->totals($orgId))->first();
        $or = fn (?float $v, string $why) => $v ?? ['unavailable' => $why];

        return [
            'product_availability' => $or(self::pct($r->on_shelf, $r->stock_checks), 'needs_shelf_checks'),
            'stock_out_rate' => $or(self::pct($r->stock_checks - $r->on_shelf, $r->stock_checks), 'needs_shelf_checks'),
            'planogram_compliance' => $or(self::pct($r->planogram_ok, $r->planogram_checks), 'needs_planogram_checks'),
            'price_compliance' => $or(self::pct($r->price_ok, $r->price_checks), $r->prices_read > 0 ? 'needs_reference_prices' : 'needs_shelf_checks'),
        ];
    }

    public function summary(Builder $tasks, int $orgId): array
    {
        $r = $this->checks($tasks)->selectRaw($this->totals($orgId).', COUNT(DISTINCT c.assignment_id) AS visits, COUNT(DISTINCT '.self::STORE_KEY.') AS stores')->first();

        return ['stores' => (int) $r->stores, 'visits' => (int) $r->visits] + $this->rates($r) + [
            'price_tolerance_pct' => (int) $this->settings->get('reports.price_tolerance_pct', $orgId),
            'awaiting_review' => $this->checks($tasks, 'under_review')->distinct()->count('c.assignment_id'),
        ];
    }

    /** One row per product, worst availability first. @return array{total:int, data:list<array>} */
    public function products(Builder $tasks, int $orgId): array
    {
        $q = $this->checks($tasks)->join('products as p', 'p.id', '=', 'c.product_id');
        $total = (clone $q)->distinct()->count('p.id');
        $rows = $q->groupBy('p.id', 'p.ulid', 'p.name', 'p.sku', 'p.reference_price_iqd')
            ->selectRaw('p.ulid, p.name, p.sku, p.reference_price_iqd, MIN(c.price_iqd) AS min_price, MAX(c.price_iqd) AS max_price, '.$this->totals($orgId))
            ->orderByRaw('SUM(c.on_shelf = 1) / NULLIF(COUNT(c.on_shelf), 0)')->orderBy('p.name')->limit(self::PRODUCT_LIMIT)->get();

        return ['total' => $total, 'data' => $rows->map(fn ($r) => [
            'id' => $r->ulid, 'name' => $r->name, 'sku' => $r->sku, 'reference_price_iqd' => $r->reference_price_iqd === null ? null : (int) $r->reference_price_iqd,
            'min_price_iqd' => $r->min_price === null ? null : (int) $r->min_price, 'max_price_iqd' => $r->max_price === null ? null : (int) $r->max_price,
        ] + $this->rates($r))->all()];
    }

    /** Stores with problems first; each carries its latest visit. */
    public function stores(Builder $tasks, int $orgId, int $page, int $perPage): array
    {
        $q = $this->checks($tasks);
        $total = (clone $q)->distinct()->count(DB::raw(self::STORE_KEY));
        $rows = $q->groupByRaw(self::STORE_KEY)
            ->selectRaw(self::STORE_KEY.' AS store_key, COUNT(DISTINCT c.assignment_id) AS visits, MAX(c.form_response_id) AS last_response, '.$this->totals($orgId))
            ->orderByRaw('SUM(c.on_shelf = 1) / NULLIF(COUNT(c.on_shelf), 0) IS NULL, SUM(c.on_shelf = 1) / NULLIF(COUNT(c.on_shelf), 0)')->orderByDesc('last_response')
            ->forPage($page, $perPage)->get();
        $last = $this->visits($tasks, $orgId, $rows->pluck('last_response')->all(), []);

        return [
            'data' => $rows->map(function ($r) use ($last) {
                $v = $last[$r->last_response];

                return ['key' => $r->store_key, 'visits' => (int) $r->visits] + $v['store'] + $this->rates($r) + ['last_visit' => array_diff_key($v, ['store' => 1])];
            })->all(),
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage],
        ];
    }

    /** One store's visits, newest first; null when the store has none in the filtered tasks. */
    public function store(Builder $tasks, int $orgId, string $key, int $page, int $perPage, ?array $photoBranches): ?array
    {
        $q = $this->checks($tasks)->whereRaw(self::STORE_KEY.' = ?', [$key]);
        $r = (clone $q)->selectRaw($this->totals($orgId).', COUNT(DISTINCT c.form_response_id) AS visits')->first();
        if ((int) $r->visits === 0) {
            return null;
        }
        $ids = $q->distinct()->orderByDesc('c.form_response_id')->forPage($page, $perPage)->pluck('c.form_response_id')->all();
        $visits = $this->visits($tasks, $orgId, $ids, $photoBranches);
        $latest = $this->visits($tasks, $orgId, [(clone $this->checks($tasks))->whereRaw(self::STORE_KEY.' = ?', [$key])->max('c.form_response_id')], []);

        return [
            'store' => ['key' => $key] + reset($latest)['store'],
            'summary' => ['visits' => (int) $r->visits] + $this->rates($r),
            'visits' => array_map(fn ($id) => array_diff_key($visits[$id], ['store' => 1]), $ids),
            'meta' => ['total' => (int) $r->visits, 'page' => $page, 'per_page' => $perPage],
        ];
    }

    /** Every check in the period for the spreadsheet export, streamed. */
    public function rows(Builder $tasks, int $orgId): \Generator
    {
        $tolerance = (int) $this->settings->get('reports.price_tolerance_pct', $orgId);
        $rows = $this->checks($tasks)->leftJoin('products as p', 'p.id', '=', 'c.product_id')->join('governorates as g', 'g.id', '=', 't.governorate_id')
            ->orderBy('c.checked_at')->orderBy('c.id')
            ->select(['c.*', 't.title', 't.address', 'p.name as product', 'p.sku', 'g.name as governorate', DB::raw('COALESCE(rm.name, rl.name, b.name) AS place')])->cursor();
        foreach ($rows as $r) {
            yield [
                'store' => self::name($r->place) ?? $r->address ?? $r->title, 'governorate' => self::name($r->governorate),
                'checked_at' => Carbon::parse($r->checked_at, 'UTC')->setTimezone('Asia/Baghdad')->format('Y-m-d H:i'), 'task' => $r->title, 'product' => $r->product, 'sku' => $r->sku,
            ] + $this->check($r, $tolerance);
        }
    }

    // ---------------------------------------------------------------------------------------------

    /** Checks of the current submission of each booking, joined to the place. */
    private function checks(Builder $tasks, string $reviewStatus = 'approved'): Builder
    {
        return (clone $tasks)
            ->join('shelf_checks as c', 'c.task_id', '=', 't.id')
            ->when($this->productId, fn ($q, $id) => $q->where('c.product_id', $id))
            ->join('form_responses as fr', fn ($j) => $j->on('fr.id', '=', 'c.form_response_id')->where('fr.status', 'submitted'))
            ->join('task_slots as ts', fn ($j) => $j->on('ts.current_assignment_id', '=', 'c.assignment_id')->where('ts.review_status', $reviewStatus))
            ->leftJoin('retail_locations as rl', 'rl.id', '=', 't.retail_location_id')
            ->leftJoin('retail_locations as rm', 'rm.id', '=', 'rl.merged_into_id')
            ->leftJoin('branches as b', 'b.id', '=', 't.branch_id');
    }

    private function totals(?int $orgId): string
    {
        $tolerance = (int) $this->settings->get('reports.price_tolerance_pct', $orgId);

        return "COUNT(c.on_shelf) AS stock_checks, COALESCE(SUM(c.on_shelf = 1), 0) AS on_shelf,
            COUNT(c.price_iqd) AS prices_read, COALESCE(SUM(c.price_iqd IS NOT NULL AND c.reference_price_iqd > 0), 0) AS price_checks,
            COALESCE(SUM(c.price_iqd IS NOT NULL AND c.reference_price_iqd > 0
                AND ABS(CAST(c.price_iqd AS SIGNED) - CAST(c.reference_price_iqd AS SIGNED)) * 100 <= c.reference_price_iqd * $tolerance), 0) AS price_ok,
            COUNT(c.planogram_match) AS planogram_checks, COALESCE(SUM(c.planogram_match = 1), 0) AS planogram_ok";
    }

    private function rates(object $r): array
    {
        return [
            'stock_checks' => (int) $r->stock_checks, 'out_of_stock' => (int) $r->stock_checks - (int) $r->on_shelf, 'availability' => self::pct($r->on_shelf, $r->stock_checks),
            'price_checks' => (int) $r->price_checks, 'price_mismatches' => (int) $r->price_checks - (int) $r->price_ok, 'price_compliance' => self::pct($r->price_ok, $r->price_checks),
        ];
    }

    /**
     * @param  list<int>  $responseIds
     * @param  ?array  $photoBranches  branches whose photos the viewer may open; null = all, [] = none
     * @return array<int, array> keyed by form response id
     */
    private function visits(Builder $tasks, int $orgId, array $responseIds, ?array $photoBranches): array
    {
        if (! $responseIds) {
            return [];
        }
        $tolerance = (int) $this->settings->get('reports.price_tolerance_pct', $orgId);
        $rows = $this->checks($tasks)->join('assignments as a', 'a.id', '=', 'c.assignment_id')->join('governorates as g', 'g.id', '=', 't.governorate_id')
            ->leftJoin('products as p', 'p.id', '=', 'c.product_id')->whereIn('c.form_response_id', $responseIds)->orderBy('p.name')->orderBy('c.id')
            ->get(['c.*', 'a.ulid as assignment', 't.ulid as task', 't.title', 't.address', 't.branch_id', 'g.name as governorate', 'p.ulid as product_ulid', 'p.name as product', 'p.sku',
                'rl.ulid as in_directory', DB::raw('COALESCE(rm.name, rl.name, b.name) AS place'), DB::raw('COALESCE(rm.address, rl.address, t.address) AS place_address')])
            ->groupBy('form_response_id');
        $open = $rows->filter(fn ($checks) => $photoBranches === null || in_array($checks[0]->branch_id, $photoBranches, true));
        $photos = DB::table('task_evidence')->whereIn('assignment_id', $open->map(fn ($checks) => $checks[0]->assignment_id)->all())->whereNull('superseded_by_id')
            ->whereIn('category', ['before', 'after'])->orderBy('id')->get(['assignment_id', 'ulid', 'category'])->groupBy('assignment_id');

        return $rows->map(function ($checks, $id) use ($photos, $open, $tolerance) {
            $v = $checks[0];
            $of = fn (string $category) => ($photos[$v->assignment_id] ?? collect())->where('category', $category)
                ->map(fn ($e) => ['id' => $e->ulid, 'url' => $this->evidence->signedUrl($e->ulid)])->values()->all();

            return [
                'store' => ['name' => self::name($v->place) ?? $v->address ?? $v->title, 'address' => $v->place_address, 'governorate' => self::name($v->governorate)],
                'assignment_id' => $v->assignment, 'task_id' => $v->task, 'task_title' => $v->title,
                'checked_at' => Carbon::parse($v->checked_at, 'UTC')->toIso8601String(),
                'checks' => $checks->map(fn ($c) => ['product' => $c->product_ulid ? ['id' => $c->product_ulid, 'name' => $c->product, 'sku' => $c->sku] : null] + $this->check($c, $tolerance))->values()->all(),
                'photos' => $open->has($id) ? ['before' => $of('before'), 'after' => $of('after')] : null,
            ];
        })->all();
    }

    private function check(object $c, int $tolerance): array
    {
        $price = $c->price_iqd === null ? null : (int) $c->price_iqd;
        $ref = $c->reference_price_iqd === null ? null : (int) $c->reference_price_iqd;

        return [
            'on_shelf' => $c->on_shelf === null ? null : (bool) $c->on_shelf, 'stock_level' => $c->stock_level, 'price_iqd' => $price, 'reference_price_iqd' => $ref,
            'price_status' => match (true) {
                $price === null => null,
                ! $ref => 'no_reference',
                abs($price - $ref) * 100 <= $ref * $tolerance => 'ok',
                default => $price > $ref ? 'high' : 'low',
            },
            'planogram_match' => $c->planogram_match === null ? null : (bool) $c->planogram_match,
        ];
    }

    private static function pct(int|string $part, int|string $whole): ?float
    {
        return (int) $whole > 0 ? round(100 * (int) $part / (int) $whole, 1) : null;
    }

    private static function name(?string $json): ?string
    {
        $n = $json ? json_decode($json, true) : null;

        return is_array($n) ? ($n[app()->getLocale()] ?? $n['ar'] ?? (reset($n) ?: null)) : $json;
    }
}
