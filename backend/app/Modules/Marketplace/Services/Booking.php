<?php

namespace App\Modules\Marketplace\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Enterprise\Services\Budgets;
use App\Modules\Finance\Services\CommissionEngine;
use App\Modules\Finance\Services\CreditControl;
use App\Modules\Marketplace\Models\Application;
use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Marketplace\Models\Offer;
use App\Modules\Marketplace\Models\Task;
use App\Modules\Marketplace\Models\TaskSlot;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\OrganizationMembership;
use App\Modules\Workers\Models\WorkerProfile;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Slot allocation (REQ-ASG-001..011). Correctness comes from MySQL, not from application checks alone:
 *  - the task row is locked FOR UPDATE, then the slot, then the worker profile (fixed order avoids deadlock cycles);
 *  - unique generated keys allow one active assignment per slot and one per (task, worker);
 *  - CHECK booked_count <= required_workers.
 * Redis is not involved. Deadlocks are retried by the transaction helper.
 */
class Booking
{
    public function __construct(
        private Eligibility $eligibility,
        private MatchScorer $scorer,
        private Terms $terms,
        private Settings $settings,
        private Notifier $notifier,
        private AuditLogger $audit,
        private Cancellations $cancellations,
        private CommissionEngine $commission,
        private CreditControl $credit,
        private Budgets $budgets,
    ) {}

    /** Instant booking: first eligible worker to accept gets a free slot (REQ-ASG-001). */
    public function bookInstant(Task $task, WorkerProfile $worker, string $termsHash): Assignment
    {
        if ($task->assignment_method !== 'instant') {
            throw DomainError::make('booking.method_mismatch', 409);
        }
        $this->assertEligible($task, $worker);

        return $this->withRetry(function () use ($task, $worker, $termsHash) {
            $locked = $this->lockOpenTask($task->id);
            $this->assertTerms($locked, $termsHash);
            $slot = TaskSlot::where(['task_id' => $locked->id, 'execution_status' => 'open'])->orderBy('slot_no')->lockForUpdate()->first();
            if (! $slot) {
                throw DomainError::make('booking.full', 409);
            }

            return $this->allocate($locked, $slot, $worker, 'instant');
        });
    }

    /** Application & approval (REQ-ASG-002). */
    public function apply(Task $task, WorkerProfile $worker, ?string $note): Application
    {
        if ($task->assignment_method !== 'application') {
            throw DomainError::make('booking.method_mismatch', 409);
        }
        if (! in_array($task->posting_status, Task::OPEN_STATES, true)) {
            throw DomainError::make('booking.task_not_open', 409);
        }
        $this->assertEligible($task, $worker);
        $existing = Application::where(['task_id' => $task->id, 'worker_profile_id' => $worker->id])->first();
        if ($existing && $existing->status !== 'withdrawn') {
            throw DomainError::make('application.exists', 409);
        }
        $score = $this->scorer->score($task, $worker, $this->eligibility->distanceM($task, $worker))['score'];
        $app = $existing ?? new Application(['task_id' => $task->id, 'worker_profile_id' => $worker->id]);
        $app->fill(['status' => 'submitted', 'note' => $note, 'match_score' => $score])->save();
        $this->event($task->id, $worker->id, 'applied', $score);
        $this->notifyRequester($task, 'application.received', ['task_id' => $task->ulid, 'application_id' => $app->ulid], "application:{$app->ulid}");

        return $app;
    }

    public function retractApplication(Application $app): void
    {
        if (! in_array($app->status, ['submitted'], true)) {
            throw DomainError::make('application.not_open', 409);
        }
        $app->update(['status' => 'withdrawn']);
    }

    /** Requester selects an applicant: the slot is held for them until the selection expires. */
    public function select(Task $task, Application $app, OrganizationMembership $by): Offer
    {
        if ($app->status !== 'submitted') {
            throw DomainError::make('application.not_open', 409);
        }
        $offer = $this->hold($task, WorkerProfile::findOrFail($app->worker_profile_id), 'application_selection', (int) $this->settings->get('booking.selection_hold_min', $task->organization_id), $by);
        $app->update(['status' => 'selected']);

        return $offer;
    }

    /** Direct assignment: requester offers a slot to a named worker (REQ-ASG-003, REQ-ASG-009). */
    public function offerDirect(Task $task, WorkerProfile $worker, OrganizationMembership $by): Offer
    {
        $this->assertEligible($task, $worker);

        return $this->hold($task, $worker, 'direct', (int) $this->settings->get('booking.offer_expiry_min', $task->organization_id), $by);
    }

