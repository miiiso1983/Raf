# RafGo — Project Status

**Release version:** 0.1.0-dev (no release) · **Current phase:** Phase 2 — Marketplace (starting) · **Updated:** 2026-12-11

## Completed
- **Phase 0** — Planning & documentation package (see `PHASE_0_REPORT.md`).
- **Phase 1** — Core foundation (see `PHASE_1_REPORT.md`): Laravel backend with OTP auth, MFA, tenancy, RBAC, verification, retail network, settings, audit; business and admin web apps (Vue); Flutter mobile foundation; OpenAPI 0.2.0; CI workflow; local Docker compose.

## In progress
- Phase 2: task engine, assignment and booking, matching, notifications.

## Blocked / waiting on owner
- GitHub repository (OD-03): owner chose "not now" on 2026-12-10. Code is committed locally and copied to the project folder.
- Staging deployment: needs hosting (OD-06) and domain (OD-14).
- SMS provider for real OTP delivery (OD-05).
- Brand production assets (OD-01) and legal review (RISK-01): block launch, not development.
- Other open decisions run on the recommended answers listed in `DECISION_LOG.md` until the owner changes them.

## Test results (real, 2026-12-11)
| Check | Result |
|---|---|
| Backend PHPUnit on MySQL 8.4 | 44 / 44 passed, 475 assertions |
| Web: vitest / typecheck / build | 7 / 7 · 0 errors · both apps built |
| Browser smoke (business + admin, real API) | 14 / 14 steps passed, 0 console errors |
| Flutter analyze / test | No issues · 6 / 6 passed |
| OpenAPI lint · token contrast · audit chain | Valid · 22 / 22 · OK |

## Known issues
- Web apps keep the bearer token in sessionStorage (ADR-015); move to SPA cookies before the pilot.
- No Android / iOS build has been produced yet (no SDKs in the build environment).
- Brand fonts are not bundled; apps use the system font.

## Pull requests
None (no repository yet, by owner decision).
