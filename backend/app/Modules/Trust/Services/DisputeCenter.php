<?php

namespace App\Modules\Trust\Services;

use App\Models\User;
use App\Modules\Access\Services\Authorizer;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Models\Dispute;
use App\Modules\Finance\Models\Receivable;
use App\Modules\Finance\Services\Receivables;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\OrganizationMembership;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Dispute Center (REQ-DSP-001, REQ-DSP-002, REQ-DSP-003, MDP §30); rating appeals (REQ-RAT-002). Lifecycle:
 * open → (awaiting_parties ⇄ under_review) → resolved (documented decision + enforcement) → closed; appeal within the window.
 * Evidence and messages are append-only `dispute_events`; nothing a party sent can be edited or deleted (REQ-DSP-003).
 * Payment disputes keep the Phase 4 money path (Receivables::resolveDispute) and appear here like every other type.
 */
class DisputeCenter
{
    public const TYPES = ['attendance', 'quality', 'payment', 'cancellation', 'overtime', 'rating_appeal', 'safety'];

    public const OPEN = ['open', 'awaiting_parties', 'under_review'];

    public function __construct(
        private Settings $settings, private AuditLogger $audit, private Notifier $notifier, private Authorizer $authz,
        private Receivables $receivables, private Ratings $ratings, private Reliability $reliability,
    ) {}

