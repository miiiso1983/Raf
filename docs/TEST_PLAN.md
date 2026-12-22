# RafGo — Test Plan & Acceptance Test Plan

Version 0.1 · Phase 0 · MDP §40, §42, §45.

**Definition of done for any feature:** server-side validation + authorization + automated tests at the right levels pass in CI on real MySQL + docs updated + no known high/critical security issue. UI working alone is not done (MDP §45.10).

## 1. Test levels and tools

| Level | Tool | Scope | Gate |
|---|---|---|---|
| Unit | Pest | domain services, state machines, money calc, rule resolution, normalization | every PR |
| Architecture | Pest arch | module boundaries, no floats in money modules, tenant scopes present, controllers authorize | every PR |
| Feature / API | Pest + HTTP + OpenAPI response validation | every endpoint: happy path, validation, authz allow/deny, cross-tenant 404 | every PR |
| Integration | Pest with real MySQL 8.4 + Redis (Docker services) | transactions, locks, queues, scheduler jobs, storage (MinIO) | every PR |
| Concurrency | Pest + parallel HTTP/process workers (`pcntl`/`amphp` or k6 against test server) on **real MySQL** | booking, approval races, payments idempotency, billing rerun | every PR (fast variant), nightly (heavy variant 500 concurrent) |
| Web unit | Vitest | composables, formatters (IQD, RTL), form renderer | every PR |
| Web E2E | Playwright (Chromium + WebKit; ar & en; light & dark) | business & admin critical journeys | every PR (smoke), nightly (full) |
| Mobile unit/widget | flutter_test | widgets, form renderer, sync engine | every PR |
| Mobile integration | integration_test on Android emulator (CI) + iOS simulator (macOS runner, nightly) | worker & business critical journeys, offline | nightly + release |
| Contract | Redocly lint + oasdiff breaking check | openapi.yaml | every PR |
| Security | SCA (composer/npm audit, osv-scanner), gitleaks, Larastan, ZAP baseline (staging), authz matrix tests | | PR + weekly + pre-release |
| Performance | k6 | feed, booking, check-in, evidence upload, reports | pre-release & Phase 7 |
| Backup restore | scripted restore to isolated env + integrity checks | | monthly + Phase 7 |
| Accessibility | axe-core in Playwright; Flutter semantics checks | | nightly |
| Regression | every fixed bug gets a test tagged `@regression BUG-<id>` | | every PR |

Test data: factories only; no production data in non-prod. Seeds for demo are gated to `local`/`staging` (REQ-NFR-012).

Traceability: each test carries `->covers('REQ-…', 'AT-…')` (Pest) / tag (Playwright `@AT-15`, Flutter `tags:`). The RTM script reports coverage per requirement.

## 2. Environments for tests
CI services: `mysql:8.4` (with `--innodb-lock-wait-timeout=5`), `redis:7`, `minio`, `mailpit`. SQLite is **not** used for feature/integration tests (MDP §11).

## 3. Mandatory acceptance scenarios (MDP §40)

