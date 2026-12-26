# Changelog

All notable changes follow [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and [SemVer](https://semver.org/).

## [Unreleased]

### Changed — Domain, 2026-12-12
- Release mobile builds default to `https://rafgoapp.com/api/v1`; the Cloudways deploy keeps `APP_URL` in `.env` in step with the GitHub variable; deployment guide covers connecting the GoDaddy domain.

### Added — Company home page (owner request), 2026-12-22
- Business web opens on "Today": who arrived, who is late or absent, places without a worker, work waiting for review (nearest deadline first) and overdue worker pay. Refreshes every minute. New endpoint `GET /organizations/{org}/today` (ADR-070).
- The company's details, verification and ratings moved from "Overview" to their own page, "Company profile" (`/o/{org}/company`).

### Added — Task filters and map (owner request), 2026-12-22
- Worker app: filter nearby tasks by pay, day, distance and work type; see them on a map; widen the distance in one tap when nothing is near (ADR-071).

### Added — Faster task creation on the business web (owner request), 2026-12-22
- The task form has three short steps with a review before saving; the place can be picked on a map or pasted from Google Maps; night shifts end on the next day (ADR-074).
- "Repeat last task" fills the form from the last posted task with a new date and offers it to the same worker after publishing. "Duplicate" on a task page opens the same form instead of a draft with the old date.
- API: `sort=newest` on the task list; governorates return the coordinates of their capitals.

### Added — Company payment record, 2026-12-22
- Workers see the company's rating, share of payments made on time and usual days to pay in the task list and before booking (REQ-RAT-004, ADR-072). Two new settings, added to seeded servers by a migration.

### Added — Task reminders, directions and "on my way" (ADR-075), 2026-12-22
- Worker reminders one day and two hours before a booking starts; both times are admin settings.
- Mobile: "Open directions" on the task and the booking, and "On my way" from three hours before the start. A reminder in the notification list opens its booking.
- Company web and mobile show when the worker left, and the person who created the task is notified once.

### Added — Shelf condition report (owner request), 2026-12-22
- Business web: availability and price compliance per store and per product, each store's visits with before/after photos, CSV export and a printable store page (ADR-073).
- "Shelf condition check" template whose questions repeat for every product on the task; organization templates can repeat a section too. Works in app versions already installed.
- The availability, stock-out, planogram and price KPIs on the reports page now show real numbers from approved work.
- Platform setting `reports.price_tolerance_pct` (default 0, proposed).

### Fixed — Task form map, 2026-12-22
- The map picture was blocked on business web pages opened or refreshed by their own address, because Nginx-only servers take the page's security policy from the Laravel route, not from `.htaccess`.

### Changed — Soft Field design system (ADR-076), 2026-12-13
- Design tokens: cool canvas, surface/container ramps for light and dark, status containers, card and button radii, soft shadow; contrast check extended to every new pair (all pass).
- Web (business and admin): borderless soft cards and tables, tinted status chips and banners, white floating sidebar, pill search, flat navy sign-in panel, Inter for English and numbers, reduced-motion support.
- Mobile: Material theme from the new tokens (soft cards, 16px buttons, accent-container navigation indicator, tonal chips and inputs), white highlight cards instead of the navy gradient, Inter bundled for English.

### Security
- league/commonmark 2.11.1 (published advisory).

### Added — Phase 7 (Production readiness), 2026-12-11
- Security: cross-tenant probe over all id routes, security headers and CSP, web/app token lifetimes and server-side idle timeouts (ADR-056), CSV injection guard, production CORS, production env template.
- Performance: per-request memo and batched lookups (feed 91→19 queries, task list 45→11), N+1 regression test, lookup indexes, query budget and k6 scripts.
- Operations: encrypted backup and verified restore scripts, production Dockerfiles and nginx configs, Deployment Guide 1.0, pilot readiness checklist, store preparation, UAT scenarios.
- Mobile: store app name, location/camera permissions and usage texts, release signing from key.properties.

### Fixed — Phase 7
- Evidence photos blocked across hosts by the new resource policy header.
- nginx security headers lost on locations with their own headers.

### Added — Phase 6 (Trust & Engagement), 2026-12-11
- Mutual double-blind ratings, reliability score v1 from facts only, upgrade-only levels (ADR-046/047).
- Dispute Center with append-only events, decision, enforcement and one appeal; Risk Center with signals, weekly scan and human-confirmed, time-boxed restrictions (ADR-048/049).
- Messaging (task, campaign, direct, support) with phone masking, encrypted bodies and private live channels (ADR-050/051).
- Academy (courses, quizzes, verifiable certificates, task training requirements), Worker Passport, referrals with non-cash rewards (ADR-052), CRM.
- Business web, admin web and worker app screens for all of the above. OpenAPI 0.7.0 (266 routes).

### Fixed — Phase 6
- Mobile screen loader threw on reload (setState returned a Future).
- Web level names did not match the backend.
- Two missing app strings (quiz retake, first support message).

### Changed — Design refresh (owner request), 2026-12-11
- Almarai is now the only typeface on web and mobile, bundled locally (ADR-054); replaces Cairo/Inter.
- Web: new dashboard shell (grouped sidebar with icons, header with quick page search, account pill, user area), split-screen sign-in, softer cards, tables, chips and inputs, warm paper background (ADR-054).
- Mobile: new theme and screens for sign-in, nearby tasks, task cards, account/verification progress, company home and account chooser (ADR-055).

### Added — Phase 5 (Enterprise), 2026-12-11
- Budgets by organization, branch, region, brand or campaign with an exactly-once ledger (reserved, approved, paid, released), block or warn enforcement.
- Approval engine: conditional workflows, sequential steps (any/all), role or member approvers, delegation, escalation and expiry, bulk approve; tasks wait in `internal_approval_pending`.
- Product catalog (brands, categories, products) and a public read API with scoped API keys.
- Excel/CSV import of tasks and products with dry run and row errors; campaigns screens; KPI reports with CSV and printable exports.
- Business web approval center, budgets, catalog, imports, campaigns, reports; admin platform reports; mobile approvals screen. OpenAPI 0.6.0 (182 routes).

### Fixed — Phase 5
- Pay fields refused valid amounts that were not multiples of 250 IQD.
- Mobile dialogs were missing the Cancel and Confirm texts.

### Added — Phase 4 (Financial Operations), 2026-12-11
- Worker receivables created at approval (agreed pay, overtime, late-cancellation compensation) with due dates from the frozen payment term.
- Direct payment records by the requester, receipt confirmation by the worker (full, partial, not received), payment disputes, two-person write-offs, daily overdue flag.
- Commission engine (organization, promotional, service, outlet, volume tiers, exemption, default) with two-person activation and per-booking snapshots.
- Credit limits with reservations per booking; monthly invoices with gap-free numbers, credit notes, collections, ageing, statements; printable invoice and statement CSV.
- Business web receivables and invoices; admin finance area; worker app Earnings tab. OpenAPI 0.5.0 (145 routes).

### Fixed — Phase 4
- Parallel bookings could exceed an organization's credit limit (snapshot reads).
- Parallel billing runs could deadlock on the invoice number sequence.

### Added — Phase 3 (Field Operations), 2026-12-11
- Check-in by GPS geofence, rotating QR code or supervisor; site approval; risk signals that survive refused requests.
- Work templates (12 platform templates), versioned and frozen per booking; forms with conditional fields and alerts.
- Private photo evidence with signed links, SHA-256 and dHash duplicate detection.
- Review: approve, correction rounds, reject, auto-approval; extensions; no-shows; cancellation buckets.
- Business web: work review, templates, check-in QR. Worker app: work screen with offline outbox.
- OpenAPI 0.4.0 (111 routes).

### Fixed — Phase 3
- Review page showed raw alert keys.

### Added — Phase 2 (Task Marketplace), 2026-12-11
- Task engine: single, group, urgent, route, recurring schedules and campaigns; drafts, publish, duplicate, cancel; pay/time locked after the first booking.
- Assignment: instant booking, applications with selection, direct offers, waitlist; terms snapshot with hash; Idempotency-Key on every booking mutation.
- Concurrency-safe booking (row locks + generated unique keys + CHECK constraint), proven with a parallel-HTTP test on MySQL.
- Eligibility, match score, notification waves (favorites first), worker feed; notification center with preferences.
- Business web: tasks, task detail, recurring schedules, favorites, notifications. Worker app: nearby tasks, terms and booking, offers, my bookings, notifications.
- OpenAPI 0.3.0 (88 routes).

### Fixed
- One worker could book overlapping tasks when requests arrived at the same instant (snapshot read in the conflict check).
- Creating a task with empty optional requirements failed.

### Added — Phase 1 (Core Foundation), 2026-12-11
- Backend (Laravel 13, MySQL 8.4): phone OTP sign-in, devices, TOTP MFA with admin tokens; organizations, branches, invitations, scoped RBAC from the permissions matrix; worker profiles, private ID documents, verification center; retail network with Retail IDs, Arabic duplicate detection, merge and ownership claims; settings engine with approved / proposed values; hash-chained audit log; idempotency; RFC 9457 errors in Arabic and English.
- `rafgo:staff:grant` console command for platform staff; `rafgo:audit:verify`.
- Business web and admin web apps (Vue 3.5 + Vite 7) on a shared `@rafgo/web-core` package, Arabic RTL first.
- Flutter mobile app: OTP sign-in, account chooser, worker profile wizard, ID upload, verification status.
- OpenAPI 0.2.0 covering every implemented route (enforced by a test); RTM status derived from code and test tags; CI for backend, web and mobile; local Docker compose; browser smoke scripts.

### Changed
- Design tokens generator also writes the Flutter theme into `mobile/lib/theme` and imports `package:material_ui`.

### Added — Phase 0 (Planning & Documentation), 2026-12-10
- Master PRD, SRS (185 requirements), architecture, ERD, API specification + OpenAPI 3.1 skeleton (lint clean).
- Permissions matrix, task lifecycle state machines, 14 workflow diagrams.
- Business model, business rules (approved vs proposed values), financial rules, security policy.
- Brand guidelines summary, UI/UX design system, design tokens with generated CSS/Dart and WCAG contrast gate (22/22 pass).
- Test plan with 62 acceptance scenarios, requirements traceability matrix generator, roadmap, risk register, decision log, open decisions.
- Monorepo skeleton, CI workflow for docs/tokens/contract checks.
