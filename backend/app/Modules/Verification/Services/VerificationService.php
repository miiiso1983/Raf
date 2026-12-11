<?php

namespace App\Modules\Verification\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Verification\Models\VerificationCase;
use App\Modules\Workers\Models\WorkerProfile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Verification workflow (REQ-VER-006..009). Subject statuses:
 * registered → profile_incomplete → verification_pending → under_review → verified | rejected; verified ↔ suspended.
 */
class VerificationService
{
    public const SLA_HOURS = 48;

    private const TRANSITIONS = [
        'verification_pending' => ['under_review', 'verified', 'rejected', 'info_requested'],
        'under_review' => ['verified', 'rejected', 'info_requested'],
        'info_requested' => ['verification_pending'],
    ];

    public function __construct(private AuditLogger $audit, private Settings $settings, private Notifier $notifier) {}

    public function submit(Model $subject, User $by): VerificationCase
    {
        $type = $this->typeOf($subject);
        if ($subject->verification_status === 'verified') {
            throw DomainError::make('verification.already_verified', 409);
        }
        if ($subject->verification_status === 'suspended') {
            throw DomainError::make('verification.suspended', 403);
        }
        if ($subject instanceof WorkerProfile) {
            $minAge = (int) $this->settings->get('workers.min_age');
            if ($subject->ageOn(now()) < $minAge) {
                throw DomainError::make('verification.under_min_age', 422, ['age' => $minAge]);
            }
            if (! DB::table('verification_documents')->where(['subject_type' => $type, 'subject_id' => $subject->id])->whereNull('purged_at')->exists()) {
                throw DomainError::make('verification.documents_required', 422);
            }
        }

        return DB::transaction(function () use ($subject, $by, $type) {
            $open = VerificationCase::where(['subject_type' => $type, 'subject_id' => $subject->id])->whereIn('status', VerificationCase::OPEN)->lockForUpdate()->first();
            if ($open && $open->status !== 'info_requested') {
                return $open; // idempotent resubmit
            }
            if ($open) {
                $this->move($open, 'verification_pending', $by->id, 'resubmitted');

                return $open;
            }
            $case = VerificationCase::create([
                'subject_type' => $type, 'subject_id' => $subject->id, 'status' => 'verification_pending',
                'submitted_by' => $by->id, 'submitted_at' => now(), 'sla_due_at' => now()->addHours(self::SLA_HOURS),
            ]);
            $this->event($case, null, 'verification_pending', $by->id, 'submitted');
            $subject->forceFill(['verification_status' => 'verification_pending'])->save();
            $this->audit->record('verification.submitted', $case, null, ['subject' => $type], [], $by->id);

            return $case;
        });
    }

    /** Officer decision. Rejection requires a reason code (REQ-VER-008). */
    public function decide(VerificationCase $case, User $officer, string $decision, ?string $reasonCode, ?string $note): VerificationCase
    {
        if (in_array($decision, ['rejected', 'info_requested'], true) && ! $reasonCode) {
            throw DomainError::make('verification.reason_required', 422);
        }
        DB::transaction(function () use ($case, $officer, $decision, $reasonCode, $note) {
            $case = VerificationCase::whereKey($case->id)->lockForUpdate()->first();
            $this->move($case, $decision, $officer->id, $reasonCode, $note);
            if (in_array($decision, ['verified', 'rejected'], true)) {
                $case->forceFill(['decided_at' => now(), 'decision_reason_code' => $reasonCode, 'decision_note' => $note])->save();
                $subject = $case->subjectModel();
                $subject->forceFill(['verification_status' => $decision] + ($subject instanceof Organization && $decision === 'verified' ? ['verified_at' => now()] : []))->save();
            } elseif ($decision === 'info_requested') {
                $case->subjectModel()->forceFill(['verification_status' => 'profile_incomplete'])->save();
            } elseif ($decision === 'under_review') {
                $case->forceFill(['assigned_to_user_id' => $officer->id])->save();
                $case->subjectModel()->forceFill(['verification_status' => 'under_review'])->save();
            }
            $this->audit->record('verification.decided', $case, null, ['decision' => $decision, 'reason' => $reasonCode], [], $officer->id);
        });
        $this->notifyDecision($case->fresh(), $decision, $reasonCode);

        return $case->fresh();
    }

    /** Suspension / reinstatement of a verified subject (platform action). */
    public function setSuspended(Model $subject, bool $suspended, User $actor, string $reason): void
    {
        $from = $subject->verification_status;
        if ($suspended && $from !== 'verified') {
            throw DomainError::make('verification.invalid_transition', 409);
        }
        if (! $suspended && $from !== 'suspended') {
            throw DomainError::make('verification.invalid_transition', 409);
        }
        $subject->forceFill(['verification_status' => $suspended ? 'suspended' : 'verified'])->save();
        $this->audit->record($suspended ? 'verification.suspended' : 'verification.reinstated', $subject, ['status' => $from], ['status' => $subject->verification_status], ['reason' => $reason], $actor->id);
    }

    /** The company's active members (or the worker) learn the decision in the app. */
    private function notifyDecision(VerificationCase $case, string $decision, ?string $reasonCode): void
    {
        if (! in_array($decision, ['verified', 'rejected', 'info_requested'], true)) {
            return;
        }
        $subject = $case->subjectModel();
        if ($subject instanceof Organization) {
            $users = DB::table('organization_memberships')->where(['organization_id' => $subject->id, 'status' => 'active'])->pluck('user_id');
            $data = ['organization_id' => $subject->ulid, 'name' => $subject->trade_name['ar'] ?? $subject->legal_name, 'reason' => $reasonCode];
        } else {
            $users = collect([$subject->user_id]);
            $data = ['reason' => $reasonCode];
        }
        foreach ($users as $uid) {
            $this->notifier->notify((int) $uid, 'verification', "verification.$decision", $data, "verification:{$case->ulid}:$decision:".now()->timestamp);
        }
    }

    private function move(VerificationCase $case, string $to, ?int $actor, ?string $reason, ?string $note = null): void
    {
        if (! in_array($to, self::TRANSITIONS[$case->status] ?? [], true)) {
            throw DomainError::make('verification.invalid_transition', 409, ['from' => $case->status, 'to' => $to]);
        }
        $from = $case->status;
        $case->forceFill(['status' => $to])->save();
        $this->event($case, $from, $to, $actor, $reason, $note);
    }

    private function event(VerificationCase $case, ?string $from, string $to, ?int $actor, ?string $reason, ?string $note = null): void
    {
        DB::table('verification_events')->insert([
            'case_id' => $case->id, 'from_status' => $from, 'to_status' => $to, 'actor_user_id' => $actor,
            'reason_code' => $reason, 'note' => $note, 'created_at' => now()->format('Y-m-d H:i:s.v'),
        ]);
    }

    private function typeOf(Model $subject): string
    {
        return match (true) {
            $subject instanceof WorkerProfile => 'worker_profile',
            $subject instanceof Organization => 'organization',
            default => throw new \InvalidArgumentException('Unsupported verification subject'),
        };
    }
}
