# RafGo — Task Lifecycle and State Machines

Version 0.1 · Phase 0 · Implements MDP §13, §14, §16, §17, §18, §30.

## 1. Why several state machines

MDP §13 lists one long list of states but also requires separating **execution**, **approval**, **financial** and **dispute** status. RafGo therefore models:

| Level | Entity | Field | Purpose |
|---|---|---|---|
| Task (posting) | `tasks.status` | `posting_status` | Draft → approval → published → filled/closed |
| Slot execution | `task_slots.execution_status` | per worker | Assigned → check-in → in progress → submitted |
| Slot review | `task_slots.review_status` | per worker | Under review → correction → approved/rejected |
| Slot finance | `worker_receivables.status` | per worker | Payment pending → recorded → confirmed/paid |
| Dispute | `disputes.status` + `task_slots.dispute_flag` | overlay | Open dispute freezes review/finance progress |

The task-level "display status" shown in the UI is **derived** (aggregate of its slots). Every transition on any machine inserts a row into `task_state_transitions` (`dimension`, `from`, `to`, `actor_user_id`, `actor_type` [user/system/admin], `reason_code`, `note`, `evidence_ids`, `server_time`, `request_id`). Rows are never updated or deleted.

Mapping MDP §13 states → machine:

| MDP state | Machine.state |
|---|---|
| Draft | posting.draft |
| Internal Approval Pending | posting.internal_approval_pending |
| Published / Applications Open | posting.published (+ `accepting = instant|applications|direct`) |
| Assigned | execution.assigned |
| Check-In Pending | execution.check_in_pending (window open) |
| Arrived | execution.arrived |
| Start Approval Pending | execution.start_approval_pending |
| In Progress | execution.in_progress |
| Submitted | execution.submitted |
| Under Review | review.under_review |
| Correction Requested | review.correction_requested |
| Approved | review.approved |
| Payment Pending | finance.payment_pending |
| Payment Recorded | finance.payment_recorded |
| Receipt Confirmation Pending | finance.receipt_confirmation_pending |
| Partially Paid | finance.partially_paid |
| Paid | finance.paid |
| Closed | posting.closed / slot closed when finance=paid & no dispute |
| Cancelled | posting.cancelled / execution.cancelled |
| Expired | posting.expired / offer/hold expired |
| No Show | execution.no_show |
| Interrupted | execution.interrupted |
| Disputed | dispute overlay |
| Rejected | review.rejected (also posting.rejected for internal approval) |

## 2. Posting machine (task)

```mermaid
stateDiagram-v2
  [*] --> draft
  draft --> internal_approval_pending: submit [approval required]
  draft --> published: publish [no approval, org verified, budget+credit reserved]
  internal_approval_pending --> draft: returned for correction
  internal_approval_pending --> rejected: rejected
  internal_approval_pending --> published: all approvals done [budget+credit reserved]
  published --> filled: booked_count == required_workers
  filled --> published: slot released (cancel/no-show) before start
  published --> expired: start time reached with 0 bookings
  published --> cancelled: requester cancels
  filled --> cancelled: requester cancels (cancellation policy applies per slot)
  published --> in_execution: start time reached with ≥1 booking
  filled --> in_execution: start time reached
  in_execution --> completed: all slots terminal in execution
  completed --> closed: all slots closed (approved+paid or terminal)
  rejected --> [*]
  expired --> [*]
  cancelled --> [*]
  closed --> [*]
```

Guards: publish requires `organization.verification_status = verified`, credit check (REQ-BIL-006), budget check, start in future, required fields complete.

## 3. Slot execution machine

```mermaid
stateDiagram-v2
  [*] --> open
  open --> held: application selected / offer sent / waitlist hold
  held --> open: hold expired / declined
  open --> assigned: instant booking
  held --> assigned: worker accepts
  assigned --> open: worker cancels (policy) / requester cancels slot
  assigned --> check_in_pending: now >= start - early_checkin_window
  check_in_pending --> arrived: check-in valid (GPS / QR / OTP / supervisor)
  check_in_pending --> no_show: now > start + no_show_grace and no check-in
  arrived --> start_approval_pending: site approval required
  arrived --> in_progress: no site approval required
  start_approval_pending --> in_progress: site approver confirms
  in_progress --> interrupted: emergency / site closed / safety
  interrupted --> in_progress: resumed
  interrupted --> submitted: partial submission allowed by requester
  in_progress --> submitted: mandatory evidence + fields complete
  submitted --> in_progress: correction requested (returns to worker)
  no_show --> assigned: no-show reversed (dispute decision / site error)
  submitted --> [*]
```

