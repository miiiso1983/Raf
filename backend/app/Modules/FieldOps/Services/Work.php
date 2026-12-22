<?php

namespace App\Modules\FieldOps\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Enterprise\Services\Budgets;
use App\Modules\FieldOps\Support\Transitions;
use App\Modules\FieldOps\Support\WorkNotices;
use App\Modules\Finance\Services\CreditControl;
use App\Modules\Finance\Services\Receivables;
use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Marketplace\Models\Task;
use App\Modules\Marketplace\Models\TaskSlot;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Trust\Services\Reliability;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Submission and review (REQ-EVD-006, REQ-REV-001…005, REQ-CAN-002).
 *
 * Review uses optimistic locking on `task_slots.review_version`: manual approval, correction and the auto-approval sweeper
 * all update `WHERE review_status = ? AND review_version = ?`, so exactly one wins (REQ-REV-004).
 */
class Work
{
    public function __construct(
        private FormSchema $forms,
        private Evidence $evidence,
        private Settings $settings,
        private AuditLogger $audit,
        private WorkNotices $notices,
        private Receivables $receivables,
        private CreditControl $credit,
        private Budgets $budgets,
        private ShelfChecks $shelf,
    ) {}

    public function schema(Assignment $a): ?array
    {
        if (! $a->sop_version_id) {
            return null;
        }
        $schema = json_decode(DB::table('sop_versions')->where('id', $a->sop_version_id)->value('schema'), true);

        return $this->forms->expand($schema, $this->shelf->products($a));
    }

    /** Draft answers can be saved any time the worker may still change the work (offline-friendly autosave). */
    public function saveDraft(Assignment $a, array $answers): void
    {
        $slot = TaskSlot::whereKey($a->task_slot_id)->firstOrFail();
        if (! in_array($slot->execution_status, Evidence::OPEN_STATES, true)) {
            throw DomainError::make('work.invalid_state', 409, [], ['execution_status' => $slot->execution_status]);
        }
        $schema = $this->schema($a);
        $clean = $schema ? $this->forms->clean($schema, $answers) : array_intersect_key($answers, ['notes' => 1]);
        DB::table('form_responses')->updateOrInsert(
            ['assignment_id' => $a->id, 'status' => 'draft'],
            ['ulid' => DB::table('form_responses')->where(['assignment_id' => $a->id, 'status' => 'draft'])->value('ulid') ?? (string) Str::ulid(),
                'task_slot_id' => $slot->id, 'sop_version_id' => $a->sop_version_id ?? $this->blankVersionId(), 'answers' => json_encode($clean, JSON_UNESCAPED_UNICODE),
                'round' => $slot->correction_rounds, 'updated_at' => now(), 'created_at' => now()]
        );
    }

