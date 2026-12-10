# AGENTS.md — Instructions for humans and AI agents working on RafGo

The authoritative product brief is `docs/source/RafGo_Master_Development_Prompt_v1.0.md` (MDP). Any deviation must be recorded in `docs/DECISION_LOG.md`.

## Before you start
1. Read `docs/PROJECT_STATUS.md`, the current phase in `docs/DEVELOPMENT_ROADMAP.md`, and the relevant SRS requirement IDs.
2. Do not start a new phase until the owner has approved the previous one.
3. Do not create repos, push, deploy to production, or enable new business/financial policies without owner approval.

## Non-negotiables (MDP §45)
- Never implement wallets, money transfer, escrow or holding user funds.
- Money: integer IQD (`BIGINT`), rates `DECIMAL(9,4)`, `brick/math`; **no floats**.
- Every endpoint: FormRequest validation + Policy authorization on the server. Frontend validation is UX only.
- Tenant data: derive organization from verified membership; never trust client-sent org IDs; foreign resources → 404.
- Financial, audit, evidence and history tables are append-only; corrections are new rows.
- Booking, approval, payment and billing writes: DB transaction + locks + unique constraints + `Idempotency-Key`.
- Business values come from the Settings engine; no hard-coded policies.
- No fake data, placeholder numbers or non-functional buttons in production builds.
- Never claim tests passed, code was pushed or something was deployed unless it actually happened — include the evidence.
- No secrets in Git.

## Workflow
- Branch: `feat/<area>-<short>`, `fix/…`, `docs/…`. Conventional Commits.
- Contract first: update `packages/api-contract/openapi.yaml` before implementing endpoints.
- Tests reference requirements: Pest `->covers('REQ-…')`, Playwright `@AT-xx` tags.
- Tests that touch the DB run on MySQL 8.4, not SQLite.
- After changing `docs/SRS.md` or `docs/TEST_PLAN.md`, run `python3 scripts/build_rtm.py`.
- After changing tokens, run `node packages/design-tokens/build.mjs` (must pass contrast check).
- Every bug fix adds a regression test.
- Update `docs/PROJECT_STATUS.md` and `CHANGELOG.md` at the end of each phase.

## Style
- Backend: PSR-12 via Pint, Larastan level 8, one module per domain (`backend/app/Modules/<Module>`).
- Web: Vue 3 `<script setup lang="ts">`, CSS logical properties only, tokens via CSS variables, no `v-html`.
- Mobile: feature-first folders, `EdgeInsetsDirectional`, tokens from generated Dart file.
- UI copy: Arabic first; every string localized (ar, en; ku keys present).
