# RafGo — Phase 1 Report (Core Foundation)

**Date:** 2026-12-11 · **Status:** Complete for local development; staging and repository are waiting on owner decisions (OD-03, OD-06).

## 1. What was built

| Area | Delivered | Main location |
|---|---|---|
| Backend platform | Laravel 13.46 modular monolith (PHP 8.3), MySQL 8.4, Redis; 9 modules; 47 API routes under `/api/v1` | `backend/app/Modules/*`, `backend/routes/api.php` |
| Shared kernel | Settings engine (approved / proposed values, no code defaults, locked wallet and money transfer flags), append-only audit log with SHA-256 hash chain and `rafgo:audit:verify`, idempotency keys, RFC 9457 errors in Arabic / English / Kurdish fallback, public ULIDs, request ids | `Shared`, `Settings`, `Audit` |
| Identity | Iraqi phone OTP (normalizes Arabic digits, 00964, 964, leading 0), HMAC-hashed codes, TTL / attempts / cooldown / hourly cap from settings, one token per device with rotation, device list and remote sign-out, deletion request, TOTP MFA with 12-hour admin tokens | `Identity` |
| Tenancy and access | Organizations (FMCG company, retailer, retail chain), branches with geo point, regions, memberships, phone invitations with scoped role grants, 10 organization roles and 11 platform roles from the permissions matrix, last-owner protection, no self-escalation, cross-tenant access returns 404 | `Tenancy`, `Access` |
| Workers and verification | Worker profile (4-part name, birth date, governorate, private home location, transport, skills, areas, availability), private ID document upload, verification state machine, minimum age, re-review on identity change, admin queue with SLA, logged document views, reviewers cannot decide their own case | `Workers`, `Verification` |
| Retail network | Retail ID `RG-<GOV>-XXXXXX`, Arabic name normalization, exact duplicate block within 25 m, similar-name suggestions within 75 m, nearby search, admin review, merge with old ID still resolving, ownership claims | `RetailNetwork` |
| Console | `rafgo:staff:grant <phone> <role> [--revoke]` bootstraps platform staff (no API path for this, audited) | `Access/Console` |
| Business web (Vue 3.5) | OTP sign-in, account picker and invitations, create company, profile and verification submit, branches, team and invitations with branch scope, retail network with duplicate suggestions and ownership claims; Arabic RTL default, English LTR, light / dark | `apps/business-web` |
| Admin web (Vue 3.5) | OTP + TOTP sign-in (setup and verify), verification queue and case decisions with document viewer, retail review / merge / claims, settings editor with mandatory reason and approval, audit log | `apps/admin-web` |
| Shared web core | API client (problem+json → `ApiError`), session and context switching, i18n with RTL switching, IQD and Baghdad-time formatting, design-token styles, shared components | `packages/web-core` |
| Mobile (Flutter 3.50.2) | OTP sign-in, account chooser, worker profile wizard (3 steps), ID capture and upload (camera / gallery), verification status and submit, company home; tokens in Keychain / Keystore; Arabic RTL default, English | `mobile/` |
| Contract and tooling | OpenAPI 0.2.0 covers every implemented route (a test enforces this), RTM status derived from code and test tags, CI workflow for backend / web / mobile, local Docker compose | `packages/api-contract`, `scripts/`, `.github/workflows/ci.yml`, `infra/docker` |

## 2. Test results (all run for real in this environment on 2026-12-11)

| Check | Result |
|---|---|
| Backend `php artisan test` on MySQL 8.4.13 | **44 / 44 passed, 475 assertions** |
| Backend `pint --test` | Pass |
| `composer audit`, `npm audit --omit=dev` | 0 advisories |
| `rafgo:audit:verify` after a full browser run | Chain OK (18 events) |
| Web `vitest` (web-core) | 7 / 7 passed |
| Web `vue-tsc` typecheck, both apps | 0 errors |
| Web production build, both apps | Built |
| Browser smoke, business app (Chrome headless, real API) | 8 / 8 steps: RTL login, OTP, create company, verification blocked then submitted, branch with pasted coordinates, invite, retail add + duplicate suggestion, English LTR. 0 console errors |
| Browser smoke, admin app | 6 / 6 steps: non-staff refused, MFA setup then verify, verify a company case, merge duplicate + verify location, change a setting with reason, audit log shows it. 0 page errors |
| Flutter `flutter analyze` | No issues |
| Flutter `flutter test` | 6 / 6 passed (strings complete, error parsing, headers, OTP flow in RTL, worker status, company home) |
| OpenAPI lint (Redocly 2) | Valid, 0 warnings |
| Design tokens contrast gate | 22 / 22 pass |
| RTM | 185 requirements: 25 implemented + tested, 12 tested, 2 implemented, 146 specified (later phases) |

Not run: Android / iOS builds (no Android SDK or Xcode in this environment), CI on GitHub (no repository yet), load tests.

## 3. Acceptance scenarios for Phase 1

AT-01, 02, 03, 04, 05, 46, 47, 48, 52, 53, 54, 55 and 60 are covered by the backend suite and the browser smoke runs. AT-61 and AT-62 (staging deploy and backup restore) are blocked on hosting (OD-06).

## 4. Gaps against the Phase 1 plan

| Item | State | Plan |
|---|---|---|
| 1.1 GitHub repo, branch protection | Not done: owner chose "not now" (OD-03) | Create when the owner says so |
| 1.2 Pest, Larastan | Replaced by PHPUnit; Larastan deferred (ADR-016) | Add when the repo has normal network access |
| 1.2 MinIO, Mailpit, Reverb in compose | Not added (not needed yet) | Phase 2 (notifications, file storage) |
| 1.8 Retail Excel import with dry run (REQ-RTL-010) | Not done | Phase 2, together with task Excel import |
| 1.9 Admin lists of organizations and workers, role editor | Not done | Phase 2 start |
| 1.11 Mobile retail add, offline store bootstrap, GPS for home location | Not done | Phase 2 (retail add) and Phase 3 (offline) |
| 1.12 Staging deploy | Blocked on OD-06 hosting and OD-14 domain | — |
| Web auth with SPA cookies (ADR-008) | Bearer token in sessionStorage for now (ADR-015) | Before pilot |
| Brand fonts (Cairo, Inter) bundled in apps | System font fallback | With brand assets (OD-01) |
| Account deletion job (grace period, anonymization) | Request is recorded and audited; the processing job is not written | Phase 6 privacy work, before pilot |

## 5. Security notes

- No wallet, money transfer or escrow code exists; a test fails if such code paths appear, and the feature flags cannot be enabled.
- ID numbers are stored as HMAC hashes; documents live on a private disk; every view is logged with the viewer, purpose and IP.
- Admin access needs platform staff + TOTP; non-staff get 404 on admin routes.
- Development OTP codes are written to the local log only; the log sender throws in production.
- No secrets are committed; `.env` is ignored and `.env.example` has empty secret values.

## 6. Next: Phase 2 (Marketplace)

Task engine (6 task types), assignment methods, matching and waves, booking with concurrency tests on MySQL, calendar, campaign foundation, notifications. Work continues automatically per the owner's instruction.
