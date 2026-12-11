# Phase 5 Report — Enterprise

**Date:** 2026-12-11 · **Status:** Complete in code, awaiting owner review · **Repository:** local only (OD-03, owner chose "not now")

## What was built

### Backend (new `Enterprise` module)
- **Budgets:** optional budgets per organization, branch, region, brand or campaign, for a date period, with `block` or `warn` enforcement. Figures: allocated, reserved, approved, paid, released, committed, available. Every move between buckets is a ledger row written exactly once (unique per budget, source and target bucket). Publishing checks pay × open places; each booking reserves its pay; approval moves reserved to approved (plus overtime); a late-cancellation compensation is charged; worker confirmation of payment moves it to paid; cancellations, no-shows and rejections release it. An allocation can never be lowered below what is already committed. Budgets count the worker's labour only; commission stays on the credit limit (ADR-038).
- **Approval engine:** workflows with conditions (amount, branch, campaign, brand, service type), priority and on/off switch; sequential steps, each `any` or `all`, approvers by role (organization-wide or by branch/region grant) or named members, per-step minimum amount and expiry. The requester can never approve their own request. Delegations let a member act for another for a period. Approve, reject (final), return for changes, cancel by the requester, bulk approve. An overdue step escalates once and then expires. A task that needs approval stays `internal_approval_pending` and publishes automatically after the last approval (credit and budget are checked again then).
- **Product catalog:** brands, categories, products (SKU, barcode, reference price, packaging, unit, instructions, image, planogram). Tasks can name a brand and products. Public read API `/public/products` with scoped, revocable per-organization API keys (secret shown once, stored hashed), rate limited.
- **Excel / CSV import:** tasks and products, dry run with row and column errors, all-or-nothing real import, 1,000 rows, downloadable templates, history. Built-in reader, no network entities (ADR-043).
- **Campaigns:** description, brand, KPI targets, list and detail with progress.
- **Reports:** fill rate, time to fill, completion, no-show, cancellation, repeat booking, active workers, GMV, worker earnings, dispute rate, coverage, commission, collection rate, outstanding commission; the platform view adds revenue, active companies and retailers, and retention. Filters: date, governorate, branch, brand, campaign, service type. Trend and breakdown. Export as CSV (Excel) or printable page (PDF from the browser) behind signed links. A daily summary table is refreshed hourly. KPIs that need data RafGo does not collect yet (CAC, contribution margin, shelf availability, stock-out, planogram and price compliance) are shown as unavailable with the reason, never estimated.
- 182 API routes, all in OpenAPI 0.6.0.

### Business web
Approval center (inbox, mine, all; bulk approve; delegation), approval detail with history, workflow editor, budgets with a meter and ledger, catalog with brands, products and API keys, task import and product import with dry run, campaigns, reports. Task creation gains brand and products; task detail shows the approval banner.

### Admin web
Platform reports by company, with the same filters and exports.

### Worker / business mobile app
Approval screen for business members: approve, return, reject, approve all.

## Test results (run on 2026-12-11)
| Check | Result |
|---|---|
| Backend PHPUnit on MySQL 8.4 | **115 / 115 passed**, 2,772 assertions (11 new Phase 5 tests) |
| Concurrency on real MySQL | 6 / 6. New: parallel bookings against a blocking budget that fits 2 → exactly 2 |
| Pint · OpenAPI lint | Pass · valid |
| Web: typecheck / vitest / build | 0 errors · 7 / 7 · both apps built |
| Browser smoke | business all steps (new: budget, workflow + bulk approval, catalog import, task import check, campaign, reports), admin all steps (new: platform reports), 0 console errors |
| Flutter analyze / test | No issues · 11 / 11 (new: approvals screen) |

## Bugs found and fixed
1. Pay fields used a 250 IQD step, so the browser refused valid amounts such as 25,000 (found by the browser test). All money fields now accept any whole IQD.
2. The mobile app was missing the "Cancel" and "Confirm" texts used by dialogs since Phase 4.
3. Delegation times were sent in UTC instead of local time.

## Decisions taken (recommended answers, can be changed)
Technical decisions ADR-038…ADR-045 in `DECISION_LOG.md`.

## Needs the owner (unchanged, not blocking development)
- **OD-19** legal entity details for invoices.
- **OD-24** commission rate (15% still proposed).

## Not done in this phase (moved forward)
- Barcode scanning in the mobile app (catalog stores barcodes; scanning comes with shelf-audit work).
- Shelf-audit KPIs wait for field data from templates.
