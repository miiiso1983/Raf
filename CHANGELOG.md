# Changelog

All notable changes follow [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and [SemVer](https://semver.org/).

## [Unreleased]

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
