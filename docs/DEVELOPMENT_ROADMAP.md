# RafGo — Development Roadmap

Version 0.1 · Phase 0. Durations are **estimates** for a small senior team working with AI assistance; they are planning aids, not commitments. Each phase ends with: tests green → fixes → security review → docs → PR → evidence report → owner sign-off (MDP §42).

## 1. Phases

| Phase | Scope (MDP §41) | Key deliverables | Exit (acceptance) | Est. |
|---|---|---|---|---|
| **0 Planning** | PRD, SRS, architecture, rules, ERD, API, permissions, workflows, design system, risks, roadmap, test plan, RTM, repo skeleton | This package | Owner approves Phase 0 + open decisions OD-P1 group | done (pending review) |
| **1 Core foundation** | Project setup, auth (OTP), multi-tenancy, orgs/branches, accounts & switching, RBAC, verification center, settings engine, audit, localization ar/en, retail directory, admin/business/mobile foundations, CI/CD, staging | Laravel app, 2 Vue apps, Flutter app shells with real auth & context switching; design tokens wired | AT-01…05, 46, 47, 48, 52, 53, 54, 55, 60, 61, 62 | 6–8 wks |
| **2 Marketplace** | Task engine (6 types), assignment methods, matching & waves, booking, calendar, campaign foundation, notifications | Post → match → book end to end | AT-06…17, 49, 56, 57 | 6–8 wks |
| **3 Field operations** | GPS/QR/OTP attendance, evidence, SOP & forms (+12 templates), offline sync, review & auto-approval, extensions, cancellation/no-show | Full day-of execution offline-capable | AT-18…29, 50, 58, 59 | 8–10 wks |
| **4 Financial operations** | Receivables, direct payment tracking, receipt confirmation, commission engine, invoicing, collections, credit limits, financial disputes | Month-end billing run on staging | AT-30…39 | 5–6 wks |
| **5 Enterprise** | Campaign management, budgets, approval engine, product catalog, advanced reports, bulk imports | | AT-40…42, AT-09 full | 6–8 wks |
| **6 Trust & engagement** | Messaging, ratings, reliability, Academy, Passport, referrals, CRM, Risk Center, Dispute Center | | AT-43…45, dispute & risk suites | 7–9 wks |
| **7 Production readiness** | Security audit & pen test, performance, full regression, mobile device testing, backup testing, deployment docs, UAT, App Store / Google Play, pilot readiness | Release candidate | All AT green, AT-51, pen-test findings closed, legal items closed | 4–6 wks |

Indicative total: ~42–55 weeks of build for full release 1.

## 2. Proposed pilot cut (needs owner approval — OD-02)

Pilot in Baghdad with a handful of requesters after Phases 1–4 plus these slices pulled forward:
- Basic task conversations (from 6) — or phone reveal after booking only.
- Basic Dispute Center for payment/attendance (from 6) handled by platform staff.
- Orientation course only (from 6, Academy minimal).
- Ratings (from 6) — simple mutual rating.
Deferred to after pilot: approval engine, budgets, product catalog, CRM, referrals, Passport, levels, advanced reports, route tasks (if no pilot customer needs them).

Pilot estimate: ~28–34 weeks from Phase 1 start.

## 3. Phase 1 detailed plan (starts only after Phase 0 approval)

| # | Work item | Notes |
|---|---|---|
| 1.1 | GitHub private repo `RafGo` (after owner approval), branch protection, CODEOWNERS, PR template, Conventional Commits check | OD-03 |
| 1.2 | Backend scaffold: Laravel 13 / PHP 8.4, Pest, Larastan, Pint, module structure, Docker compose (MySQL 8.4, Redis, MinIO, Mailpit, Reverb) | |
| 1.3 | CI: lint, static analysis, tests on MySQL, SCA, gitleaks, OpenAPI lint, token build + contrast check | |
| 1.4 | Shared kernel: Money, ULIDs, TenantContext, Settings engine, Audit (hash chain), idempotency middleware, problem+json errors, localization | |
| 1.5 | Identity: OTP (provider adapter + fake for tests), Sanctum, devices, MFA TOTP | needs OD-05 SMS provider for staging |
| 1.6 | Tenancy & RBAC: orgs, branches, regions, memberships, invitations, roles, permission catalog seeded from PERMISSIONS_MATRIX, policies, matrix tests | |
| 1.7 | Workers & Verification: profile, documents (private storage), verification center (admin), state machine | |
| 1.8 | Retail Network: locations, Retail ID, Arabic normalization, dedupe, claims, Excel import (dry-run) | |
| 1.9 | Admin web foundation: auth+MFA, layout, verification center, orgs/workers lists, settings, roles, audit log | |
| 1.10 | Business web foundation: auth, account switcher, org profile, branches, members/roles, retail locations | |
| 1.11 | Mobile foundation: auth/OTP, context switching shells, worker profile wizard, verification status, retail add, theming ar/en light/dark, offline store bootstrap | |
| 1.12 | Staging deploy (needs OD-06 hosting) | |
| 1.13 | Phase 1 report + PR | |

## 4. Dependencies on owner decisions (blocking soonest)

| Needed by | Decision |
|---|---|
| Phase 1 start | OD-03 GitHub repo creation & owner/org; OD-06 hosting & data residency; OD-05 SMS OTP provider; OD-14 domain |
| Phase 1 mid | OD-01 vector logo/app icons (for mobile store-ready builds; dev can proceed with raster) ; OD-17 digits |
| Phase 2 | OD-04 maps provider; OD-15 min pay floor; OD-22 nav |
| Phase 3 | OD-16 cancellation values |
| Phase 4 | OD-07, OD-08, OD-09, OD-10, OD-18, OD-19 finance items; commission rate confirm (OD-24) |
| Phase 7 | Legal review (RISK-01), store accounts (Apple/Google developer accounts) |