    /**
     * @param  string  $side  worker | requester
     * @param  array{assignment_id?:int, rating_id?:int, receivable_id?:int}  $subject
     */
    public function open(User $by, string $side, string $type, array $subject, string $reason, ?int $claim = null): object
    {
        if ($type === 'payment') {
            if ($side !== 'worker' || empty($subject['receivable_id'])) {
                throw DomainError::make('dispute.payment_worker_only', 422);
            }
            $this->receivables->openDispute(Receivable::findOrFail($subject['receivable_id']), $by->id, $reason, $claim);
            $d = DB::table('disputes')->where('receivable_id', $subject['receivable_id'])->whereIn('status', self::OPEN)->first();
            $this->event($d->id, 'status', $by->id, $side, null, ['status' => 'open']);
            $this->event($d->id, 'message', $by->id, $side, $reason);

            return $d;
        }

        $a = DB::table('assignments as a')->join('tasks as t', 't.id', '=', 'a.task_id')->where('a.id', $subject['assignment_id'] ?? 0)
            ->first(['a.id', 'a.task_slot_id', 'a.worker_profile_id', 't.organization_id']);
        if (! $a) {
            throw DomainError::make('resource.not_found', 404);
        }
        $ratingId = null;
        if ($type === 'rating_appeal') {
            // Only the rated side appeals, and only a rating it can see.
            $r = DB::table('ratings')->where(['id' => $subject['rating_id'] ?? 0, 'assignment_id' => $a->id])->first();
            if (! $r || $r->revealed_at === null || $r->hidden_at !== null || $r->rater_type === $side) {
                throw DomainError::make('dispute.rating_not_appealable', 422);
            }
            $ratingId = $r->id;
        }

        return DB::transaction(function () use ($by, $side, $type, $a, $ratingId, $reason, $claim) {
            try {
                $id = DB::table('disputes')->insertGetId([
                    'ulid' => (string) Str::ulid(), 'type' => $type, 'organization_id' => $a->organization_id, 'worker_profile_id' => $a->worker_profile_id,
                    'task_slot_id' => $a->task_slot_id, 'assignment_id' => $a->id, 'rating_id' => $ratingId,
                    'opened_by_user_id' => $by->id, 'opened_by_side' => $side, 'against_party_type' => $side === 'worker' ? 'requester' : 'worker',
                    'claim_amount_iqd' => $claim, 'reason' => $reason, 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw DomainError::make('dispute.already_open', 409);
            }
            // An open dispute on work under review stops auto-approval (REQ-DSP-004).
            if (in_array($type, ['quality', 'attendance', 'overtime'], true)) {
                DB::table('task_slots')->where('id', $a->task_slot_id)->update(['dispute_open' => true]);
            }
            $d = DB::table('disputes')->find($id);
            $this->event($id, 'status', $by->id, $side, null, ['status' => 'open']);
            $this->event($id, 'message', $by->id, $side, $reason);
            $this->audit->record('dispute.opened', Dispute::find($id), null, ['type' => $type, 'side' => $side]);
            $this->notifyParties($d, 'dispute.opened', [], exceptUserId: $by->id);

            return $d;
        });
    }

    public function message(object $d, User $by, string $side, string $body, ?UploadedFile $file = null): object
    {
        $this->assertOpen($d);
        $path = $mime = $sha = null;
        if ($file) {
            $sha = hash_file('sha256', $file->getRealPath());
            $mime = $file->getMimeType();
            $path = $file->storeAs('disputes/'.$d->ulid, Str::ulid().'.'.$file->extension(), 'local');
        }
        $visible = $side === 'staff' ? 'all' : 'all';
        $e = $this->event($d->id, $file ? 'evidence' : 'message', $by->id, $side, $body, null, $path, $mime, $sha, $visible);
        // A party answering a clarification request puts the case back with the officer.
        if ($side !== 'staff' && $d->status === 'awaiting_parties') {
            $this->setStatus($d, 'under_review', $by->id, $side);
        }
        if ($side !== 'staff' && $d->assigned_to_user_id) {
            $this->notifier->notify((int) $d->assigned_to_user_id, 'trust', 'dispute.new_message', ['dispute_id' => $d->ulid], 'dispute.msg:'.$e->ulid);
        } elseif ($side === 'staff') {
            $this->notifyParties($d, 'dispute.new_message', []);
        }

        return $e;
    }

    public function internalNote(object $d, User $staff, string $body): object
    {
        return $this->event($d->id, 'internal_note', $staff->id, 'staff', $body, null, null, null, null, 'staff');
    }

    public function assign(object $d, User $staff, int $assigneeId): object
    {
        $this->assertOpen($d);
        $assignee = User::findOrFail($assigneeId);
        if (! $this->authz->platformCan($assignee, 'admin.disputes.manage')) {
            throw DomainError::make('dispute.assignee_not_allowed', 422);
        }
        if ($d->appeal_of_id && (int) DB::table('disputes')->where('id', $d->appeal_of_id)->value('decided_by') === $assigneeId) {
            throw DomainError::make('dispute.appeal_same_officer', 422);
        }
        DB::table('disputes')->where('id', $d->id)->update(['assigned_to_user_id' => $assigneeId, 'status' => $d->status === 'open' ? 'under_review' : $d->status, 'updated_at' => now()]);
        $this->event($d->id, 'assigned', $staff->id, 'staff', null, ['assignee' => $assignee->ulid], null, null, null, 'staff');
        $this->audit->record('dispute.assigned', Dispute::find($d->id), ['assigned_to' => $d->assigned_to_user_id], ['assigned_to' => $assigneeId]);

        return DB::table('disputes')->find($d->id);
    }

    /** @param string $to worker | requester | both */
    public function requestClarification(object $d, User $staff, string $to, string $question): object
    {
        $this->assertOpen($d);
        $this->event($d->id, 'clarification_request', $staff->id, 'staff', $question, ['to' => $to], null, null, null, $to === 'both' ? 'all' : $to);
        $this->setStatus($d, 'awaiting_parties', $staff->id, 'staff');
        $this->notifyParties($d, 'dispute.clarification_requested', [], only: $to === 'both' ? null : $to);

        return DB::table('disputes')->find($d->id);
    }

    /**
     * Documented decision (step 7) with automatic enforcement where the system owns the record (step 8):
     * payment → adjustment line; rating appeal upheld → rating hidden; attendance/cancellation upheld for the worker →
     * the reliability events of that booking are excluded. Anything else is follow-up the officer confirms with enforce().
     */
    public function decide(object $d, User $staff, string $outcome, string $note, int $adjustment = 0): object
    {
        $this->assertOpen($d);
        if ((int) $d->opened_by_user_id === $staff->id) {
            throw DomainError::make('dispute.self_decision', 403);
        }
        if ($d->appeal_of_id && (int) DB::table('disputes')->where('id', $d->appeal_of_id)->value('decided_by') === $staff->id) {
            throw DomainError::make('dispute.appeal_same_officer', 403);
        }
        $appealDays = $d->appeal_of_id ? 0 : (int) $this->settings->get('disputes.appeal_days');

        return DB::transaction(function () use ($d, $staff, $outcome, $note, $adjustment, $appealDays) {
            $actions = [];
            if ($d->type === 'payment' && $d->receivable_id) {
                $this->receivables->resolveDispute(Dispute::find($d->id), $staff->id, $note, $outcome === 'rejected' ? 0 : $adjustment);
                if ($adjustment !== 0 && $outcome !== 'rejected') {
                    $actions[] = ['action' => 'receivable_adjusted', 'amount_iqd' => $adjustment];
                }
            } else {
                $n = DB::table('disputes')->where('id', $d->id)->whereIn('status', self::OPEN)->update([
                    'status' => 'resolved', 'decision' => json_encode(['note' => $note], JSON_UNESCAPED_UNICODE), 'decided_by' => $staff->id, 'decided_at' => now(),
                ]);
                if ($n !== 1) {
                    throw DomainError::make('dispute.invalid_state', 409);
                }
            }
            $upheldForWorker = $outcome !== 'rejected' && $d->opened_by_side === 'worker';
            if ($d->type === 'rating_appeal' && $outcome !== 'rejected' && $d->rating_id) {
                $this->ratings->hide((int) $d->rating_id, (int) $d->id);
                $actions[] = ['action' => 'rating_hidden'];
            }
            if (in_array($d->type, ['attendance', 'cancellation'], true) && $upheldForWorker && $d->assignment_id) {
                $excluded = $this->excludeReliability((int) $d->assignment_id, (int) $d->id, $staff->id, $note);
                $actions[] = ['action' => 'reliability_events_excluded', 'count' => $excluded];
            }
            DB::table('disputes')->where('id', $d->id)->update([
                'outcome' => $outcome, 'appeal_until' => $appealDays ? now()->addDays($appealDays) : null,
                'enforced_at' => $actions || $outcome === 'rejected' ? now() : null, 'updated_at' => now(),
            ]);
            $this->clearSlotFlag($d);
            $this->event($d->id, 'decision', $staff->id, 'staff', $note, ['outcome' => $outcome, 'adjustment_iqd' => $adjustment ?: null]);
            if ($actions) {
                $this->event($d->id, 'enforcement', $staff->id, 'system', null, ['actions' => $actions]);
            }
            $this->audit->record('dispute.decided', Dispute::find($d->id), ['status' => $d->status], ['status' => 'resolved', 'outcome' => $outcome, 'actions' => $actions]);
            $after = DB::table('disputes')->find($d->id);
            $this->notifyParties($after, 'dispute.decided', ['outcome' => $outcome]);
            if ($d->worker_profile_id) {
                DB::afterCommit(fn () => $this->reliability->refresh((int) $d->worker_profile_id));
            }

            return $after;
        });
    }

    public function enforce(object $d, User $staff, string $note): object
    {
        if ($d->status !== 'resolved' || $d->enforced_at) {
            throw DomainError::make('dispute.invalid_state', 409);
        }
        DB::table('disputes')->where('id', $d->id)->update(['enforced_at' => now(), 'updated_at' => now()]);
        $this->event($d->id, 'enforcement', $staff->id, 'staff', $note, ['actions' => [['action' => 'manual']]]);

        return DB::table('disputes')->find($d->id);
    }

    public function close(object $d, User $staff): object
    {
        if ($d->status !== 'resolved' || ! $d->enforced_at) {
            throw DomainError::make('dispute.not_enforced', 409);
        }
        DB::table('disputes')->where('id', $d->id)->update(['status' => 'closed', 'closed_at' => now(), 'updated_at' => now()]);
        $this->event($d->id, 'status', $staff->id, 'staff', null, ['status' => 'closed']);
        $this->audit->record('dispute.closed', Dispute::find($d->id), ['status' => 'resolved'], ['status' => 'closed']);

        return DB::table('disputes')->find($d->id);
    }

    /** Step 10: one appeal per decision, by a party, inside the window; a different officer decides it. */
    public function appeal(object $d, User $by, string $side, string $reason): object
    {
        if ($d->appeal_of_id || ! in_array($d->status, ['resolved', 'closed'], true) || ! $d->appeal_until || now()->greaterThan($d->appeal_until)) {
            throw DomainError::make('dispute.appeal_not_allowed', 409);
        }

        return DB::transaction(function () use ($d, $by, $side, $reason) {
            try {
                $id = DB::table('disputes')->insertGetId([
                    'ulid' => (string) Str::ulid(), 'type' => $d->type, 'organization_id' => $d->organization_id, 'worker_profile_id' => $d->worker_profile_id,
                    'task_slot_id' => $d->task_slot_id, 'assignment_id' => $d->assignment_id, 'rating_id' => $d->rating_id,
                    'opened_by_user_id' => $by->id, 'opened_by_side' => $side, 'against_party_type' => $side === 'worker' ? 'requester' : 'worker',
                    'reason' => $reason, 'status' => 'open', 'appeal_of_id' => $d->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw DomainError::make('dispute.already_appealed', 409);
            }
            $this->event($id, 'status', $by->id, $side, null, ['status' => 'open', 'appeal_of' => $d->ulid]);
            $this->event($id, 'message', $by->id, $side, $reason);
            $this->audit->record('dispute.appealed', Dispute::find($id), null, ['appeal_of' => $d->ulid]);

            return DB::table('disputes')->find($id);
        });
    }

    /** Resolved, enforced and past the appeal window → closed. */
    public function sweep(): int
    {
        $ids = DB::table('disputes as d')->where('d.status', 'resolved')->whereNotNull('d.enforced_at')
            ->where(fn ($q) => $q->whereNull('d.appeal_until')->orWhere('d.appeal_until', '<', now()))
            ->whereNotExists(fn ($q) => $q->from('disputes as ap')->whereColumn('ap.appeal_of_id', 'd.id')->whereIn('ap.status', self::OPEN))
            ->pluck('d.id');

        return $ids->isEmpty() ? 0 : DB::table('disputes')->whereIn('id', $ids)->where('status', 'resolved')->update(['status' => 'closed', 'closed_at' => now(), 'updated_at' => now()]);
    }

    /** Which side the user is on for this dispute, or null (staff checks are separate). */
    public function sideOf(object $d, User $user): ?string
    {
        if ($d->worker_profile_id && (int) DB::table('worker_profiles')->where('id', $d->worker_profile_id)->value('user_id') === $user->id) {
            return 'worker';
        }
        if ($d->organization_id) {
            $m = OrganizationMembership::where(['organization_id' => $d->organization_id, 'user_id' => $user->id, 'status' => 'active'])->first();
            if ($m && $this->authz->membershipHasAny($m, 'disputes.manage')) {
                return 'requester';
            }
        }

        return null;
    }

    public function present(object $d, string $viewer, bool $full = false): array
    {
        $task = $d->assignment_id ? DB::table('assignments as a')->join('tasks as t', 't.id', '=', 'a.task_id')->where('a.id', $d->assignment_id)->first(['t.ulid', 't.title', 'a.ulid as assignment_ulid']) : null;
        $out = [
            'id' => $d->ulid, 'type' => $d->type, 'status' => $d->status, 'outcome' => $d->outcome, 'opened_by_side' => $d->opened_by_side ?? 'worker',
            'reason' => $d->reason, 'claim_amount_iqd' => $d->claim_amount_iqd !== null ? (int) $d->claim_amount_iqd : null,
            'task' => $task ? ['id' => $task->ulid, 'title' => $task->title, 'assignment_id' => $task->assignment_ulid] : null,
            'organization' => $d->organization_id ? DB::table('organizations')->where('id', $d->organization_id)->value('legal_name') : null,
            'worker' => $d->worker_profile_id ? DB::table('worker_profiles')->where('id', $d->worker_profile_id)->selectRaw("CONCAT(first_name, ' ', family_name) as n")->value('n') : null,
            'assigned_to' => $d->assigned_to_user_id ? $this->userName((int) $d->assigned_to_user_id) : null,
            'appeal_of' => $d->appeal_of_id ? DB::table('disputes')->where('id', $d->appeal_of_id)->value('ulid') : null,
            'appeal_until' => $d->appeal_until ? Carbon::parse($d->appeal_until)->toIso8601String() : null,
            'can_appeal' => $viewer !== 'staff' && ! $d->appeal_of_id && in_array($d->status, ['resolved', 'closed'], true) && $d->appeal_until && now()->lessThan($d->appeal_until)
                && ! DB::table('disputes')->where('appeal_of_id', $d->id)->exists(),
            'decision' => $d->decision ? json_decode($d->decision, true) : null,
            'created_at' => Carbon::parse($d->created_at)->toIso8601String(),
            'decided_at' => $d->decided_at ? Carbon::parse($d->decided_at)->toIso8601String() : null,
            'enforced' => $d->enforced_at !== null,
        ];
        if ($full) {
            $q = DB::table('dispute_events')->where('dispute_id', $d->id)->orderBy('id');
            if ($viewer !== 'staff') {
                $q->whereIn('visible_to', ['all', $viewer]);
            }
            $out['events'] = $q->get()->map(fn ($e) => [
                'id' => $e->ulid, 'kind' => $e->kind, 'side' => $e->actor_side, 'by' => $e->actor_user_id ? $this->userName((int) $e->actor_user_id) : null,
                'body' => $e->body, 'data' => $e->data ? json_decode($e->data, true) : null, 'visible_to' => $e->visible_to,
                'file' => $e->file_path ? ['mime' => $e->file_mime, 'sha256' => $e->file_sha256,
                    'url' => URL::temporarySignedRoute('disputes.file', now()->addMinutes(5), ['event' => $e->ulid])] : null,
                'at' => Carbon::parse($e->created_at)->toIso8601String(),
            ])->all();
        }

        return $out;
    }

    private function excludeReliability(int $assignmentId, int $disputeId, int $staffId, string $note): int
    {
        $ids = DB::table('reliability_events as e')
            ->leftJoin('cancellations as c', fn ($j) => $j->on('c.id', '=', 'e.source_id')->where('e.source_type', 'cancellation'))
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('e.source_type', 'assignment')->where('e.source_id', $assignmentId))->orWhere('c.assignment_id', $assignmentId))
            ->where('e.weight', '<', 0)->pluck('e.id');
        foreach ($ids as $id) {
            DB::table('reliability_exclusions')->insertOrIgnore(['reliability_event_id' => $id, 'dispute_id' => $disputeId, 'reason' => mb_substr($note, 0, 500), 'actor_user_id' => $staffId, 'created_at' => now()]);
        }

        return $ids->count();
    }

    private function clearSlotFlag(object $d): void
    {
        if (! $d->task_slot_id) {
            return;
        }
        $stillOpen = DB::table('disputes')->where('task_slot_id', $d->task_slot_id)->where('id', '!=', $d->id)->whereIn('status', self::OPEN)
            ->whereIn('type', ['quality', 'attendance', 'overtime'])->exists();
        if (! $stillOpen && in_array($d->type, ['quality', 'attendance', 'overtime'], true)) {
            DB::table('task_slots')->where('id', $d->task_slot_id)->update(['dispute_open' => false]);
        }
    }

    private function setStatus(object $d, string $to, int $actor, string $side): void
    {
        DB::table('disputes')->where('id', $d->id)->update(['status' => $to, 'updated_at' => now()]);
        $this->event($d->id, 'status', $actor, $side, null, ['status' => $to]);
    }

    private function assertOpen(object $d): void
    {
        if (! in_array($d->status, self::OPEN, true)) {
            throw DomainError::make('dispute.invalid_state', 409);
        }
    }

    public function event(int $disputeId, string $kind, ?int $actor, string $side, ?string $body, ?array $data = null, ?string $path = null, ?string $mime = null, ?string $sha = null, string $visible = 'all'): object
    {
        $ulid = (string) Str::ulid();
        DB::table('dispute_events')->insert([
            'ulid' => $ulid, 'dispute_id' => $disputeId, 'kind' => $kind, 'actor_user_id' => $actor, 'actor_side' => $side, 'visible_to' => $visible,
            'body' => $body, 'data' => $data ? json_encode($data, JSON_UNESCAPED_UNICODE) : null, 'file_path' => $path, 'file_mime' => $mime, 'file_sha256' => $sha, 'created_at' => now(),
        ]);

        return DB::table('dispute_events')->where('ulid', $ulid)->first();
    }

    private function notifyParties(object $d, string $type, array $data, ?int $exceptUserId = null, ?string $only = null): void
    {
        $users = [];
        if ($d->worker_profile_id && $only !== 'requester') {
            $users[] = (int) DB::table('worker_profiles')->where('id', $d->worker_profile_id)->value('user_id');
        }
        if ($d->organization_id && $only !== 'worker') {
            $members = OrganizationMembership::where(['organization_id' => $d->organization_id, 'status' => 'active'])->get();
            foreach ($members as $m) {
                if ($this->authz->membershipHasAny($m, 'disputes.manage')) {
                    $users[] = (int) $m->user_id;
                }
            }
        }
        foreach (array_unique($users) as $u) {
            if ($u !== $exceptUserId) {
                $this->notifier->notify($u, 'trust', $type, $data + ['dispute_id' => $d->ulid, 'dispute_type' => $d->type], "$type:{$d->ulid}:".($d->status ?? ''));
            }
        }
    }

    private function userName(int $id): ?string
    {
        return DB::table('users')->where('id', $id)->selectRaw('COALESCE(full_name_ar, full_name_en) as n')->value('n');
    }
}