    public function acceptOffer(Offer $offer, WorkerProfile $worker, string $termsHash): Assignment
    {
        if ($offer->worker_profile_id !== $worker->id) {
            throw DomainError::make('resource.not_found', 404);
        }
        $task = Task::withoutGlobalScope('tenant')->findOrFail($offer->task_id);
        $this->assertEligible($task, $worker);

        return $this->withRetry(function () use ($offer, $worker, $termsHash) {
            $locked = $this->lockOpenTask($offer->task_id);
            $this->assertTerms($locked, $termsHash);
            $fresh = Offer::whereKey($offer->id)->lockForUpdate()->first();
            if ($fresh->status !== 'pending') {
                throw DomainError::make('offer.not_pending', 409);
            }
            if ($fresh->expires_at->isPast()) {
                throw DomainError::make('offer.expired', 410);
            }
            $slot = TaskSlot::whereKey($fresh->task_slot_id)->lockForUpdate()->first();
            $fresh->update(['status' => 'accepted']);
            $method = ['application_selection' => 'application', 'waitlist_hold' => 'waitlist'][$fresh->kind] ?? $fresh->kind;
            if ($fresh->kind === 'waitlist_hold') {
                DB::table('waitlist_entries')->where(['task_id' => $locked->id, 'worker_profile_id' => $worker->id])->update(['status' => 'left', 'updated_at' => now()]);
            }

            return $this->allocate($locked, $slot, $worker, $method);
        });
    }

    public function declineOffer(Offer $offer, WorkerProfile $worker): void
    {
        if ($offer->worker_profile_id !== $worker->id) {
            throw DomainError::make('resource.not_found', 404);
        }
        DB::transaction(function () use ($offer) {
            $fresh = Offer::whereKey($offer->id)->lockForUpdate()->first();
            if ($fresh->status !== 'pending') {
                throw DomainError::make('offer.not_pending', 409);
            }
            $fresh->update(['status' => 'declined']);
            $this->releaseHeldSlot($fresh);
        });
    }

    public function revokeOffer(Offer $offer): void
    {
        DB::transaction(function () use ($offer) {
            $fresh = Offer::whereKey($offer->id)->lockForUpdate()->first();
            if ($fresh->status !== 'pending') {
                throw DomainError::make('offer.not_pending', 409);
            }
            $fresh->update(['status' => 'revoked']);
            $this->releaseHeldSlot($fresh);
        });
    }

    /** Worker cancels before start; the notice period is recorded for reliability rules (BUSINESS_RULES §6, Phase 3). */
    public function cancelByWorker(Assignment $a, WorkerProfile $worker, ?string $reason): Assignment
    {
        if ($a->worker_profile_id !== $worker->id) {
            throw DomainError::make('resource.not_found', 404);
        }

        return $this->withRetry(function () use ($a, $reason) {
            $task = Task::withoutGlobalScope('tenant')->whereKey($a->task_id)->lockForUpdate()->first();
            $fresh = Assignment::whereKey($a->id)->lockForUpdate()->first();
            if ($fresh->status !== 'active') {
                throw DomainError::make('assignment.not_active', 409);
            }
            if ($fresh->starts_at->isPast()) {
                throw DomainError::make('assignment.already_started', 409);
            }
            $this->endAssignment($task, $fresh, 'cancelled_by_worker', $reason);
            $this->notifyRequester($task, 'assignment.cancelled_by_worker', ['task_id' => $task->ulid, 'assignment_id' => $fresh->ulid], "assignment.cancelled:{$fresh->ulid}");

            return $fresh->fresh();
        });
    }