| AT | Scenario | Covers (REQ) | Levels | Phase |
|---|---|---|---|---|
| AT-01 | Register worker and verify | REQ-ACC-001, REQ-VER-001, REQ-VER-002, REQ-VER-006, REQ-VER-007, REQ-VER-008 | Feature, E2E, Mobile | 1 |
| AT-02 | Register company and verify | REQ-TEN-001, REQ-TEN-002, REQ-VER-004, REQ-VER-006, REQ-VER-008 | Feature, E2E | 1 |
| AT-03 | Create market and branch | REQ-TEN-001, REQ-VER-005, REQ-RTL-001 | Feature, E2E | 1 |
| AT-04 | Add unregistered market | REQ-RTL-003, REQ-RTL-008 | Feature, Mobile | 1 |
| AT-05 | Prevent duplicate markets | REQ-RTL-004, REQ-RTL-005, REQ-RTL-006 | Unit, Feature | 1 |
| AT-06 | Create single task | REQ-TSK-001, REQ-TSK-002, REQ-TSK-007 | Feature, E2E | 2 |
| AT-07 | Create recurring task | REQ-TSK-004 | Unit, Feature | 2 |
| AT-08 | Create group task | REQ-TSK-001 | Feature | 2 |
| AT-09 | Create multi-location campaign | REQ-CMP-001, REQ-TSK-001 | Feature, E2E | 2/5 |
| AT-10 | Create route of visits | REQ-TSK-005 | Feature, Mobile | 2 |
| AT-11 | Publish urgent need | REQ-TSK-001, REQ-MAT-003 | Feature | 2 |
| AT-12 | Instant booking | REQ-ASG-001, REQ-ASG-004, REQ-TSK-006 | Feature, Mobile | 2 |
| AT-13 | Apply and approve | REQ-ASG-002 | Feature, E2E | 2 |
| AT-14 | Direct assignment | REQ-ASG-003, REQ-ASG-009 | Feature | 2 |
| AT-15 | Prevent double booking | REQ-ASG-004, REQ-ASG-005, REQ-ASG-006 | Concurrency (MySQL) | 2 |
| AT-16 | Concurrent acceptance by several workers | REQ-ASG-004, REQ-ASG-005, REQ-ASG-013 | Concurrency (MySQL) | 2 |
| AT-17 | Prevent exceeding required count | REQ-ASG-005 | Concurrency (MySQL) | 2 |
| AT-18 | Check-in inside geofence | REQ-ATT-001, REQ-ATT-002, REQ-ATT-003, REQ-ATT-005 | Unit, Feature, Mobile | 3 |
| AT-19 | Reject non-compliant check-in | REQ-ATT-001, REQ-ATT-008 | Feature | 3 |
| AT-20 | Documented GPS exception (QR/OTP/supervisor) | REQ-ATT-004 | Feature, Mobile | 3 |
| AT-21 | Confirm work start | REQ-ATT-005, REQ-ATT-006 | Feature | 3 |
| AT-22 | Before/after photos | REQ-EVD-001, REQ-EVD-002, REQ-EVD-003, REQ-EVD-004, REQ-EVD-006, REQ-EVD-008 | Feature, Mobile | 3 |
| AT-23 | Execute SOP | REQ-SOP-003, REQ-SOP-004 | Feature, Mobile | 3 |
| AT-24 | Dynamic conditional forms | REQ-SOP-001, REQ-SOP-002, REQ-SOP-005 | Unit (shared fixtures on PHP/Dart/TS) | 3 |
| AT-25 | Offline work and sync | REQ-OFF-001, REQ-OFF-002, REQ-OFF-003, REQ-OFF-004, REQ-OFF-005 | Mobile integration, Feature | 3 |
| AT-26 | Extension with both parties' consent | REQ-OVT-001, REQ-OVT-002 | Feature | 3 |
| AT-27 | Manual approval | REQ-REV-001, REQ-REV-005 | Feature, E2E | 3 |
| AT-28 | Auto approval (incl. race with manual) | REQ-REV-002, REQ-REV-004 | Feature, Concurrency | 3 |
| AT-29 | Block auto approval during dispute | REQ-REV-002, REQ-DSP-004 | Feature | 3 |
| AT-30 | Compute worker pay | REQ-FIN-001, REQ-FIN-002 | Unit, Feature | 4 |
| AT-31 | Record partial payment | REQ-FIN-003, REQ-FIN-005 | Feature | 4 |
| AT-32 | Confirm receipt | REQ-FIN-004 | Feature, Mobile | 4 |
| AT-33 | Dispute payment | REQ-FIN-004, REQ-DSP-001 | Feature | 4 |
| AT-34 | Compute commission | REQ-COM-001, REQ-COM-002, REQ-COM-004, REQ-COM-005 | Unit, Feature | 4 |
| AT-35 | Change commission without affecting earlier bookings | REQ-COM-003 | Feature | 4 |
| AT-36 | Issue monthly invoice | REQ-BIL-001, REQ-BIL-004 | Feature | 4 |
| AT-37 | Prevent duplicate invoice | REQ-BIL-008 | Concurrency, Feature | 4 |
| AT-38 | Collect platform commission | REQ-BIL-003 | Feature, E2E | 4 |
| AT-39 | Exceed credit limit | REQ-BIL-005, REQ-BIL-006, REQ-BIL-007 | Feature, Concurrency | 4 |
| AT-40 | Budget management | REQ-CMP-002, REQ-CMP-003 | Unit, Feature | 5 |
| AT-41 | Multi-level approvals | REQ-APR-001, REQ-APR-004, REQ-APR-005 | Feature | 5 |
| AT-42 | Bulk approval | REQ-APR-001, REQ-APR-002 | Feature, E2E | 5 |
| AT-43 | Mutual rating | REQ-RAT-001, REQ-RAT-004 | Feature | 6 |
| AT-44 | Create training course | REQ-ACD-001, REQ-ACD-002 | Feature, E2E | 6 |
| AT-45 | Issue completion certificate | REQ-ACD-001 | Feature | 6 |
| AT-46 | Switch between organizations | REQ-ACC-004, REQ-ACC-005 | Feature, E2E, Mobile | 1 |
| AT-47 | Prevent cross-org data leakage | REQ-TEN-004, REQ-TEN-005, REQ-RTL-009, REQ-NFR-002 | Security (generated per endpoint) | 1→all |
| AT-48 | Prevent access to ID documents | REQ-VER-003 | Security | 1 |
| AT-49 | Hide phone before booking | REQ-MSG-002, REQ-TEN-005 | Feature | 2 |
| AT-50 | Handle cancellation and no-show | REQ-CAN-001, REQ-CAN-002, REQ-CAN-004, REQ-ASG-010 | Feature | 3 |
| AT-51 | Restore backups | REQ-NFR-005 | Ops script | 7 (monthly from 1) |
| AT-52 | Verify permissions through API | REQ-RBAC-002, REQ-RBAC-004, REQ-TEN-006 | Security (matrix-generated) | 1→all |

