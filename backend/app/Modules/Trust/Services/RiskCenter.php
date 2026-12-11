<?php

namespace App\Modules\Trust\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Trust\Models\RiskCase;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Risk Center (REQ-RSK-001, REQ-RSK-002, REQ-RSK-003, REQ-RSK-004, BR-RSK-01/02, MDP §31).
 * Signals are evidence only. Hard rule violations are refused where they happen (e.g. check-in outside the geofence);
 * everything else waits for a person. No API here can fine anyone, touch money, or close an account for good:
 * the strongest outcome is a temporary restriction (max `risk.max_restriction_days`) on a case a person confirmed.
 */
class RiskCenter
{
    public const KINDS = [
        'gps_outside_geofence', 'low_accuracy', 'mock_location', 'duplicate_photo', 'similar_photo',
        'duplicate_device', 'duplicate_id_document', 'device_integrity', 'repeated_no_shows', 'repeated_late_payments',
        'suspicious_payment_confirmation', 'account_abuse', 'repeated_cancellations',
    ];

    public const OUTCOMES = ['no_action', 'warning', 'temporary_restriction', 'referred'];

    public function __construct(private Settings $settings, private AuditLogger $audit, private Notifier $notifier) {}

    public function signal(string $subjectType, int $subjectId, string $kind, string $severity, array $data, ?string $dedup = null): bool
    {
        return DB::table('risk_signals')->insertOrIgnore([
            'subject_type' => $subjectType, 'subject_id' => $subjectId, 'kind' => $kind, 'severity' => $severity,
            'data' => json_encode($data, JSON_UNESCAPED_UNICODE), 'status' => 'open', 'dedup_key' => $dedup ? substr($dedup, 0, 120) : null, 'created_at' => now(),
        ]) === 1;
    }

    /** Pattern detectors over facts already in the database (scheduled hourly). Returns new signals by kind. */
    public function scan(): array
    {
        $week = now()->format('o-\WW');
        $made = [];
        $add = function (string $kind, bool $new) use (&$made) {
            $made[$kind] = ($made[$kind] ?? 0) + ($new ? 1 : 0);
        };

        foreach (DB::table('assignments')->where('status', 'no_show')->where('starts_at', '>=', now()->subDays(30))
            ->groupBy('worker_profile_id')->havingRaw('COUNT(*) >= 2')->selectRaw('worker_profile_id, COUNT(*) as n')->get() as $r) {
            $add('repeated_no_shows', $this->signal('worker_profile', (int) $r->worker_profile_id, 'repeated_no_shows', 'medium', ['count_30d' => (int) $r->n], "rns:{$r->worker_profile_id}:$week"));
        }
        foreach (DB::table('cancellations as c')->join('assignments as a', 'a.id', '=', 'c.assignment_id')->where('c.cancelled_by_type', 'worker')
            ->whereIn('c.timing_bucket', ['late', 'very_late', 'after_arrival'])->where('c.created_at', '>=', now()->subDays(30))
            ->groupBy('a.worker_profile_id')->havingRaw('COUNT(*) >= 3')->selectRaw('a.worker_profile_id, COUNT(*) as n')->get() as $r) {
            $add('repeated_cancellations', $this->signal('worker_profile', (int) $r->worker_profile_id, 'repeated_cancellations', 'medium', ['count_30d' => (int) $r->n], "rcx:{$r->worker_profile_id}:$week"));
        }
        foreach (DB::table('worker_receivables')->where('overdue', true)->groupBy('organization_id')->havingRaw('COUNT(*) >= 3')
            ->selectRaw('organization_id, COUNT(*) as n')->get() as $r) {
            $add('repeated_late_payments', $this->signal('organization', (int) $r->organization_id, 'repeated_late_payments', 'medium', ['overdue_now' => (int) $r->n], "rlp:{$r->organization_id}:$week"));
        }
        // The same phone used by two accounts (REQ-RSK-004): device identifiers seen on more than one user.
        foreach (DB::table('devices')->groupBy('device_uid_hash')->havingRaw('COUNT(DISTINCT user_id) >= 2')
            ->selectRaw('device_uid_hash, GROUP_CONCAT(DISTINCT user_id ORDER BY user_id) as users')->get() as $r) {
            foreach (explode(',', $r->users) as $u) {
                $add('duplicate_device', $this->signal('user', (int) $u, 'duplicate_device', 'medium', ['accounts' => count(explode(',', $r->users))], 'dd:'.$u.':'.substr($r->device_uid_hash, 0, 16)));
            }
        }
        // The same identity document behind two accounts (HMAC of the ID number, never the number itself).
        foreach (DB::table('verification_documents')->whereNotNull('id_number_hash')->groupBy('id_number_hash')->havingRaw('COUNT(DISTINCT owner_user_id) >= 2')
            ->selectRaw('id_number_hash, GROUP_CONCAT(DISTINCT owner_user_id ORDER BY owner_user_id) as users')->get() as $r) {
            foreach (explode(',', $r->users) as $u) {
                $add('duplicate_id_document', $this->signal('user', (int) $u, 'duplicate_id_document', 'high', ['accounts' => count(explode(',', $r->users))], 'did:'.$u.':'.substr($r->id_number_hash, 0, 16)));
            }
        }
        // Payment recorded by the requester and confirmed by the worker from the same phone.
        foreach (DB::table('payment_confirmations as pc')->join('worker_receivables as r', 'r.id', '=', 'pc.receivable_id')
            ->join('direct_payment_records as p', 'p.receivable_id', '=', 'r.id')
            ->join('devices as d1', 'd1.user_id', '=', 'p.recorded_by_user_id')->join('devices as d2', fn ($j) => $j->on('d2.device_uid_hash', '=', 'd1.device_uid_hash')->on('d2.user_id', '=', 'pc.worker_user_id'))
            ->where('pc.created_at', '>=', now()->subDays(30))->distinct()->get(['r.id', 'r.worker_profile_id', 'r.organization_id']) as $r) {
            $add('suspicious_payment_confirmation', $this->signal('worker_profile', (int) $r->worker_profile_id, 'suspicious_payment_confirmation', 'high', ['organization_id' => (int) $r->organization_id], "spc:{$r->id}"));
        }
        // Account abuse: repeated disputes that officers rejected.
        foreach (DB::table('disputes')->where('outcome', 'rejected')->where('created_at', '>=', now()->subDays(90))
            ->groupBy('opened_by_user_id')->havingRaw('COUNT(*) >= 3')->selectRaw('opened_by_user_id, COUNT(*) as n')->get() as $r) {
            $add('account_abuse', $this->signal('user', (int) $r->opened_by_user_id, 'account_abuse', 'low', ['rejected_disputes_90d' => (int) $r->n], "abuse:{$r->opened_by_user_id}:$week"));
        }

        return $made;
    }

