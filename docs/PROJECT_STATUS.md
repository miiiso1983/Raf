# RafGo — Project Status

**Release version:** 0.1.0-dev (no release) · **Current phase:** Phase 7 complete in code; pilot waits on owner items (see `PILOT_READINESS.md`) · **Updated:** 2026-12-12

## Completed
- **Phase 0** — Planning & documentation package (see `PHASE_0_REPORT.md`).
- **Phase 1** — Core foundation (see `PHASE_1_REPORT.md`): Laravel backend with OTP auth, MFA, tenancy, RBAC, verification, retail network, settings, audit; business and admin web apps (Vue); Flutter mobile foundation; OpenAPI 0.2.0; CI workflow; local Docker compose.

- **Phase 2** — Task marketplace (see `PHASE_2_REPORT.md`): task engine (single, group, urgent, route, recurring, campaign), instant / application / direct / waitlist assignment with terms snapshot, concurrency-safe booking proven on real MySQL, matching and notification waves, notification center; business web task screens; worker app feed, booking, offers and bookings.

- **Phase 3** — Field operations (see `PHASE_3_REPORT.md`): GPS / QR / supervisor check-in with risk signals, work templates and forms, photo evidence with duplicate detection, review with corrections and auto-approval, extensions, no-shows and cancellations; business web review and template screens; worker app work screen with offline outbox.

- **Phase 4** — Financial operations (see `PHASE_4_REPORT.md`): worker receivables with direct payment records and worker confirmation, payment disputes and write-offs, commission engine with snapshots, credit limits, monthly invoices, credit notes, collections, ageing, statements; finance screens in business web, admin web and the worker app. No wallet, no transfers.

- **Phase 5** — Enterprise (see `PHASE_5_REPORT.md`): budgets with an exactly-once ledger, approval engine with delegation and escalation, product catalog with a public API, Excel/CSV import, campaigns, KPI reports with exports; approval center on web and mobile, platform reports in admin.

- **Phase 6** — Trust & engagement (see `PHASE_6_REPORT.md`): double-blind ratings, reliability, levels, Dispute Center, Risk Center, messaging, Academy with certificates, Worker Passport, referrals (non-cash), CRM; screens on business web, admin web and the worker app.
- **Design refresh** (owner request): Almarai everywhere, new web shell and mobile theme (ADR-054/055).

- **Phase 7** — Production readiness (see `PHASE_7_REPORT.md`): security audit and fixes, performance fixes, full regression, verified encrypted backup and restore, deployment files and guide, store preparation, UAT scenarios.

- **Company planning tools** (owner request, ADR-069; on branch `feat/company-scheduling-and-planogram`, not merged or deployed): booking calendar, planograms and product photos, branch opening hours, waitlists, bulk campaign drafts; worker calendar, waitlist history and planogram in the app; company application review in the app.

## In progress
- Nothing in engineering. Next: owner items for the pilot (hosting, domains, SMS, legal pages, icon, store accounts), then staging.

## Blocked / waiting on owner
- GitHub repository (OD-03): owner chose "not now" on 2026-12-10. Code is committed locally and copied to the project folder.
- Staging deployment: **live on Cloudways** (ADR-057/058) at the temporary Cloudways URL, deployed from GitHub `miiiso1983/Raf` by the *Deploy staging* workflow; health check passes (/up, /app, /admin, API 401, private files hidden). Server runs MariaDB 10.11 (supported, CI covers it). Domain (OD-14) and SMS provider (OD-05) still open; sign-in codes are read with the *Staging tools* workflow.
- SMS provider for real OTP delivery (OD-05).
- Brand production assets (OD-01) and legal review (RISK-01): block launch, not development.
- Invoice legal entity details (OD-19) and the commission rate (OD-24).
- Other open decisions run on the recommended answers listed in `DECISION_LOG.md` until the owner changes them.

## Test results (real, 2026-12-11, end of Phase 7)
| Check | Result |
|---|---|
| Backend PHPUnit on MySQL 8.4 | 138 / 138 passed, 3,569 assertions |
| Concurrency (parallel HTTP / processes, real MySQL) | 6 / 6 passed (booking, credit limit, billing, budget); last run end of Phase 5, no Phase 6 change to these paths |
| Web: vitest / typecheck / build | 7 / 7 · 0 errors · both apps built |
| Browser smoke (business + admin, real API) | all steps passed, 0 console errors |
| Flutter analyze / test | No issues · 16 / 16 passed |
| Cross-tenant probe | 212 calls, 0 leaks |
| Backup → restore test | 129 / 129 tables equal, audit chain intact |
| OpenAPI | 0.7.0, 266 routes |

### Company planning tools (2026-12-12, developer Mac)
| Check | Result |
|---|---|
| Backend PHPUnit on MySQL 9.3 | 172 / 173 passed, 4,124 assertions. The one failure, `AdminDirectoryTest::test_companies_and_promoters_are_listed_searchable_and_permissioned`, also fails there without this change |
| Web: vitest / typecheck / build | 17 / 17 · 0 errors · both apps built |
| Flutter analyze / test | No issues · 31 / 31 passed |
| Business web screens | Checked by hand against a local API with test data |
| MySQL 8.4 and MariaDB 10.11 | Not run locally; CI runs both |
| New mobile screens on a phone or simulator | Not run; checked with widget tests and rendered images |

## Known issues
- Web apps keep the bearer token in sessionStorage, now with 12 h lifetime, 8 h idle and strict CSP (ADR-056); move to SPA cookies once the domains exist (OD-14).
- No Android / iOS build has been produced yet (no SDKs in the build environment).
- Brand fonts are not bundled; apps use the system font.
- Push notifications are recorded but not sent until an FCM project exists.
- Mobile barcode scanning and shelf-audit KPIs are not built yet.

## Pull requests
None (no repository yet, by owner decision).