Notes
- `start_approval_pending` time is attributed to the site (REQ-ATT-006).
- `no_show` is provisional until confirmed by requester/site or after policy window; worker may contest (dispute type attendance).
- `cancelled` slot rows keep history; a new `assignment` row is created for a replacement; the slot returns to `open`.

## 4. Slot review machine

```mermaid
stateDiagram-v2
  [*] --> not_submitted
  not_submitted --> under_review: execution.submitted
  under_review --> approved: reviewer approves
  under_review --> approved: auto-approval timer expires [evidence ok, fields ok, no open dispute, no risk hold]
  under_review --> correction_requested: reviewer requests correction [rounds < max]
  correction_requested --> under_review: worker resubmits
  correction_requested --> rejected_pending_confirmation: worker did not resubmit in window (R-REV-4)
  rejected_pending_confirmation --> rejected: confirmation period ends, no dispute
  rejected_pending_confirmation --> under_review: worker disputes / resubmits late with requester consent
  under_review --> rejected: reviewer rejects with reason
  rejected --> under_review: dispute decision overturns
  approved --> [*]
```

Rule R-REV-4: if the **worker** does not respond to a correction within the window, the slot goes to `rejected_pending_confirmation` only after an admin-configurable period and is disputable; it is **not** auto-approved. If the **requester** does not act on a resubmission within its window, auto-approval applies.

Race safety: approval uses `UPDATE task_slots SET review_status='approved', review_version=review_version+1 WHERE id=? AND review_status='under_review' AND review_version=?`; 0 rows = someone else won → return current state (idempotent outcome). The auto-approval job uses the same statement.

Side effects of `approved` (same transaction, exactly once, guarded by unique keys):
1. `worker_receivables` row (unique `task_slot_id`).
2. `commission_records` row (unique `task_slot_id, kind='task'`).
3. Budget entry `reserved → approved_cost`.
4. Reliability event `completed`.

## 5. Finance machine (worker receivable)

```mermaid
stateDiagram-v2
  [*] --> payment_pending: slot approved
  payment_pending --> payment_recorded: requester records full payment
  payment_pending --> partially_paid: requester records partial payment
  partially_paid --> payment_recorded: remaining recorded
  payment_recorded --> receipt_confirmation_pending: notify worker
  receipt_confirmation_pending --> paid: worker confirms full receipt
  receipt_confirmation_pending --> partially_paid: worker confirms partial
  receipt_confirmation_pending --> disputed: worker disputes
  partially_paid --> disputed: either party disputes
  disputed --> payment_pending: decision: amount still owed
  disputed --> paid: decision: settled
  receipt_confirmation_pending --> paid: auto-confirm after N days (only if OD-10 approves, default OFF)
  paid --> closed
```

`overdue` is a flag (`due_at < now AND outstanding > 0`) not a state. Payments and confirmations are append-only rows; statuses are recomputed from sums inside a transaction.

## 6. Dispute overlay

```mermaid
stateDiagram-v2
  [*] --> opened
  opened --> evidence_collection
  evidence_collection --> awaiting_clarification
  awaiting_clarification --> assigned
  evidence_collection --> assigned
  assigned --> under_review
  under_review --> decided
  decided --> enforcement
  enforcement --> closed
  closed --> appealed: appeal allowed & within window
  appealed --> under_review
  opened --> withdrawn
  withdrawn --> [*]
  closed --> [*]
```

While a dispute on a slot is open: auto-approval paused, overdue flag paused for disputed amount, rating reveal paused for that pair (rating appeals only).

## 7. Timers (all policy values)

| Timer | Default | Key |
|---|---|---|
| Early check-in window | 15 min | `attendance.early_checkin_min` |
| No-show grace | 30 min **[PROPOSED]** | `attendance.no_show_grace_min` |
| Site approval SLA (escalate) | 15 min **[PROPOSED]** | `attendance.site_approval_sla_min` |
| Review window (auto-approve) | 24 h | `review.auto_approve_hours` |
| Correction rounds max | 2 **[PROPOSED]** | `review.max_correction_rounds` |
| Resubmission review window | 12 h **[PROPOSED]** | `review.resubmission_window_hours` |
| Offer (direct) expiry | 2 h **[PROPOSED]** | `booking.offer_expiry_min` |
| Waitlist hold | 10 min **[PROPOSED]** | `booking.waitlist_hold_min` |
| Rating window | 7 days **[PROPOSED]** | `ratings.window_days` |

## 8. Testing

Each machine has: (a) exhaustive transition table test — every (state, event) pair asserted allowed/denied; (b) property test that history is append-only; (c) concurrency tests for approve vs auto-approve, cancel vs check-in, two accepts for one slot.