    public function openCase(User $staff, string $subjectType, int $subjectId, string $title, string $severity, array $signalIds): object
    {
        return DB::transaction(function () use ($staff, $subjectType, $subjectId, $title, $severity, $signalIds) {
            $id = DB::table('risk_cases')->insertGetId([
                'ulid' => (string) Str::ulid(), 'subject_type' => $subjectType, 'subject_id' => $subjectId, 'title' => $title, 'severity' => $severity,
                'status' => 'open', 'opened_by_user_id' => $staff->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($signalIds) {
                DB::table('risk_signals')->whereIn('id', $signalIds)->whereIn('status', ['open'])->update(['status' => 'linked', 'risk_case_id' => $id]);
            }
            $this->note($id, $staff->id, 'status', 'opened');
            $this->audit->record('risk.case_opened', RiskCase::find($id), null, ['subject' => "$subjectType:$subjectId", 'signals' => count($signalIds)]);

            return DB::table('risk_cases')->find($id);
        });
    }

    public function dismissSignal(int $signalId, User $staff, string $reason): void
    {
        $n = DB::table('risk_signals')->where(['id' => $signalId, 'status' => 'open'])->update(['status' => 'dismissed', 'reviewed_at' => now()]);
        if ($n !== 1) {
            throw DomainError::make('risk.invalid_state', 409);
        }
        $this->audit->record('risk.signal_dismissed', null, null, ['signal' => $signalId, 'reason' => $reason]);
    }

    public function linkSignals(object $case, array $signalIds): void
    {
        DB::table('risk_signals')->whereIn('id', $signalIds)->where('status', 'open')->update(['status' => 'linked', 'risk_case_id' => $case->id]);
    }

    public function assign(object $case, User $staff, int $assigneeId): object
    {
        $this->assertOpen($case);
        DB::table('risk_cases')->where('id', $case->id)->update(['assigned_to_user_id' => $assigneeId, 'status' => $case->status === 'open' ? 'investigating' : $case->status, 'updated_at' => now()]);
        $this->note($case->id, $staff->id, 'assignment', 'assigned');

        return DB::table('risk_cases')->find($case->id);
    }

    public function addNote(object $case, User $staff, string $body): void
    {
        $this->note($case->id, $staff->id, 'note', $body);
    }

    /** A person confirms (or not) what the signals suggest. Only a confirmed case can lead to a restriction. */
    public function confirm(object $case, User $staff, string $note): object
    {
        $this->assertOpen($case);
        DB::table('risk_cases')->where('id', $case->id)->update(['status' => 'confirmed', 'updated_at' => now()]);
        $this->note($case->id, $staff->id, 'status', 'confirmed: '.$note);
        $this->audit->record('risk.case_confirmed', RiskCase::find($case->id), ['status' => $case->status], ['status' => 'confirmed']);

        return DB::table('risk_cases')->find($case->id);
    }

    public function close(object $case, User $staff, string $outcome, string $note, ?int $restrictDays = null): object
    {
        $this->assertOpen($case);
        if ($outcome === 'temporary_restriction') {
            $max = (int) $this->settings->get('risk.max_restriction_days');
            if ($case->status !== 'confirmed') {
                throw DomainError::make('risk.not_confirmed', 409);
            }
            if (! $restrictDays || $restrictDays < 1 || $restrictDays > $max) {
                throw DomainError::make('risk.restriction_days', 422, ['max' => $max]);
            }
        }

        return DB::transaction(function () use ($case, $staff, $outcome, $note, $restrictDays) {
            $userId = $this->subjectUser($case);
            $until = null;
            if ($outcome === 'temporary_restriction' && $userId) {
                $until = now()->addDays($restrictDays);
                DB::table('users')->where('id', $userId)->update(['restricted_until' => $until]);
            }
            DB::table('risk_cases')->where('id', $case->id)->update([
                'status' => 'closed', 'outcome' => $outcome, 'restricted_until' => $until, 'closed_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('risk_signals')->where('risk_case_id', $case->id)->update(['reviewed_at' => now()]);
            $this->note($case->id, $staff->id, 'outcome', "$outcome: $note");
            $this->audit->record('risk.case_closed', RiskCase::find($case->id), ['status' => $case->status], ['status' => 'closed', 'outcome' => $outcome, 'restricted_until' => $until?->toIso8601String()]);
            if ($userId && in_array($outcome, ['warning', 'temporary_restriction'], true)) {
                $this->notifier->notify($userId, 'account', 'risk.'.$outcome, ['until' => $until?->toIso8601String(), 'note' => $note], "risk.$outcome:{$case->ulid}");
            }

            return DB::table('risk_cases')->find($case->id);
        });
    }

    public function liftRestriction(object $case, User $staff, string $note): object
    {
        $userId = $this->subjectUser($case);
        if ($case->outcome !== 'temporary_restriction' || ! $userId) {
            throw DomainError::make('risk.invalid_state', 409);
        }
        DB::table('users')->where('id', $userId)->update(['restricted_until' => null]);
        DB::table('risk_cases')->where('id', $case->id)->update(['restricted_until' => null, 'updated_at' => now()]);
        $this->note($case->id, $staff->id, 'outcome', 'restriction lifted: '.$note);
        $this->audit->record('risk.restriction_lifted', RiskCase::find($case->id), null, ['note' => $note]);

        return DB::table('risk_cases')->find($case->id);
    }

    public function subjectUser(object $case): ?int
    {
        return match ($case->subject_type) {
            'user' => (int) $case->subject_id,
            'worker_profile' => (int) DB::table('worker_profiles')->where('id', $case->subject_id)->value('user_id') ?: null,
            default => null,
        };
    }

    /** Human label for a subject without exposing private data (no phone, no address). */
    /** Signals from field operations point at an assignment or a photo; cases are about the worker behind them. */
    public function workerOf(string $type, int $id): ?int
    {
        return match ($type) {
            'worker_profile' => $id,
            'assignment' => (int) DB::table('assignments')->where('id', $id)->value('worker_profile_id') ?: null,
            'evidence' => (int) DB::table('task_evidence as e')->join('assignments as a', 'a.id', '=', 'e.assignment_id')->where('e.id', $id)->value('a.worker_profile_id') ?: null,
            default => null,
        };
    }

    public function subject(string $type, int $id): array
    {
        if (in_array($type, ['assignment', 'evidence'], true)) {
            $w = $this->workerOf($type, $id);
            $task = $type === 'assignment'
                ? DB::table('assignments as a')->join('tasks as t', 't.id', '=', 'a.task_id')->where('a.id', $id)->value('t.title')
                : DB::table('task_evidence as e')->join('assignments as a', 'a.id', '=', 'e.assignment_id')->join('tasks as t', 't.id', '=', 'a.task_id')->where('e.id', $id)->value('t.title');

            return ($w ? $this->subject('worker_profile', $w) : ['type' => 'worker', 'name' => null, 'id' => null]) + ['task' => $task];
        }

        return match ($type) {
            'worker_profile' => ['type' => 'worker', 'name' => DB::table('worker_profiles')->where('id', $id)->selectRaw("CONCAT(first_name, ' ', family_name) as n")->value('n'), 'id' => DB::table('worker_profiles')->where('id', $id)->value('ulid')],
            'organization' => ['type' => 'organization', 'name' => DB::table('organizations')->where('id', $id)->value('legal_name'), 'id' => DB::table('organizations')->where('id', $id)->value('ulid')],
            'user' => ['type' => 'user', 'name' => DB::table('users')->where('id', $id)->selectRaw('COALESCE(full_name_ar, full_name_en) as n')->value('n'), 'id' => DB::table('users')->where('id', $id)->value('ulid')],
            default => ['type' => $type, 'name' => null, 'id' => null],
        };
    }

    public function presentSignal(object $s): array
    {
        return ['id' => (int) $s->id, 'kind' => $s->kind, 'severity' => $s->severity, 'status' => $s->status ?? 'open',
            'subject' => $this->subject($s->subject_type, (int) $s->subject_id), 'data' => $s->data ? json_decode($s->data, true) : null,
            'case_id' => $s->risk_case_id ? DB::table('risk_cases')->where('id', $s->risk_case_id)->value('ulid') : null,
            'created_at' => Carbon::parse($s->created_at)->toIso8601String()];
    }

    public function presentCase(object $c, bool $full = false): array
    {
        $out = ['id' => $c->ulid, 'title' => $c->title, 'severity' => $c->severity, 'status' => $c->status, 'outcome' => $c->outcome,
            'subject' => $this->subject($c->subject_type, (int) $c->subject_id),
            'assigned_to' => $c->assigned_to_user_id ? DB::table('users')->where('id', $c->assigned_to_user_id)->selectRaw('COALESCE(full_name_ar, full_name_en) as n')->value('n') : null,
            'restricted_until' => $c->restricted_until ? Carbon::parse($c->restricted_until)->toIso8601String() : null,
            'signals_count' => DB::table('risk_signals')->where('risk_case_id', $c->id)->count(),
            'created_at' => Carbon::parse($c->created_at)->toIso8601String()];
        if ($full) {
            $out['signals'] = DB::table('risk_signals')->where('risk_case_id', $c->id)->orderByDesc('id')->get()->map(fn ($s) => $this->presentSignal($s))->all();
            $out['notes'] = DB::table('risk_case_notes as n')->join('users as u', 'u.id', '=', 'n.actor_user_id')->where('n.risk_case_id', $c->id)->orderBy('n.id')
                ->get(['n.kind', 'n.body', 'n.created_at', DB::raw('COALESCE(u.full_name_ar, u.full_name_en) as by_name')])
                ->map(fn ($n) => ['kind' => $n->kind, 'body' => $n->body, 'by' => $n->by_name, 'at' => Carbon::parse($n->created_at)->toIso8601String()])->all();
            $out['other_signals'] = DB::table('risk_signals')->where(['subject_type' => $c->subject_type, 'subject_id' => $c->subject_id, 'status' => 'open'])
                ->orderByDesc('id')->limit(50)->get()->map(fn ($s) => $this->presentSignal($s))->all();
        }

        return $out;
    }

    private function note(int $caseId, int $actor, string $kind, string $body): void
    {
        DB::table('risk_case_notes')->insert(['risk_case_id' => $caseId, 'actor_user_id' => $actor, 'kind' => $kind, 'body' => $body, 'created_at' => now()]);
    }

    private function assertOpen(object $case): void
    {
        if ($case->status === 'closed') {
            throw DomainError::make('risk.invalid_state', 409);
        }
    }
}
