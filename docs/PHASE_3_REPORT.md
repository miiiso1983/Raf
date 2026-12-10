# Phase 3 Report — Field Operations

**Date:** 2026-12-11 · **Status:** Complete in code, awaiting owner review · **Repository:** local only (OD-03, owner chose "not now")

## What was built

### Backend (new `FieldOps` module)
- **Attendance:** GPS check-in inside the task geofence (`distance − accuracy ≤ radius`, accuracy limit from settings), check-in window that opens before the start time, and clear reasons when refused (too early, too late, weak GPS, outside the site with the distance). Fallbacks: a rotating QR code shown by the requester (HMAC, 30-second windows), and supervisor check-in by the requester. Tasks can require site approval before work starts.
- **Risk signals:** refused or suspicious events (outside geofence, weak GPS, duplicate or very similar photos) are recorded even when the request itself is rejected, and the requester sees them on the review screen.
- **Work templates (SOP):** 12 platform templates (merchandising, inventory audit, price monitoring, expiry audit, competitor analysis, planogram audit, availability, promotion, mystery shopper, market survey, POSM audit, new product launch). Organizations copy and edit them; published versions are immutable and the version is frozen onto each booking.
- **Forms:** 12 field types (text, number, currency, yes/no, choices, date, time, photo with min/max, rating, checklist, barcode) with conditional visibility and rule-based alerts (for example "shelf is empty"). Drafts autosave; submit validates on the server and returns errors per field.
- **Photo evidence:** private storage, SHA-256 and perceptual hash (dHash); exact and near duplicates raise signals; files are served only through signed links valid for 5 minutes; uploads are idempotent per client id.
- **Review:** approve, request correction (bounded rounds and resubmission window), reject; optimistic versioning prevents two reviewers deciding at once; a reviewer cannot review their own work. Auto-approval after the review window unless a dispute or risk hold is open.
- **Extensions:** either side proposes extra time; the other side accepts or declines; accepting checks the worker's schedule for conflicts.
- **No-shows and cancellations:** no-show after the grace period (requester can confirm or reverse), cancellation buckets (early / late / very late / after arrival) recorded for reliability. No money is moved.
- Sweepers run from the existing every-minute scheduler. 111 API routes, all in OpenAPI 0.4.0.

### Business web
- Work review page: photos, answers, alerts, risk signals, attendance and timeline; approve, request correction with items, reject; site approval, supervisor check-in, no-show confirm/reverse, extensions.
- Work templates: list, copy a platform template, field editor, publish.
- Task detail: rotating check-in QR code, progress per worker, link to each worker's work. Task creation: choose a template and require site approval.

### Worker mobile app
- Work screen: check-in by GPS with QR scan fallback, the template form with conditional fields, camera photos, autosaved drafts, submit with field errors, extension accept/decline, correction notes.
- **Offline:** photos, drafts and check-ins are kept in a local outbox file and sent when the connection returns; a banner shows how many are waiting, with a retry button.

## Test results (run on 2026-12-11)
| Check | Result |
|---|---|
| Backend PHPUnit on MySQL 8.4 | **91 / 91 passed**, 1,721 assertions (18 new Phase 3 tests) |
| Pint · OpenAPI lint | Pass · valid |
| Web: typecheck / vitest / build | 0 errors · 7 / 7 · both apps built |
| Browser smoke, business + admin web | business 13 / 13 (new: field work end to end with a real worker check-in and photos; work templates), admin 6 / 6, 0 console errors |
| Flutter analyze / test | No issues · 8 / 8 passed (new: QR fallback, offline photo then sync, field error, submit) |

## Bugs found and fixed
1. The review page showed the raw alert key instead of its message; alert messages now travel with the alert.
2. Risk signals were lost when a check-in was refused (the transaction rolled back); they are now saved after the rollback.
3. Mobile: several context-after-await warnings fixed with mounted checks.
4. npm audit flagged vitest's dependency; vitest upgraded, 0 vulnerabilities.

## Decisions taken (recommended answers, can be changed)
See `DECISION_LOG.md` ADR-023…ADR-029. Main ones: execution and review state live on the task slot; QR codes rotate every 30 s; near-duplicate photo threshold is 6 bits of dHash; the offline store is an outbox file instead of Drift + SQLCipher for now.

## Not done in this phase (moved forward)
- Template field types video, signature, location and repeat groups.
- Ratings and the dispute center → Phase 6 per the roadmap. Excel import and campaign screens → Phase 5.
- OTP fallback for check-in, continuous location sampling, device integrity checks.
- Encrypted offline store (SQLCipher) before the pilot.
- Real device builds (Android / iOS SDKs are not in the build environment).

## Next: Phase 4 — Financial operations
Receivables per worker, direct payment recording by the requester and receipt confirmation by the worker, platform commission and invoices. No wallet, no transfers.