    /** Requester cancels the whole task (REQ-TSK posting machine). Compensation lines follow in Phase 4. */
    public function cancelTask(Task $task, string $reason): Task
    {
        return $this->withRetry(function () use ($task, $reason) {
            $locked = Task::withoutGlobalScope('tenant')->whereKey($task->id)->lockForUpdate()->first();
            if (! in_array($locked->posting_status, ['draft', 'internal_approval_pending', 'published', 'filled'], true)) {
                throw DomainError::make('tasks.invalid_state', 409);
            }
            // A task cancelled while waiting for internal approval closes its open request (Phase 5).
            DB::table('approval_requests')->where(['subject_type' => 'task', 'subject_id' => $locked->id, 'status' => 'pending'])
                ->update(['status' => 'withdrawn', 'reason' => $reason, 'decided_at' => now(), 'step_due_at' => null, 'updated_at' => now()]);
            foreach (Assignment::where(['task_id' => $locked->id, 'status' => 'active'])->lockForUpdate()->get() as $a) {
                $this->endAssignment($locked, $a, 'cancelled_by_requester', $reason, reopen: false);
                $this->notifyWorker($a->worker_profile_id, 'booking', 'assignment.cancelled_by_requester', ['task_id' => $locked->ulid, 'assignment_id' => $a->ulid], "assignment.cancelled:{$a->ulid}");
            }
            foreach (Offer::where(['task_id' => $locked->id, 'status' => 'pending'])->get() as $o) {
                $o->update(['status' => 'revoked']);
            }
            Application::where(['task_id' => $locked->id, 'status' => 'submitted'])->update(['status' => 'rejected']);
            TaskSlot::where('task_id', $locked->id)->update(['execution_status' => 'cancelled', 'held_by_offer_id' => null]);
            DB::table('tasks')->where('id', $locked->id)->update([
                'posting_status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason, 'lock_version' => DB::raw('lock_version + 1'), 'updated_at' => now(),
            ]);
            $this->audit->record('task.cancelled', $locked, ['posting_status' => $locked->posting_status], ['posting_status' => 'cancelled'], ['reason' => $reason]);

            return $locked->fresh();
        });
    }

    /** Waiting list when full (REQ-ASG-008). */
    public function joinWaitlist(Task $task, WorkerProfile $worker): void
    {
        $this->assertEligible($task, $worker);
        if (! in_array($task->posting_status, ['published', 'filled'], true)) {
            throw DomainError::make('booking.task_not_open', 409);
        }
        // Joining again while already waiting keeps the place; after leaving or a missed offer it starts at the end of the queue.
        if (DB::table('waitlist_entries')->where(['task_id' => $task->id, 'worker_profile_id' => $worker->id, 'status' => 'waiting'])->exists()) {
            return;
        }
        DB::table('waitlist_entries')->upsert(
            [['task_id' => $task->id, 'worker_profile_id' => $worker->id, 'status' => 'waiting', 'created_at' => now(), 'updated_at' => now()]],
            ['task_id', 'worker_profile_id'], ['status', 'created_at', 'updated_at'],
        );
    }

    /** Expires pending offers and frees their slots (REQ-ASG-011). Returns how many expired. */
    public function expireOffers(): int
    {
        $n = 0;
        foreach (Offer::where('status', 'pending')->where('expires_at', '<=', now())->pluck('id') as $id) {
            DB::transaction(function () use ($id, &$n) {
                $o = Offer::whereKey($id)->lockForUpdate()->first();
                if ($o->status === 'pending' && $o->expires_at->lte(now())) {
                    $o->update(['status' => 'expired']);
                    Application::where(['task_id' => $o->task_id, 'worker_profile_id' => $o->worker_profile_id, 'status' => 'selected'])->update(['status' => 'expired']);
                    DB::table('waitlist_entries')->where(['task_id' => $o->task_id, 'worker_profile_id' => $o->worker_profile_id])->update(['status' => 'expired', 'updated_at' => now()]);
                    $this->releaseHeldSlot($o);
                    $n++;
                }
            });
        }

        return $n;
    }

    // ---- internals -------------------------------------------------------------------------

    private function assertEligible(Task $task, WorkerProfile $worker): void
    {
        if ($reason = $this->eligibility->reason($task, $worker)) {
            throw DomainError::make('booking.not_eligible', 422, [], ['reason' => $reason]);
        }
    }

    /** Locks the task row; slots can only be taken while it is published (or filled, for held slots) and not started. */
    private function lockOpenTask(int $taskId): Task
    {
        $task = Task::withoutGlobalScope('tenant')->whereKey($taskId)->lockForUpdate()->first();
        if (! $task || ! in_array($task->posting_status, ['published', 'filled'], true) || $task->starts_at->isPast()) {
            throw DomainError::make('booking.task_not_open', 409);
        }

        return $task;
    }

    private function assertTerms(Task $task, string $hash): void
    {
        if (! hash_equals($this->terms->hash($this->terms->for($task)), $hash)) {
            throw DomainError::make('booking.terms_changed', 409);
        }
    }