    /** The worker hands in the work. Blocked until every required field and photo is present (server-validated). */
    public function submit(Assignment $a, array $answers): array
    {
        return DB::transaction(function () use ($a, $answers) {
            $task = Task::withoutGlobalScope('tenant')->whereKey($a->task_id)->lockForUpdate()->firstOrFail();
            $slot = TaskSlot::whereKey($a->task_slot_id)->lockForUpdate()->firstOrFail();
            $a = Assignment::whereKey($a->id)->lockForUpdate()->firstOrFail();
            if ($a->status !== 'active' || $slot->execution_status !== 'in_progress') {
                throw DomainError::make('work.invalid_state', 409, [], ['execution_status' => $slot->execution_status]);
            }
            $schema = $this->schema($a);
            $counts = $this->evidence->counts($a);
            if ($schema) {
                $errors = $this->forms->answerErrors($schema, $answers, $counts);
                $clean = $this->forms->clean($schema, $answers);
            } else {
                // No SOP form: the task's photo requirements still need at least one "after" photo.
                $errors = ! empty($task->photo_requirements) && ($counts['_after'] ?? 0) < 1 ? ['after_photos' => 'photos_missing'] : [];
                $clean = array_intersect_key($answers, ['notes' => 1]);
            }
            if ($errors) {
                throw DomainError::make('work.incomplete', 422, [], ['fields' => $errors]);
            }

            DB::table('form_responses')->where('assignment_id', $a->id)->whereIn('status', ['draft', 'submitted'])->update(['status' => 'superseded', 'updated_at' => now()]);
            $responseId = DB::table('form_responses')->insertGetId([
                'ulid' => (string) Str::ulid(), 'task_slot_id' => $slot->id, 'assignment_id' => $a->id, 'sop_version_id' => $a->sop_version_id ?? $this->blankVersionId(),
                'answers' => json_encode($clean, JSON_UNESCAPED_UNICODE), 'status' => 'submitted', 'round' => $slot->correction_rounds,
                'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->shelf->record($responseId, $a, (int) $task->organization_id, $clean);
            $alerts = $schema ? $this->forms->alerts($schema, $clean) : [];
            foreach ($alerts as $hit) {
                DB::table('form_alerts')->insert(['form_response_id' => $responseId, 'rule_key' => $hit['key'], 'severity' => $hit['severity'], 'data' => json_encode($hit), 'notified_at' => now(), 'created_at' => now()]);
            }

            $hours = $slot->correction_rounds > 0
                ? (int) $this->settings->get('review.resubmission_window_hours', $task->organization_id)
                : (int) $this->settings->get('review.auto_approve_hours', $task->organization_id);
            $fromReview = $slot->review_status;
            $a->update(['work_ended_at' => now(), 'submitted_at' => now()]);
            $slot->update([
                'execution_status' => 'submitted', 'review_status' => 'under_review', 'review_version' => $slot->review_version + 1,
                'submitted_at' => now(), 'review_due_at' => now()->addHours($hours),
            ]);
            Transitions::record($task->id, $slot->id, $a->id, 'execution', 'in_progress', 'submitted', 'worker');
            Transitions::record($task->id, $slot->id, $a->id, 'review', $fromReview, 'under_review', 'worker');
            $this->notices->toRequester($a, 'work.submitted', ['alerts' => array_column($alerts, 'key')], 'work.submitted:'.$a->ulid.':'.$slot->correction_rounds);

            return ['execution_status' => 'submitted', 'review_status' => 'under_review', 'review_due_at' => $slot->review_due_at->toIso8601String(), 'alerts' => $alerts];
        });
    }

    public function approve(Assignment $a, int $expectedVersion, ?string $note = null): array
    {
        $this->assertNotOwnWork($a);

        return $this->decide($a, $expectedVersion, 'approved', 'approve', 'user', fn () => null, $note);
    }

    /** REQ-REV-003: a bounded number of rounds; each correction must name the items and a reason. */
    public function requestCorrection(Assignment $a, int $expectedVersion, array $items, string $reason): array
    {
        $this->assertNotOwnWork($a);
        $schema = $this->schema($a);
        $known = array_merge($schema ? array_column($this->forms->fields($schema), 'key') : ['notes', 'after_photos'],
            DB::table('task_evidence')->where('assignment_id', $a->id)->pluck('ulid')->all());
        if ($unknown = array_diff($items, $known)) {
            throw DomainError::make('validation.failed', 422, [], ['errors' => ['items' => ['unknown: '.implode(', ', $unknown)]]]);
        }
        $orgId = DB::table('tasks')->where('id', $a->task_id)->value('organization_id');
        $max = (int) $this->settings->get('review.max_correction_rounds', $orgId);
        $window = (int) $this->settings->get('review.resubmission_window_hours', $orgId);

        return $this->decide($a, $expectedVersion, 'correction_requested', 'request_correction', 'user', function (TaskSlot $slot) use ($max, $window) {
            if ($slot->correction_rounds >= $max) {
                throw DomainError::make('review.max_rounds', 409, ['max' => $max]);
            }

            return ['correction_rounds' => $slot->correction_rounds + 1, 'execution_status' => 'in_progress', 'review_due_at' => now()->addHours($window)];
        }, $reason, $items);
    }

    public function reject(Assignment $a, int $expectedVersion, string $reason): array
    {
        $this->assertNotOwnWork($a);

        return $this->decide($a, $expectedVersion, 'rejected', 'reject', 'user', fn () => null, $reason);
    }

    /** Sweeper: auto-approve when the review window ends (REQ-REV-002); unanswered corrections go to rejected-pending (R-REV-4). */
    public function sweepReviews(): array
    {
        $approved = 0;
        $lapsed = 0;
        $due = TaskSlot::where('review_status', 'under_review')->where('review_due_at', '<=', now())->where('dispute_open', false)->where('risk_hold', false)->limit(500)->get();
        foreach ($due as $slot) {
            $a = Assignment::whereKey($slot->current_assignment_id)->first();
            if (! $a || ! $this->evidenceComplete($a)) {
                continue;
            }
            try {
                $this->decide($a, $slot->review_version, 'approved', 'auto_approve', 'system', fn () => null, null);
                $approved++;
            } catch (DomainError) {
                // a reviewer acted first — that decision stands
            }
        }
        foreach (TaskSlot::where('review_status', 'correction_requested')->where('review_due_at', '<=', now())->limit(500)->get() as $slot) {
            $n = TaskSlot::whereKey($slot->id)->where(['review_status' => 'correction_requested', 'review_version' => $slot->review_version])
                ->update(['review_status' => 'rejected_pending_confirmation', 'review_version' => $slot->review_version + 1]);
            if ($n) {
                $lapsed++;
                Transitions::record($slot->task_id, $slot->id, $slot->current_assignment_id, 'review', 'correction_requested', 'rejected_pending_confirmation', 'system', 'correction_window_lapsed');
            }
        }

        return ['auto_approved' => $approved, 'corrections_lapsed' => $lapsed];
    }

    /** REQ-CAN-002: no check-in by start + grace → provisional no-show, pending the requester's confirmation. */
    public function sweepNoShows(): int
    {
        $count = 0;
        $rows = DB::table('assignments as a')->join('task_slots as s', 's.current_assignment_id', '=', 'a.id')->join('tasks as t', 't.id', '=', 'a.task_id')
            ->where('a.status', 'active')->where('s.execution_status', 'booked')->whereNotIn('t.posting_status', ['cancelled'])
            ->get(['a.id', 'a.starts_at', 't.organization_id', 's.id as slot_id']);
        foreach ($rows as $r) {
            $grace = (int) $this->settings->get('attendance.no_show_grace_min', $r->organization_id);
            if (now()->lt(now()->parse($r->starts_at)->addMinutes($grace))) {
                continue;
            }
            $n = TaskSlot::whereKey($r->slot_id)->where('execution_status', 'booked')->update(['execution_status' => 'no_show']);
            if ($n) {
                $a = Assignment::find($r->id);
                Transitions::record($a->task_id, $r->slot_id, $a->id, 'execution', 'booked', 'no_show', 'system', 'no_check_in');
                $this->notices->toRequester($a, 'work.no_show', [], 'work.no_show:'.$a->ulid);
                $this->notices->toWorker($a, 'work.no_show', [], 'work.no_show:'.$a->ulid);
                $count++;
            }
        }

        return $count;
    }

    /** Requester confirms the no-show (assignment closes as no_show) or reverses it (site error → back to booked). */
    public function resolveNoShow(Assignment $a, bool $confirm, ?string $note): array
    {
        return DB::transaction(function () use ($a, $confirm, $note) {
            $slot = TaskSlot::whereKey($a->task_slot_id)->lockForUpdate()->firstOrFail();
            if ($slot->execution_status !== 'no_show' || $a->status !== 'active') {
                throw DomainError::make('work.invalid_state', 409, [], ['execution_status' => $slot->execution_status]);
            }
            if ($confirm) {
                $a->update(['status' => 'no_show']);
                DB::afterCommit(fn () => app(Reliability::class)->refresh((int) $a->worker_profile_id));
                $this->credit->release($a->id, 'no_show');
                $this->budgets->release($a->id);
                Transitions::record($a->task_id, $slot->id, $a->id, 'execution', 'no_show', 'no_show', 'requester', 'confirmed', $note);
                $this->audit->record('attendance.no_show_confirmed', $a, null, ['note' => $note]);
            } else {
                $slot->update(['execution_status' => 'booked']);
                Transitions::record($a->task_id, $slot->id, $a->id, 'execution', 'no_show', 'booked', 'requester', 'reversed', $note);
            }

            return ['execution_status' => $slot->fresh()->execution_status, 'assignment_status' => $a->fresh()->status];
        });
    }

    /** Tasks whose every booking reached an end state close as completed. */
    public function sweepCompletion(): int
    {
        $done = 0;
        foreach (Task::withoutGlobalScope('tenant')->where('posting_status', 'in_execution')->limit(500)->get() as $task) {
            $open = DB::table('assignments as a')->join('task_slots as s', 's.id', '=', 'a.task_slot_id')
                ->where('a.task_id', $task->id)->where('a.status', 'active')
                ->where(fn ($q) => $q->whereNotIn('s.review_status', ['approved', 'rejected'])->orWhereIn('s.execution_status', ['booked', 'arrived', 'start_approval_pending', 'in_progress']))
                ->exists();
            if (! $open && now()->gte($task->ends_at)) {
                $n = DB::table('tasks')->where(['id' => $task->id, 'posting_status' => 'in_execution'])->update(['posting_status' => 'completed', 'updated_at' => now()]);
                if ($n) {
                    Transitions::record($task->id, null, null, 'posting', 'in_execution', 'completed', 'system');
                    $done++;
                }
            }
        }

        return $done;
    }

    private function decide(Assignment $a, int $expectedVersion, string $to, string $action, string $actorType, callable $extra, ?string $note, array $items = []): array
    {
        return DB::transaction(function () use ($a, $expectedVersion, $to, $action, $actorType, $extra, $note, $items) {
            $slot = TaskSlot::whereKey($a->task_slot_id)->lockForUpdate()->firstOrFail();
            if ($slot->review_status !== 'under_review' || $slot->review_version !== $expectedVersion || $slot->current_assignment_id !== $a->id) {
                throw DomainError::make('review.version_conflict', 409, [], ['review_status' => $slot->review_status, 'review_version' => $slot->review_version]);
            }
            $changes = ($extra($slot) ?? []) + ['review_status' => $to, 'review_version' => $slot->review_version + 1];
            if ($to === 'approved') {
                $changes += ['approved_at' => now(), 'approved_by_type' => $actorType === 'system' ? 'system' : 'user', 'review_due_at' => null];
            }
            $n = TaskSlot::whereKey($slot->id)->where(['review_status' => 'under_review', 'review_version' => $expectedVersion])->update($changes);
            if ($n !== 1) {
                throw DomainError::make('review.version_conflict', 409);
            }
            if (in_array($to, ['approved', 'rejected'], true)) {
                $a->update(['status' => 'completed']);
                // Phase 6: reliability and level follow the outcome once it is committed (REQ-RAT-003).
                DB::afterCommit(fn () => app(Reliability::class)->refresh((int) $a->worker_profile_id));
            }
            // Phase 4: approval creates the worker receivable and earns the commission in this same transaction (exactly once).
            if ($to === 'approved') {
                $this->receivables->onApproved($slot, $a);
            } elseif ($to === 'rejected') {
                $this->credit->release($a->id, 'rejected');
                $this->budgets->release($a->id);
            }
            DB::table('review_actions')->insert([
                'ulid' => (string) Str::ulid(), 'task_slot_id' => $slot->id, 'assignment_id' => $a->id, 'action' => $action,
                'actor_user_id' => $actorType === 'system' ? null : auth()->id(), 'note' => $note, 'items' => $items ? json_encode($items) : null,
                'round' => $slot->correction_rounds, 'created_at' => now(),
            ]);
            Transitions::record($a->task_id, $slot->id, $a->id, 'review', 'under_review', $to, $actorType === 'system' ? 'system' : 'requester', $action, $note);
            if ($to === 'correction_requested') {
                Transitions::record($a->task_id, $slot->id, $a->id, 'execution', 'submitted', 'in_progress', 'requester', 'correction');
            }
            $this->audit->record('work.'.$action, $a, ['review_status' => 'under_review'], ['review_status' => $to, 'items' => $items]);
            $this->notices->toWorker($a, 'work.'.$to, ['items' => $items, 'reason' => $note], 'work.'.$to.':'.$a->ulid.':'.$slot->review_version);

            return ['review_status' => $to, 'review_version' => $slot->review_version + 1] + array_intersect_key($changes, ['correction_rounds' => 1, 'execution_status' => 1]);
        });
    }

    /** REQ-REV-005: nobody reviews work they performed. */
    private function assertNotOwnWork(Assignment $a): void
    {
        if ((int) DB::table('worker_profiles')->where('id', $a->worker_profile_id)->value('user_id') === (int) auth()->id()) {
            throw DomainError::make('review.self_review', 403);
        }
    }

    private function evidenceComplete(Assignment $a): bool
    {
        $schema = $this->schema($a);
        if (! $schema) {
            return true;
        }
        $answers = json_decode((string) DB::table('form_responses')->where(['assignment_id' => $a->id, 'status' => 'submitted'])->value('answers'), true) ?? [];

        return $this->forms->answerErrors($schema, $answers, $this->evidence->counts($a)) === [];
    }

    /** Form responses always point at a version; tasks without a SOP use the platform "notes only" version. */
    private function blankVersionId(): int
    {
        $id = DB::table('sop_templates as t')->join('sop_versions as v', 'v.id', '=', 't.latest_version_id')->whereNull('t.organization_id')->where('t.key', '_notes_only')->value('v.id');
        if ($id) {
            return $id;
        }
        $schema = ['sections' => [['key' => 'finish', 'title' => ['ar' => 'ملاحظات', 'en' => 'Notes'], 'fields' => [['key' => 'notes', 'type' => 'text', 'label' => ['ar' => 'ملاحظات', 'en' => 'Notes'], 'required' => false]]]]];
        $t = DB::table('sop_templates')->insertGetId(['ulid' => (string) Str::ulid(), 'key' => '_notes_only', 'name' => json_encode(['ar' => 'ملاحظات فقط', 'en' => 'Notes only'], JSON_UNESCAPED_UNICODE), 'status' => 'hidden', 'created_at' => now(), 'updated_at' => now()]);
        $v = DB::table('sop_versions')->insertGetId(['ulid' => (string) Str::ulid(), 'sop_template_id' => $t, 'version' => 1, 'schema' => json_encode($schema, JSON_UNESCAPED_UNICODE), 'status' => 'published', 'published_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sop_templates')->where('id', $t)->update(['latest_version_id' => $v]);

        return $v;
    }
}
