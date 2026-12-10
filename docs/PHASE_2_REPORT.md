# Phase 2 Report — Task Marketplace

**Date:** 2026-12-11 · **Status:** Complete in code, awaiting owner review · **Repository:** local only (OD-03, owner chose "not now")

## What was built

### Backend (Laravel 13, MySQL 8.4)
- **Task engine** (`Marketplace` module): single, group, urgent, route (ordered stops), recurring occurrences and campaign items in one `tasks` table. Drafts, publish (organization must be verified; booking cutoff enforced), duplicate, edit with lock on pay/time after the first booking, cancel with reason. A task's maximum length is 24 hours.
- **Recurring schedules:** weekly weekdays + times + date range; occurrences generated within `tasks.recurring_horizon_days` in Baghdad time; optional auto-publish; editing updates only future unbooked occurrences; stop cancels future unbooked ones.
- **Assignment methods:** instant booking, applications with requester selection (selection becomes a time-limited offer), direct offers, waitlist with automatic offers when a place frees.
- **Terms snapshot:** the worker sees the exact terms and their SHA-256 hash; booking must send the same hash, otherwise `booking.terms_changed`. The accepted terms are stored per assignment. Terms state that money moves directly between the parties (no wallet, no escrow).
- **Concurrency:** booking locks task → slot → worker in a fixed order; generated unique keys guarantee at most one active assignment per slot and per task/worker; a CHECK constraint keeps `booked_count ≤ required_workers`; schedule conflicts include the travel buffer.
- **Eligibility & matching:** server-side reasons (not verified, not accepting, too late, skills, experience, rating with new-worker allowance, distance, conflict of interest). Match score combines distance, skills, availability, rating (neutral prior for new workers), reliability, experience and training using weights from settings.
- **Notification waves:** favorites first, then widening distance waves from `matching.waves` (faster for urgent tasks), deduplicated; worker feed sorted eligible → urgent → score.
- **Notifications module:** in-app notification center with dedup keys, push delivery records (log sender until FCM is configured), per-category preferences where booking and account notices cannot be turned off.
- **Scheduler:** `rafgo:marketplace:tick` every minute (expire offers, move tasks to expired / in execution, send waves) and `rafgo:tasks:generate-recurring` hourly.
- **Favorites:** an organization can add a worker only after that worker has worked for it.
- 88 API routes, all in OpenAPI 0.3.0 (enforced by test).

### Business web
New screens: task list with filters, task creation (branch or coordinates, weekly repeat, assignment method, payment term, skills, urgent), task detail (booked workers with phone after booking, slot status, pending offers with revoke, ranked applicants with select / reject, direct offer to favorites, publish, duplicate, cancel with reason), recurring schedules, favorite workers, notifications.

### Worker mobile app
New tabs: nearby tasks (eligible first, reason shown when not eligible), task detail with terms and an "I accept the terms" step before booking or applying, waitlist, my work (offers to accept / decline, bookings with cancel), notifications. Booking requests carry the terms hash and an Idempotency-Key that is reused on retry.

## Test results (run on 2026-12-11)
| Check | Result |
|---|---|
| Backend PHPUnit on MySQL 8.4 | **73 / 73 passed**, 1,234 assertions (Phase 1 + Phase 2) |
| Concurrency on real MySQL with a 24-worker PHP server and parallel HTTP | 3 / 3 passed, repeated 4 times: 50 workers for 5 places → exactly 5 bookings; 10 parallel requests from one worker → 1 booking; 8 overlapping tasks at once → 1 booking; no 5xx |
| Pint · OpenAPI lint | Pass · valid, 0 warnings |
| Web: typecheck / vitest / build | 0 errors · 7 / 7 · both apps built |
| Browser smoke, business + admin web | business 11 / 11 (3 new task steps), admin 6 / 6, 0 console errors |
| Flutter analyze / test | No issues · 7 / 7 passed (new: feed → terms → book with hash and Idempotency-Key) |
| RTM | 49 implemented + tested, 17 tested, 4 implemented, 115 specified |

## Bugs found and fixed during the phase
1. **Overlapping bookings under real concurrency** (found by the new concurrency test): one worker could book 5 overlapping tasks at the same moment because the conflict check used a snapshot read taken before waiting for the worker lock. The checks are now locking reads; the test passes repeatedly.
2. **Task creation from the web form failed** when optional requirements were sent as empty (found by the browser smoke test). Empty values now mean "no requirement"; a regression test was added.
3. Recurring schedules generated no occurrences on creation; offers' foreign keys conflicted with MySQL generated columns; rebooking the same task returned the wrong error. All fixed with tests.
4. Mobile: a state update returned a Future (caught by the new widget test) and was fixed in all worker screens.

## Decisions taken (recommended answers, can be changed)
- Booking closes `booking.cutoff_before_start_min` = 30 minutes before start (setting, marked proposed).
- Cancellation policy stored as a proposed setting: worker reliability impact by notice (24 h / 2 h / less), requester compensation percentages 0 / 25 / 50 for information only; RafGo does not collect or move money.
- Favorites require at least one past or active booking with that organization.
- Times are entered and shown in Baghdad time (UTC+3).

## Not done in this phase (moved forward)
- Excel bulk import and saved templates (REQ-TSK-003) → Phase 3 backlog.
- Campaign screens in business web (API is ready) and a calendar view → Phase 3.
- Real push delivery (FCM) and SMS → need provider accounts (OD-05).
- Android / iOS builds → need SDKs and signing; not available in the build environment.

## Next: Phase 3 — Field operations
Check-in / check-out with location, task checklists and photo evidence, requester review and approval, correction requests, completion and ratings.