    /** Creates the assignment on a locked task + slot. Caller holds the transaction. */
    private function allocate(Task $task, TaskSlot $slot, WorkerProfile $worker, string $method): Assignment
    {
        $this->credit->lock((int) $task->organization_id);
        $this->budgets->budgetsFor($task, true);   // budget rows next (lock order: credit → budgets → worker), ADR-039
        DB::table('worker_profiles')->where('id', $worker->id)->lockForUpdate()->first();
        // Locking reads (not snapshot reads): under REPEATABLE READ a plain SELECT would use the snapshot taken
        // before we waited for the worker lock and miss a booking another request just committed (found by ConcurrencyTest).
        if (Assignment::where(['task_id' => $task->id, 'worker_profile_id' => $worker->id])->whereIn('status', ['active', 'completed'])->lockForUpdate()->exists()) {
            throw DomainError::make('booking.already_booked', 409);
        }
        $buffer = (int) $this->settings->get('booking.min_travel_buffer_min');
        $conflict = Assignment::where(['worker_profile_id' => $worker->id, 'status' => 'active'])
            ->where('starts_at', '<', $task->ends_at->copy()->addMinutes($buffer))
            ->where('ends_at', '>', $task->starts_at->copy()->subMinutes($buffer))
            ->lockForUpdate()->exists();
        if ($conflict) {
            throw DomainError::make('booking.schedule_conflict', 409);
        }
        if ($task->booked_count >= $task->required_workers) {
            throw DomainError::make('booking.full', 409);
        }

        $terms = $this->terms->for($task);
        try {
            $a = Assignment::create([
                'task_id' => $task->id, 'task_slot_id' => $slot->id, 'worker_profile_id' => $worker->id, 'method' => $method,
                'sop_version_id' => $task->sop_version_id,   // frozen for this booking (REQ-SOP-004)
                'status' => 'active', 'booked_at' => now(), 'starts_at' => $task->starts_at, 'ends_at' => $task->ends_at,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            throw DomainError::make(str_contains($e->getMessage(), 'active_task_worker_key') ? 'booking.already_booked' : 'booking.full', 409);
        }
        DB::table('task_terms_snapshots')->insert([
            'assignment_id' => $a->id, 'task_slot_id' => $slot->id, 'terms' => json_encode($terms, JSON_UNESCAPED_UNICODE),
            'terms_hash' => $this->terms->hash($terms), 'accepted_at' => now(),
        ]);
        // Phase 4: freeze the commission for this booking and reserve it against the organization's credit limit
        // (lock order task → slot → worker → credit row). Over the limit, the whole booking rolls back (REQ-BIL-006).
        $quote = $this->commission->snapshot($a, $task);
        $this->credit->reserve($a, (int) $task->organization_id, $quote['computed_iqd']);
        $this->budgets->reserve($task, $a);   // Phase 5: agreed pay against every covering budget (REQ-CMP-003)
        $slot->update(['execution_status' => 'booked', 'current_assignment_id' => $a->id, 'held_by_offer_id' => null, 'lock_version' => $slot->lock_version + 1]);
        $booked = $task->booked_count + 1;
        DB::table('tasks')->where('id', $task->id)->update([
            'booked_count' => $booked,
            'posting_status' => $booked >= $task->required_workers ? 'filled' : $task->posting_status,
            'updated_at' => now(),
        ]);
        $task->booked_count = $booked;
        $this->event($task->id, $worker->id, 'booked', null);
        $this->audit->record('booking.created', $a, null, ['task' => $task->ulid, 'slot' => $slot->slot_no, 'method' => $method]);
        $this->notifyRequester($task, 'booking.created', ['task_id' => $task->ulid, 'assignment_id' => $a->ulid], "booking:{$a->ulid}");

        return $a;
    }

    /** Holds the first open slot for one worker via an offer. */
    private function hold(Task $task, WorkerProfile $worker, string $kind, int $minutes, ?OrganizationMembership $by): Offer
    {
        $offer = $this->withRetry(function () use ($task, $worker, $kind, $minutes, $by) {
            $locked = $this->lockOpenTask($task->id);
            if (Assignment::where(['task_id' => $locked->id, 'worker_profile_id' => $worker->id, 'status' => 'active'])->exists()) {
                throw DomainError::make('booking.already_booked', 409);
            }
            $slot = TaskSlot::where(['task_id' => $locked->id, 'execution_status' => 'open'])->orderBy('slot_no')->lockForUpdate()->first();
            if (! $slot) {
                throw DomainError::make('booking.full', 409);
            }
            try {
                $offer = Offer::create([
                    'task_id' => $locked->id, 'task_slot_id' => $slot->id, 'worker_profile_id' => $worker->id, 'kind' => $kind,
                    'status' => 'pending', 'expires_at' => Carbon::now()->addMinutes($minutes), 'created_by_membership_id' => $by?->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw DomainError::make('offer.already_pending', 409);
            }
            $slot->update(['execution_status' => 'held', 'held_by_offer_id' => $offer->id]);

            return $offer;
        });
        $this->notifyWorker($worker->id, 'booking', 'offer.received', ['task_id' => $task->ulid, 'offer_id' => $offer->ulid, 'kind' => $kind, 'expires_at' => $offer->expires_at->toIso8601String()], "offer:{$offer->ulid}");

        return $offer;
    }

    private function releaseHeldSlot(Offer $offer): void
    {
        $slot = TaskSlot::whereKey($offer->task_slot_id)->lockForUpdate()->first();
        if ($slot && $slot->execution_status === 'held' && $slot->held_by_offer_id === $offer->id) {
            $slot->update(['execution_status' => 'open', 'held_by_offer_id' => null]);
            $this->offerToWaitlist(Task::withoutGlobalScope('tenant')->find($offer->task_id));
        }
    }

    private function endAssignment(Task $task, Assignment $a, string $status, ?string $reason, bool $reopen = true): void
    {
        $a->update([
            'status' => $status, 'cancelled_at' => now(), 'cancel_reason' => $reason,
            'cancel_notice_minutes' => (int) now()->diffInMinutes($a->starts_at, false),
        ]);
        $this->event($task->id, $a->worker_profile_id, 'cancelled', null);
        $this->credit->release($a->id, $status);
        if (str_starts_with($status, 'cancelled_by_')) {
            $this->cancellations->record($a, substr($status, 13), $reason);
        }
        $this->budgets->release($a->id);   // after any compensation was moved to approved cost
        if (! $reopen) {
            return;
        }
        TaskSlot::whereKey($a->task_slot_id)->update(['execution_status' => 'open', 'current_assignment_id' => null]);
        DB::table('tasks')->where('id', $task->id)->update([
            'booked_count' => DB::raw('booked_count - 1'),
            'posting_status' => $task->posting_status === 'filled' ? 'published' : $task->posting_status,
            'updated_at' => now(),
        ]);
        $this->offerToWaitlist($task->fresh());
    }

    /** When a slot frees, the next waiting worker gets a timed hold (REQ-ASG-008). */
    private function offerToWaitlist(Task $task): void
    {
        $minutes = (int) $this->settings->get('booking.waitlist_hold_min');
        foreach (DB::table('waitlist_entries')->where(['task_id' => $task->id, 'status' => 'waiting'])->orderBy('created_at')->orderBy('id')->get() as $entry) {
            $worker = WorkerProfile::find($entry->worker_profile_id);
            if ($this->eligibility->reason($task, $worker) !== null) {
                continue;
            }
            $slot = TaskSlot::where(['task_id' => $task->id, 'execution_status' => 'open'])->orderBy('slot_no')->lockForUpdate()->first();
            if (! $slot) {
                return;
            }
            $offer = Offer::create([
                'task_id' => $task->id, 'task_slot_id' => $slot->id, 'worker_profile_id' => $worker->id, 'kind' => 'waitlist_hold',
                'status' => 'pending', 'expires_at' => now()->addMinutes($minutes),
            ]);
            $slot->update(['execution_status' => 'held', 'held_by_offer_id' => $offer->id]);
            DB::table('waitlist_entries')->where('id', $entry->id)->update(['status' => 'offered', 'updated_at' => now()]);
            $this->notifyWorker($worker->id, 'booking', 'offer.received', ['task_id' => $task->ulid, 'offer_id' => $offer->ulid, 'kind' => 'waitlist_hold', 'expires_at' => $offer->expires_at->toIso8601String()], "offer:{$offer->ulid}");

            return;
        }
    }

    private function withRetry(callable $fn): mixed
    {
        return DB::transaction($fn, 5);
    }

    private function event(int $taskId, int $workerId, string $event, ?float $score): void
    {
        DB::table('matching_events')->insert(['task_id' => $taskId, 'worker_profile_id' => $workerId, 'event' => $event, 'score' => $score, 'created_at' => now()]);
    }

    private function notifyWorker(int $workerProfileId, string $category, string $type, array $data, string $dedup): void
    {
        $userId = (int) DB::table('worker_profiles')->where('id', $workerProfileId)->value('user_id');
        DB::afterCommit(fn () => $this->notifier->notify($userId, $category, $type, $data, $dedup));
    }

    /** Requester side: the task creator is notified (team routing rules arrive with campaigns in Phase 5). */
    private function notifyRequester(Task $task, string $type, array $data, string $dedup): void
    {
        $userId = (int) DB::table('organization_memberships')->where('id', $task->created_by_membership_id)->value('user_id');
        DB::afterCommit(fn () => $this->notifier->notify($userId, 'booking', $type, $data, $dedup));
    }
}
