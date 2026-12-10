# RafGo — Financial Rules

Version 0.1 · Phase 0 · MDP §4, §18, §19, §20, §21, §45.

> RafGo is a **tracking, commission and invoicing system**, not a payment platform. No code path may move, hold or transfer user money. Feature flags `wallet` and `money_transfer` are false and there is no implementation behind them.

## 1. Two separate ledgers

| Ledger | Parties | Money flows through RafGo? | Tables |
|---|---|---|---|
| **Worker receivables** (off-platform wages, "GMV") | Requester → Worker | No, recorded only | worker_receivables, receivable_lines, direct_payment_records, payment_confirmations |
| **Platform revenue** | Payer org → RafGo | Yes, via RafGo's own bank/cash, recorded by RafGo finance | commission_records, invoices, invoice_lines, credit_notes, platform_collections, collection_allocations |

Reports never sum the two (REQ-BIL-009).

## 2. Money representation

- Currency IQD. Iraqi dinar has no circulating subunit → store **whole IQD in `BIGINT`** (`*_iqd`). `currency CHAR(3)` kept for future multi-currency.
- Percentages `DECIMAL(9,4)`; computation in PHP via `brick/money` / `brick/math` `BigDecimal` with explicit rounding mode; never `float`.
- Rounding of commission: HALF_UP to 1 IQD **[PROPOSED]** (OD-08 asks whether to round to 250 IQD, the smallest practical note).
- Display: Arabic `١٢٬٥٠٠ د.ع` or Western digits per user preference (OD-17), English `IQD 12,500`; tabular numerals.
- Architecture test forbids `float`/`double` types and `(float)` casts inside `Receivables`, `Commission`, `Billing`, `Budgets` modules.

## 3. Lifecycle and exactly-once creation

| Trigger | Creates | Uniqueness guard |
|---|---|---|
| Booking confirmed | commission_snapshot, credit_reservation, budget entry (reserved) | `assignment_id` unique on each |
| Slot approved (manual or auto) | worker_receivable (+ agreed line), commission_record(kind=task), budget entry reserved→approved, credit reservation → converted | `task_slot_id` unique on receivable; `(task_slot_id, kind, source_key)` on commission; `(budget_id, source, bucket_to)` |
| Extension approved & worked | receivable line overtime, commission_record(kind=overtime) | `(receivable_id, kind, source)` |
| Cancellation with compensation | receivable (if none) + line cancellation_compensation; commission per OD-07 | `cancellations.assignment_id` unique |
| Requester records payment | direct_payment_record | `(receivable_id, idempotency_key)` |
| Worker confirms | payment_confirmation | idempotency key |
| Month close | invoice + lines | `(organization_id, period, kind, seq)`, `invoice_lines.commission_record_id` unique |
| Collection | platform_collection + allocations | `idempotency_key` unique |

All of the above in a single DB transaction per trigger; events dispatched after commit.

## 4. Worker receivable rules

1. `total = Σ receivable_lines.amount`.
2. `recorded_paid = Σ direct_payment_records.amount (non-voided)`; `confirmed_paid = Σ confirmations.amount`.
3. Status derivation:
   - `confirmed_paid ≥ total` → `paid` → `closed` (if no dispute)
   - `recorded_paid ≥ total` and `confirmed_paid < total` → `receipt_confirmation_pending`
   - `0 < recorded_paid < total` or `0 < confirmed_paid < total` → `partially_paid`
   - else → `payment_pending`
   - any open dispute → `disputed` overlay
4. `overdue` flag daily: `due_at < now AND confirmed_paid < total AND NOT dispute_open`.
5. A recorded payment can be **voided** only by a new void record (with reason) before worker confirmation; after confirmation only via dispute decision.
6. Worker can confirm an amount different from recorded (partial) → mismatch auto-creates a "payment discrepancy" notice; disputes optional.
7. Recording more than outstanding is rejected (422).
8. Write-off (e.g., requester insolvent) only by platform Finance Manager + second approver; creates adjustment line, audited. Worker still sees history.

## 5. Due date computation (snapshot at booking, anchor at approval)

| Term | Due |
|---|---|
| Immediate | approval time + 2 h **[PROPOSED]** |
| End of day | 23:59 Asia/Baghdad of approval date |
| Weekly | next `finance.weekly_due_weekday` (default Thursday) 23:59 after approval |
| Biweekly | every other configured weekday, anchored on org's billing week start |
| Monthly | last day of approval month 23:59 (if approval in last 3 days → next month end **[PROPOSED]**) |
| Custom N days | approval date + N days 23:59 |

