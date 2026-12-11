# Phase 4 Report — Financial Operations

**Date:** 2026-12-11 · **Status:** Complete in code, awaiting owner review · **Repository:** local only (OD-03, owner chose "not now")

RafGo stays a tracking, commission and invoicing system. No code path holds, moves or transfers user money; worker pay is settled directly between the requester and the worker, and RafGo only records it.

## What was built

### Backend (new `Finance` module)
- **Worker receivables:** approving work (by the requester or automatically) creates exactly one receivable per booking inside the same transaction, with separate lines for the agreed pay and each accepted extension (overtime). A late requester cancellation creates a compensation receivable. The due date follows the payment term frozen at booking (immediate, end of day, weekly, biweekly, monthly, custom days) in Baghdad time.
- **Direct payment records:** the requester records what they paid (amount, method, date, reference). Partial payments are allowed; recording more than is outstanding is refused; each record is idempotent. A record can be cancelled only before the worker confirms it.
- **Receipt confirmation:** only the worker's confirmation makes a receivable paid. The worker can confirm all, confirm part (the requester is notified of the difference), or say nothing was received, and can open a payment dispute.
- **Disputes and write-offs:** finance staff resolve payment disputes with an optional adjustment. A write-off needs a second finance user to approve it.
- **Overdue:** a daily job flags receivables past their due date (not while disputed) and notifies both parties once.
- **Commission engine:** rule types organization, promotional (with an end date), service, outlet, volume tiers and exemption, plus the platform default (15%, still a proposed value). Precedence is fixed; within one class the lowest amount wins. Rules start as drafts and a second finance user activates them. The result is frozen per booking, so later rule changes never touch earlier bookings. Commission is earned at approval. All money is whole IQD with exact decimal maths (no floating point, enforced by a test).
- **Credit limits:** exposure = unpaid invoices + uninvoiced commission + commission reserved for open bookings. Over the limit, publishing and/or booking are blocked per the organization's policy; approvals, payments and collections always continue. Reservations are released on cancellation, rejection and no-show.
- **Invoicing:** one invoice per organization per month, numbered `RG-INV-YYYYMM-NNNNNN` without gaps, issued automatically on the 1st at 02:00 for the previous month. Running it again never duplicates invoices or lines. Issued invoices are never edited; corrections are credit notes (`RG-CN-…`). Tax fields exist but stay off until legal advice (OD-09).
- **Collections and ageing:** finance records money received from organizations, applied to the oldest invoice first or as directed. Ageing buckets: not due, 0–30, 31–60, 61–90, 90+. Customer statements with opening and closing balances.
- **Documents:** printable invoice page in Arabic (right-to-left) or English that the browser saves as PDF, and a statement CSV that Excel opens with Arabic intact, both behind 5-minute signed links.
- 145 API routes, all in OpenAPI 0.5.0.

### Business web
- **Worker receivables:** totals (still owed, overdue), filters, detail with breakdown, record a payment, cancel an unconfirmed record, and the worker's answer for each payment.
- **Invoices & credit:** available credit and what uses it, invoice list and detail with print, statement with CSV download.

### Admin web (new Finance area)
Overview with worker wages and platform revenue shown side by side and never added together, billing run, ageing; invoices with credit notes and collection recording; commission rules (draft → second user activates → retire); credit limits; payment disputes, overdue receivables and two-person write-offs.

### Worker mobile app
New **Earnings** tab: what each organization owes me, payments waiting for my confirmation, confirm all / part / not received, open a dispute. A note explains that RafGo never holds the money.

## Test results (run on 2026-12-11)
| Check | Result |
|---|---|
| Backend PHPUnit on MySQL 8.4 | **104 / 104 passed**, 2,295 assertions (13 new Phase 4 tests) |
| Concurrency on real MySQL (parallel HTTP / parallel processes) | 5 / 5, repeated 3 times. New: 10 bookings racing for a credit limit that fits 3 → exactly 3; 6 billing runs at once → 3 invoices, 6 lines, numbers 000001–000003 |
| Pint · OpenAPI lint | Pass · valid |
| Web: typecheck / vitest / build | 0 errors · 7 / 7 · both apps built |
| Browser smoke | business 14 / 14 (new: record payment → worker confirms → paid; credit and statement), admin 7 / 7 (new: finance), 0 console errors |
| Flutter analyze / test | No issues · 10 / 10 (new: confirm receipt, partial amount, dispute) |

## Bugs found and fixed
1. **Credit limit could be exceeded under concurrency** (found by the new concurrency test): the exposure sums were read from a snapshot taken before waiting for the lock, so parallel bookings each saw the old total. The sums are now locking reads, and bookings take the organization's credit lock before the worker lock. The test now passes repeatedly.
2. **Parallel billing runs deadlocked** (found by the new parallel billing test) on creating the invoice number row; the row is now created before the transaction.
3. A worker confirming "I received everything" without naming a payment left the requester's record looking unconfirmed; it now settles the oldest open record.

## Decisions taken (recommended answers, can be changed)
- OD-07: no commission on cancellation compensation.
- OD-08: commission rounded half-up to 1 IQD (setting `commission.rounding` can switch to 250 IQD).
- OD-09: tax off until counsel advises.
- OD-10: no automatic receipt confirmation; reminders instead.
- OD-18: due date anchored on the earlier of approval and scheduled end + review window, so slow approval never delays pay.
- Technical decisions ADR-030…ADR-037 in `DECISION_LOG.md`.

## Needs the owner
- **OD-19 legal entity details** for invoices (registered name, registration number, tax ID, address, bank details). Invoices currently print a placeholder.
- **OD-24 commission rate:** 15% is still a proposed value.

## Not done in this phase (moved forward)
- Budgets and approval workflows → Phase 5.
- Full Dispute Center (evidence, messages, appeals) → Phase 6; Phase 4 covers payment disputes only.
- Proof photo on payment records, emailing invoices, supplementary invoices, server-generated PDF files.
- Real push notifications (FCM) and SMS need provider accounts (OD-05).

## Next: Phase 5 — Enterprise
Campaign management, budgets, approval engine, product catalog, advanced reports, bulk imports.
