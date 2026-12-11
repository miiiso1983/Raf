<?php

namespace App\Modules\Finance\Services;

use App\Modules\Finance\Support\Money;
use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Marketplace\Models\Task;
use App\Modules\Settings\Services\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Commission rule resolution and snapshot (FINANCIAL_RULES §6, REQ-COM-001…005).
 * Precedence: exemption → promotional → organization → retailer → service → volume tier → platform default.
 * Within the winning class the lowest commission wins (customer-favourable, proposed).
 * The result is frozen per booking; later rule changes never touch existing bookings (AT-35).
 */
class CommissionEngine
{
    public const PRECEDENCE = ['exemption', 'promotional', 'organization', 'retailer', 'service', 'volume_tier'];

    public function __construct(private readonly Settings $settings) {}

    /** @return array{rule_ulid:?string, rule_type:string, rate_pct:?string, fixed_iqd:?int, computed_iqd:int, rounding:string} */
    public function quote(Task $task, int $base, ?Carbon $at = null): array
    {
        $at ??= now();
        $rounding = (string) $this->settings->get('commission.rounding');
        $unit = Money::unit($rounding);
        $rules = DB::table('commission_rules')->where('status', 'active')->where('valid_from', '<=', $at)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>', $at))->get();

        foreach (self::PRECEDENCE as $type) {
            $candidates = $rules->where('rule_type', $type)->filter(fn ($r) => $this->matches($r, $task));
            if ($candidates->isEmpty()) {
                continue;
            }
            $volume = $type === 'volume_tier' ? $this->trailingVolume($task->organization_id, $at) : 0;
            $best = $candidates->map(fn ($r) => $this->compute($r, $base, $unit, $volume) + ['rule_ulid' => $r->ulid, 'rule_type' => $type])
                ->filter(fn ($q) => $q['computed_iqd'] !== null)->sortBy('computed_iqd')->first();
            if ($best) {
                return $best + ['rounding' => $rounding];
            }
        }
        $rate = Money::rate((string) $this->settings->get('commission.default_rate_pct', $task->organization_id));

        return ['rule_ulid' => null, 'rule_type' => 'default', 'rate_pct' => $rate, 'fixed_iqd' => null,
            'computed_iqd' => Money::percent($base, $rate, $unit), 'rounding' => $rounding];
    }

    /** Called inside the booking transaction (REQ-COM-003). */
    public function snapshot(Assignment $a, Task $task): array
    {
        $base = (int) $task->pay_per_worker_iqd;
        $q = $this->quote($task, $base);
        $payer = (string) $this->settings->get('commission.payer_model');
        DB::table('commission_snapshots')->insertOrIgnore([
            'assignment_id' => $a->id, 'organization_id' => $task->organization_id, 'rule_ulid' => $q['rule_ulid'], 'rule_type' => $q['rule_type'],
            'payer_model' => $payer, 'base_iqd' => $base, 'rate_pct' => $q['rate_pct'], 'fixed_iqd' => $q['fixed_iqd'],
            'computed_iqd' => $q['computed_iqd'],
            // Only "requester pays" is active in release 1 (REQ-COM-002); the other models are stored but never enabled here.
            'requester_share_iqd' => $payer === 'requester' ? $q['computed_iqd'] : 0,
            'worker_share_iqd' => $payer === 'requester' ? 0 : $q['computed_iqd'],
            'rounding' => $q['rounding'], 'computed_at' => now(),
        ]);

        return $q;
    }

    private function matches(object $r, Task $task): bool
    {
        return match ($r->rule_type) {
            'organization' => (int) $r->organization_id === (int) $task->organization_id,
            'retailer' => $r->retail_location_id && (int) $r->retail_location_id === (int) $task->retail_location_id,
            'service' => (int) $r->service_type_id === (int) $task->service_type_id,
            // exemption / promotional / volume tiers may be global or limited to one organization
            default => $r->organization_id === null || (int) $r->organization_id === (int) $task->organization_id,
        };
    }

    /** @return array{rate_pct:?string, fixed_iqd:?int, computed_iqd:?int} */
    private function compute(object $r, int $base, int $unit, int $volume): array
    {
        if ($r->rule_type === 'exemption' || $r->calc === 'zero') {
            return ['rate_pct' => '0.0000', 'fixed_iqd' => null, 'computed_iqd' => 0];
        }
        if ($r->calc === 'fixed') {
            return ['rate_pct' => null, 'fixed_iqd' => (int) $r->fixed_iqd, 'computed_iqd' => min((int) $r->fixed_iqd, $base)];
        }
        $rate = $r->rate_pct;
        if ($r->calc === 'tiers') {
            $tier = collect(json_decode($r->tiers, true) ?: [])->sortByDesc('min_slots')->first(fn ($t) => $volume >= (int) $t['min_slots']);
            if (! $tier) {
                return ['rate_pct' => null, 'fixed_iqd' => null, 'computed_iqd' => null];   // below the first tier: rule does not apply
            }
            $rate = Money::rate((string) $tier['rate_pct']);
        }

        return ['rate_pct' => $rate, 'fixed_iqd' => null, 'computed_iqd' => Money::percent($base, (string) $rate, $unit)];
    }

    /** Approved slots for the organization in the 30 days before booking. */
    private function trailingVolume(int $orgId, Carbon $at): int
    {
        return DB::table('task_slots as s')->join('tasks as t', 't.id', '=', 's.task_id')->where('t.organization_id', $orgId)
            ->where('s.review_status', 'approved')->whereBetween('s.approved_at', [$at->copy()->subDays(30), $at])->count();
    }
}