The worker sees the *rule* and an *estimated date* before booking (estimated from scheduled end + review window); the actual due date is fixed at approval. **Open question OD-18**: should due date anchor on scheduled end rather than approval so slow approval doesn't delay pay? (Recommend: anchor = min(approval, scheduled_end + review window).)

## 6. Commission engine

### 6.1 Rule resolution (highest precedence first)
1. **Exemption** matching org/retailer/service/promotion → 0.
2. **Promotional** rule active on booking date for the org or globally.
3. **Organization-specific** (requester org).
4. **Retailer-specific** (location's owner org, if requester is a retailer or for retail-site deals).
5. **Service-based** (service_type).
6. **Volume-based** tier for org based on approved slots in trailing 30 days at booking time.
7. **Platform default** (percentage 15% **[PROPOSED]**, or fixed).
Ties: lowest resulting commission wins (customer-favourable) **[PROPOSED]**.

### 6.2 Payer model split
- `requester`: requester_share = commission, worker_share = 0. **Active.**
- `worker`: worker_share = commission. Disabled.
- `shared`: worker_share = commission × worker_share_pct. Disabled.
Changing payer model is a platform setting change requiring two-person approval and owner sign-off; applies to bookings created after effective time only.

### 6.3 Snapshot
At booking, store rule ids, payer model, rate/fixed, base, computed amount in `commission_snapshots`. At approval the commission_record uses the snapshot (base may increase only via approved extensions, which create separate records).

### 6.4 Adjustments
Corrections via new commission_records with `reverses_id` (negative amount) and, if already invoiced, via credit note — never editing issued lines.

## 7. Monthly invoicing

- Period = calendar month in Asia/Baghdad. Job runs on the 1st at 02:00 for previous month; manual re-run allowed, idempotent.
- One **regular** invoice per payer org per period containing all earned, uninvoiced commission records with `earned_at` in period. Late-arriving records (e.g. disputes resolved later) go to next period's invoice as "prior period" lines.
- Numbering: `RG-INV-YYYYMM-NNNNNN` from a gap-free sequence table locked `FOR UPDATE`.
- Issued invoices are immutable; corrections via credit notes (`RG-CN-…`) or supplementary invoices.
- Invoice PDF in Arabic and English with platform legal entity data (OD-19 legal entity details).
- Tax: fields exist; disabled until OD-09.

## 8. Collections and AR

- Finance records collections (cash, bank transfer, cheque, mobile wallet to RafGo's account) with reference & proof; allocate to oldest invoice first by default or manually.
- Aging buckets 0–30, 31–60, 61–90, 90+ days past due.
- Customer statement (PDF/Excel) per org per date range.

## 9. Credit limits

```
exposure = Σ unpaid issued invoices
         + Σ earned uninvoiced commission
         + Σ reserved commission on active bookings (credit_reservations.reserved)
available = limit − exposure
```
- Checks at publish (reserve for required_workers × estimated commission) and at each booking confirmation (reserve actual). Insufficient → publish/confirm blocked with a clear message; existing bookings, approvals, payments, collections still allowed.
- Release reservation on cancellation, expiry, slot unfilled at start; convert at approval.
- Concurrency: credit check + reservation in same transaction with `SELECT … FOR UPDATE` on `credit_limits` row.

## 10. Budgets (optional per org)

Bucket ledger via `budget_entries`:
```
publish:   +reserved (required × pay)        [if org enables budget_at_publish]
booking:   reserve per slot (replace publish estimate)
approval:  reserved → approved_cost
paid (worker confirmed): approved_cost → paid_cost
cancel/expire: reserved → released
available = allocated − reserved − approved_cost − paid_cost
```
Each transition is one entry with unique `(budget_id, source_type, source_id, bucket_to)` → impossible to double count (AT-40).

## 11. Audit and immutability

All financial tables are append-only (📜 in ERD) except derived status/total columns on `worker_receivables`, `invoices` (status, paid_iqd), `credit_reservations.status`, which are recomputed from append-only children inside transactions and audit-logged.

## 12. Mandatory financial tests (subset of TEST_PLAN)

AT-30 … AT-40; plus property tests: Σ invoice lines = Σ commission records invoiced; receivable totals = Σ lines; no float in money modules; rerun billing twice → same counts; concurrent payment records with same idempotency key → one row.
