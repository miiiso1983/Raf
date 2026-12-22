<?php

namespace App\Modules\FieldOps\Services;

use App\Modules\Marketplace\Models\Assignment;
use Illuminate\Support\Facades\DB;

/**
 * Turns submitted form answers into one row per product in `shelf_checks`, the source of the shelf condition report and
 * the availability / stock-out / price / planogram KPIs (REQ-RPT-001, REQ-PRD-001).
 *
 * Answers are recognised by field key, so platform templates and the copies organizations make of them both count. Rows are
 * written at submission with the reference price of that day and are never changed; a resubmission writes new rows, and
 * readers only use the response whose status is `submitted`.
 */
class ShelfChecks
{
    public const STOCK_LEVELS = ['full', 'partial', 'empty'];

    /** Products on the task right now, stored on the booking so its questions never change under the worker. */
    public static function snapshot(int $taskId): ?array
    {
        $rows = DB::table('task_products as tp')->join('products as p', 'p.id', '=', 'tp.product_id')->where('tp.task_id', $taskId)
            ->orderBy('p.name')->orderBy('p.id')->get(['p.id', 'p.name']);

        return $rows->map(fn ($p) => ['id' => (int) $p->id, 'name' => $p->name])->all() ?: null;
    }

    /** @return list<array{id:int, name:string}> */
    public function products(Assignment $a): array
    {
        return $a->form_products ?? [];
    }

    public function record(int $responseId, Assignment $a, int $orgId, array $answers): void
    {
        $products = array_column($this->products($a), 'id');
        // Answers without a product suffix describe the one product on the task, or the shelf as a whole.
        $checks = [];
        $whole = count($products) === 1 ? $products[0] : 0;
        foreach ([0, ...$products] as $id) {
            $get = fn (string $key) => $answers[$id ? FormSchema::productKey($key, $id) : $key] ?? null;
            $target = $id ?: $whole;
            $checks[$target] = array_filter($this->read($get), fn ($v) => $v !== null) + ($checks[$target] ?? []);
        }
        $checks = array_filter($checks);
        if (! $checks) {
            return;
        }
        $prices = DB::table('products')->whereIn('id', array_keys($checks))->pluck('reference_price_iqd', 'id');
        $at = DB::table('form_responses')->where('id', $responseId)->value('submitted_at');
        $rows = [];
        foreach ($checks as $id => $c) {
            $rows[] = [
                'form_response_id' => $responseId, 'assignment_id' => $a->id, 'task_id' => $a->task_id, 'organization_id' => $orgId, 'product_id' => $id ?: null,
                'on_shelf' => $c['on_shelf'] ?? null, 'stock_level' => $c['stock_level'] ?? null, 'price_iqd' => $c['price_iqd'] ?? null,
                'reference_price_iqd' => $prices[$id] ?? null, 'planogram_match' => $c['planogram_match'] ?? null, 'checked_at' => $at,
            ];
        }
        DB::table('shelf_checks')->insert($rows);
    }

    /** @return array{on_shelf:?bool, stock_level:?string, price_iqd:?int, planogram_match:?bool} */
    private function read(callable $get): array
    {
        $available = is_bool($get('product_available')) ? $get('product_available') : null;
        $level = in_array($get('stock_level'), self::STOCK_LEVELS, true) ? $get('stock_level') : null;

        return [
            'on_shelf' => match (true) {
                $available === false, $level === 'empty' => false,   // an empty shelf is out of stock even where the product is listed
                $available === true, $level !== null => true,
                default => null,
            },
            'stock_level' => $level,
            'price_iqd' => is_int($get('shelf_price')) && $get('shelf_price') > 0 ? $get('shelf_price') : null,
            'planogram_match' => is_bool($get('planogram_match')) ? $get('planogram_match') : null,
        ];
    }
}