Additional RafGo acceptance scenarios (beyond MDP minimum):

| AT | Scenario | Covers (REQ) | Levels | Phase |
|---|---|---|---|---|
| AT-53 | Settings change is versioned, audited, not retroactive | REQ-SET-001, REQ-SET-002, REQ-AUD-001 | Feature | 1 |
| AT-54 | Wallet/transfer flags cannot be enabled without owner flag & have no code path | REQ-FIN-006, REQ-SET-003 | Arch, Feature | 1 |
| AT-55 | OTP brute force and rate limits | REQ-ACC-001, REQ-NFR-001 | Security | 1 |
| AT-56 | Notification waves expand by schedule and stop when filled | REQ-MAT-003, REQ-NTF-003 | Feature (time travel) | 2 |
| AT-57 | New workers receive exposure without ratings | REQ-MAT-005, REQ-ASG-007 | Unit | 2 |
| AT-58 | Correction requests bounded | REQ-REV-003 | Feature | 3 |
| AT-59 | Duplicate/similar photo flagged to Risk, not auto-penalized | REQ-EVD-004, REQ-RSK-002 | Feature | 3/6 |
| AT-60 | Audit hash chain verification detects tampering | REQ-AUD-001 | Integration | 1 |
| AT-61 | Arabic RTL & English LTR render correctly; IQD formatting | REQ-NFR-007 | E2E visual, Mobile golden | 1 |
| AT-62 | Account deletion anonymizes but keeps financial records | REQ-ACC-008 | Feature | 1 |

## 4. Concurrency test design (AT-15/16/17/28/37/39)

- Spin N (50 in PR, 500 nightly) workers × parallel HTTP requests against an Octane/php-fpm test server bound to CI MySQL.
- Assertions: `booked_count == min(required, successes)`, `COUNT(active assignments per slot) ≤ 1`, no worker with overlapping active assignments, all failures are 409/422 (never 500), deadlock retries logged < 1%.
- Approval race: fire manual approve and auto-approve sweeper simultaneously 200×; assert exactly one receivable and one commission per slot.
- Billing: run invoice job concurrently twice for the same period; assert one invoice per org.

## 5. Security test matrix
Generated from route list: for each route with `{ulid}` param, test with a resource from another tenant → 404; for each 🔴 permission (PERMISSIONS_MATRIX) and each role → expected allow/deny; plus ID doc, home location and phone exposure checks on all resources returning worker data.

## 6. Exit criteria per phase
1. All P/M requirements of the phase have ≥1 passing test linked (RTM coverage report).
2. Phase AT scenarios green on CI (MySQL).
3. No open critical/high security findings.
4. Coverage: backend line coverage ≥ 80% on domain modules, 100% of state-machine transitions.
5. PROJECT_STATUS.md updated with real test output summary; PR opened with evidence.
