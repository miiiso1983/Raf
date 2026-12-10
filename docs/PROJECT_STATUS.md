# RafGo — Project Status

**Release version:** 0.1.0-dev (no release) · **Current phase:** Phase 3 — Field operations (starting) · **Updated:** 2026-12-11

## Completed
- **Phase 0** — Planning & documentation package (see `PHASE_0_REPORT.md`).
- **Phase 1** — Core foundation (see `PHASE_1_REPORT.md`): Laravel backend with OTP auth, MFA, tenancy, RBAC, verification, retail network, settings, audit; business and admin web apps (Vue); Flutter mobile foundation; OpenAPI 0.2.0; CI workflow; local Docker compose.

- **Phase 2** — Task marketplace (see `PHASE_2_REPORT.md`): task engine (single, group, urgent, route, recurring, campaign), instant / application / direct / waitlist assignment with terms snapshot, concurrency-safe booking proven on real MySQL, matching and notification waves, notification center; business web task screens; worker app feed, booking, offers and bookings.

## In progress
- Phase 3: check-in / check-out, checklists and photo evidence, review and approval, ratings.

## Blocked / waiting on owner
- GitHub repository (OD-03): owner chose "not now" on 2026-12-10. Code is committed locally and copied to the project folder.
- Staging deployment: needs hosting (OD-06) and domain (OD-14).
- SMS provider for real OTP delivery (OD-05).
- Brand production assets (OD-01) and legal review (RISK-01): block launch, not development.
- Other open decisions run on the recommended answers listed in `DECISION_LOG.md` until the owner changes them.

## Test results (real, 2026-12-11, end of Phase 2)
| Check | Result |
|---|---|
| Backend PHPUnit on MySQL 8.4 | 73 / 73 passed, 1,234 assertions |
| Booking concurrency (parallel HTTP, real MySQL) | 3 / 3 passed, repeated 4 times |
| Web: vitest / typecheck / build | 7 / 7 · 0 errors · both apps built |
| Browser smoke (business + admin, real API) | business 11 / 11 · admin 6 / 6, 0 console errors |
| Flutter analyze / test | No issues · 7 / 7 passed |
| OpenAPI lint · token contrast · audit chain | Valid · 22 / 22 · OK |

## Known issues
- Web apps keep the bearer token in sessionStorage (ADR-015); move to SPA cookies before the pilot.
- No Android / iOS build has been produced yet (no SDKs in the build environment).
- Brand fonts are not bundled; apps use the system font.
- Push notifications are recorded but not sent until an FCM project exists; Excel import and campaign screens are pending (Phase 3).

## Pull requests
None (no repository yet, by owner decision).
