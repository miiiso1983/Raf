<?php

namespace App\Modules\Finance\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Models\CommissionRule;
use App\Modules\Finance\Support\Money;
use App\Modules\Shared\Support\DomainError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Commission rules are created as drafts and take effect only when a second finance user activates them
 * (PERMISSIONS_MATRIX: commission.rules.manage, 2-person). Activation never changes bookings already made (REQ-COM-003).
 */
class CommissionRules
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function create(array $d, int $by): CommissionRule
    {
        $calc = $d['rule_type'] === 'exemption' ? 'zero' : $d['calc'];
        $rule = CommissionRule::create([
            'ulid' => (string) Str::ulid(), 'name' => $d['name'], 'rule_type' => $d['rule_type'], 'calc' => $calc,
            'rate_pct' => $calc === 'percentage' ? Money::rate((string) $d['rate_pct']) : null,
            'fixed_iqd' => $calc === 'fixed' ? (int) $d['fixed_iqd'] : null,
            'tiers' => $calc === 'tiers' ? json_encode(array_map(fn ($t) => ['min_slots' => (int) $t['min_slots'], 'rate_pct' => Money::rate((string) $t['rate_pct'])], $d['tiers'])) : null,
            'organization_id' => $d['organization_id'] ?? null, 'retail_location_id' => $d['retail_location_id'] ?? null,
            'service_type_id' => $d['service_type_id'] ?? null, 'valid_from' => $d['valid_from'] ?? now(), 'valid_to' => $d['valid_to'] ?? null,
            'status' => 'draft', 'created_by' => $by, 'notes' => $d['notes'] ?? null,
        ]);
        $this->audit->record('commission.rule_created', $rule, null, $rule->only(['name', 'rule_type', 'calc', 'rate_pct', 'fixed_iqd', 'tiers']));

        return $rule;
    }

    public function activate(CommissionRule $rule, int $by): CommissionRule
    {
        if ((int) $rule->created_by === $by) {
            throw DomainError::make('finance.second_approver_required', 403);
        }
        $n = DB::table('commission_rules')->where(['id' => $rule->id, 'status' => 'draft'])
            ->update(['status' => 'active', 'approved_by' => $by, 'approved_at' => now(), 'updated_at' => now()]);
        if ($n !== 1) {
            throw DomainError::make('commission.invalid_state', 409);
        }
        $this->audit->record('commission.rule_activated', $rule, ['status' => 'draft'], ['status' => 'active']);

        return $rule->fresh();
    }

    public function retire(CommissionRule $rule): CommissionRule
    {
        $n = DB::table('commission_rules')->where('id', $rule->id)->whereIn('status', ['draft', 'active'])
            ->update(['status' => 'retired', 'valid_to' => DB::raw('COALESCE(valid_to, NOW())'), 'updated_at' => now()]);
        if ($n !== 1) {
            throw DomainError::make('commission.invalid_state', 409);
        }
        $this->audit->record('commission.rule_retired', $rule, ['status' => $rule->status], ['status' => 'retired']);

        return $rule->fresh();
    }
}
