<?php

namespace App\Modules\Growth\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Services\CommissionRules;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Referrals (REQ-REF-001, BR-REF-01, MDP §36). Nothing is earned by signing up: a referral qualifies only when the
 * program's condition is met (approved tasks for a worker, the first paid invoice for a company). Rewards are a
 * commission discount for a company (a draft promotional commission rule that a second finance user activates) or a
 * non-cash reward fulfilled by staff. There is no balance, no wallet, and no transfer of money (features.wallet = false).
 * Fraud checks (self-referral, shared phone/device, same identity document, monthly cap) send a referral to review.
 */
class Referrals
{
    public function __construct(private Settings $settings, private AuditLogger $audit, private Notifier $notifier, private CommissionRules $rules) {}

    public function codeFor(User $u, ?int $orgId = null): object
    {
        $existing = DB::table('referral_codes')->where(['user_id' => $u->id, 'organization_id' => $orgId])->first();
        if ($existing) {
            return $existing;
        }
        for ($i = 0; $i < 5; $i++) {
            try {
                DB::table('referral_codes')->insert(['code' => strtoupper(Str::random(8)), 'user_id' => $u->id, 'organization_id' => $orgId, 'created_at' => now()]);
                break;
            } catch (UniqueConstraintViolationException) {
                // retry with a new random code (or the row now exists for this user)
            }
        }

        return DB::table('referral_codes')->where(['user_id' => $u->id, 'organization_id' => $orgId])->first();
    }

    /** A new worker (audience worker) or a new company (audience organization) enters a code once, soon after joining. */
    public function apply(User $referee, string $code, ?int $refereeOrgId = null): object
    {
        $audience = $refereeOrgId ? 'organization' : 'worker';
        $rc = DB::table('referral_codes')->where('code', strtoupper(trim($code)))->first() ?? throw DomainError::make('referral.invalid_code', 422);
        $program = DB::table('referral_programs')->where(['audience' => $audience, 'status' => 'active'])->where('starts_on', '<=', today())
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', today()))->orderByDesc('id')->first()
            ?? throw DomainError::make('referral.no_program', 422);
        $since = $refereeOrgId ? DB::table('organizations')->where('id', $refereeOrgId)->value('created_at') : $referee->created_at;
        if (now()->diffInDays($since, true) > (int) $this->settings->get('referrals.apply_within_days')) {
            throw DomainError::make('referral.too_late', 422);
        }
        if ((int) $rc->user_id === $referee->id || ($refereeOrgId && (int) $rc->organization_id === $refereeOrgId)) {
            throw DomainError::make('referral.self', 422);
        }
        $flags = $this->fraudFlags((int) $rc->user_id, $referee->id);
        $cap = (int) $this->settings->get('referrals.monthly_cap');
        if (DB::table('referrals')->where('referrer_user_id', $rc->user_id)->where('created_at', '>=', now()->startOfMonth())->count() >= $cap) {
            $flags[] = 'monthly_cap';
        }
        try {
            $id = DB::table('referrals')->insertGetId([
                'ulid' => (string) Str::ulid(), 'referral_program_id' => $program->id, 'referral_code_id' => $rc->id,
                'referrer_user_id' => $rc->user_id, 'referrer_organization_id' => $rc->organization_id,
                'referee_user_id' => $refereeOrgId ? null : $referee->id, 'referee_organization_id' => $refereeOrgId,
                'status' => $flags ? 'review' : 'pending', 'flags' => $flags ? json_encode($flags) : null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw DomainError::make('referral.already_applied', 409);
        }
        $this->audit->record('referral.applied', null, null, ['referral' => $id, 'flags' => $flags]);

        return DB::table('referrals')->find($id);
    }

    /** Same phone (device) or same identity document behind both accounts. */
    public function fraudFlags(int $referrerId, int $refereeId): array
    {
        $flags = [];
        $shared = DB::table('devices as a')->join('devices as b', 'b.device_uid_hash', '=', 'a.device_uid_hash')
            ->where('a.user_id', $referrerId)->where('b.user_id', $refereeId)->exists();
        if ($shared) {
            $flags[] = 'shared_device';
        }
        $doc = DB::table('verification_documents as a')->join('verification_documents as b', 'b.id_number_hash', '=', 'a.id_number_hash')
            ->whereNotNull('a.id_number_hash')->where('a.owner_user_id', $referrerId)->where('b.owner_user_id', $refereeId)->exists();
        if ($doc) {
            $flags[] = 'same_identity_document';
        }

        return $flags;
    }

    /** Scheduled: pending referrals whose condition is now met become qualified and get their reward. */
    public function sweep(): int
    {
        $n = 0;
        $rows = DB::table('referrals as r')->join('referral_programs as p', 'p.id', '=', 'r.referral_program_id')->where('r.status', 'pending')
            ->get(['r.*', 'p.qualification', 'p.reward', 'p.audience']);
        foreach ($rows as $r) {
            if ($this->qualified($r)) {
                $this->qualify($r);
                $n++;
            }
        }

        return $n;
    }

    public function qualified(object $r): bool
    {
        $q = json_decode($r->qualification, true);

        return match ($q['type']) {
            'approved_tasks' => $r->referee_user_id && DB::table('assignments as a')->join('task_slots as s', 's.id', '=', 'a.task_slot_id')
                ->join('worker_profiles as w', 'w.id', '=', 'a.worker_profile_id')->where('w.user_id', $r->referee_user_id)
                ->where('s.review_status', 'approved')->whereColumn('s.current_assignment_id', 'a.id')->count() >= (int) $q['count'],
            'first_invoice_paid' => $r->referee_organization_id && DB::table('invoices')->where(['organization_id' => $r->referee_organization_id, 'status' => 'paid'])->exists(),
            default => false,
        };
    }

    public function qualify(object $r): void
    {
        DB::transaction(function () use ($r) {
            $n = DB::table('referrals')->where('id', $r->id)->whereIn('status', ['pending', 'review'])->update(['status' => 'qualified', 'qualified_at' => now(), 'updated_at' => now()]);
            if ($n !== 1) {
                return;
            }
            $reward = json_decode($r->reward ?? DB::table('referral_programs')->where('id', $r->referral_program_id)->value('reward'), true);
            $ruleId = null;
            $kind = $reward['type'];
            // A commission discount only makes sense for a company referrer: it pays commission. Workers get non-cash rewards.
            if ($kind === 'commission_discount' && $r->referrer_organization_id) {
                $rule = $this->rules->create([
                    'name' => 'Referral reward '.substr($r->ulid, -6), 'rule_type' => 'promotional', 'calc' => 'percentage', 'rate_pct' => (string) $reward['rate_pct'],
                    'organization_id' => $r->referrer_organization_id, 'valid_from' => now(), 'valid_to' => now()->addMonths((int) ($reward['months'] ?? 1)),
                    'notes' => 'Referral reward (draft until a second finance user activates it)',
                ], (int) $r->referrer_user_id);
                $ruleId = $rule->id;
            } elseif ($kind === 'commission_discount') {
                $kind = 'non_cash';
                $reward = ['type' => 'non_cash', 'description' => $reward['fallback'] ?? 'RafGo recognition'];
            }
            DB::table('referral_rewards')->insert([
                'ulid' => (string) Str::ulid(), 'referral_id' => $r->id, 'beneficiary_user_id' => $r->referrer_organization_id ? null : $r->referrer_user_id,
                'beneficiary_organization_id' => $r->referrer_organization_id, 'kind' => $kind, 'details' => json_encode($reward, JSON_UNESCAPED_UNICODE),
                'commission_rule_id' => $ruleId, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->notifier->notify((int) $r->referrer_user_id, 'growth', 'referral.qualified', ['reward' => $kind], 'ref.q:'.$r->ulid);
            $this->audit->record('referral.qualified', null, null, ['referral' => $r->ulid, 'reward' => $kind]);
        });
    }

    /** Staff decide a referral held for review: release it (back to pending) or reject it. */
    public function review(object $r, User $staff, bool $approve): void
    {
        if ($r->status !== 'review') {
            throw DomainError::make('referral.invalid_state', 409);
        }
        DB::table('referrals')->where('id', $r->id)->update(['status' => $approve ? 'pending' : 'rejected', 'decided_by' => $staff->id, 'updated_at' => now()]);
        $this->audit->record('referral.reviewed', null, ['status' => 'review'], ['status' => $approve ? 'pending' : 'rejected', 'referral' => $r->ulid]);
    }

    public function fulfil(object $reward, User $staff): void
    {
        $n = DB::table('referral_rewards')->where(['id' => $reward->id, 'status' => 'pending'])->update(['status' => 'fulfilled', 'fulfilled_at' => now(), 'updated_at' => now()]);
        if ($n !== 1) {
            throw DomainError::make('referral.invalid_state', 409);
        }
        $this->audit->record('referral.reward_fulfilled', null, null, ['reward' => $reward->ulid, 'by' => $staff->ulid]);
    }

    public function presentReferral(object $r, bool $staff = false): array
    {
        $reward = DB::table('referral_rewards')->where('referral_id', $r->id)->first();
        $referee = $r->referee_organization_id
            ? DB::table('organizations')->where('id', $r->referee_organization_id)->value('legal_name')
            : DB::table('users')->where('id', $r->referee_user_id)->selectRaw('COALESCE(full_name_ar, full_name_en) as n')->value('n');

        return [
            'id' => $r->ulid, 'status' => $r->status, 'referee' => $referee ?: '—',
            'program' => json_decode(DB::table('referral_programs')->where('id', $r->referral_program_id)->value('name'), true),
            'flags' => $staff && $r->flags ? json_decode($r->flags, true) : null,
            'referrer' => $staff ? DB::table('users')->where('id', $r->referrer_user_id)->selectRaw('COALESCE(full_name_ar, full_name_en) as n')->value('n') : null,
            'reward' => $reward ? ['id' => $reward->ulid, 'kind' => $reward->kind, 'details' => json_decode($reward->details, true), 'status' => $reward->status,
                'commission_rule' => $reward->commission_rule_id ? DB::table('commission_rules')->where('id', $reward->commission_rule_id)->value('ulid') : null] : null,
            'created_at' => Carbon::parse($r->created_at)->toIso8601String(),
            'qualified_at' => $r->qualified_at ? Carbon::parse($r->qualified_at)->toIso8601String() : null,
        ];
    }

    public function presentProgram(object $p): array
    {
        return ['id' => $p->ulid, 'name' => json_decode($p->name, true), 'audience' => $p->audience, 'qualification' => json_decode($p->qualification, true),
            'reward' => json_decode($p->reward, true), 'status' => $p->status, 'starts_on' => $p->starts_on, 'ends_on' => $p->ends_on,
            'referrals' => DB::table('referrals')->where('referral_program_id', $p->id)->count(),
            'qualified' => DB::table('referrals')->where('referral_program_id', $p->id)->whereIn('status', ['qualified', 'rewarded'])->count()];
    }
}
