# RafGo — Decision Log

Every product, business or technical decision and every change to the Master Development Prompt is recorded here (MDP §46). Format: ID · date · status (Approved / Proposed / Superseded) · decided by · context · decision · consequences.

Open items awaiting the owner are in `OPEN_DECISIONS.md`.

## Business decisions fixed by the source documents (Approved by owner via MDP v1.0, 2026-12-10)

| ID | Decision | Source |
|---|---|---|
| D-001 | Marketplace model; RafGo is an intermediary, not employer | MDP §4 |
| D-002 | No wallets, deposits, withdrawals, transfers, escrow in release 1 | MDP §4 |
| D-003 | Requester pays worker directly off-platform; RafGo records only | MDP §4, §18 |
| D-004 | Revenue = per-task commission, invoiced monthly; Requester Pays active at launch; other payer models configurable later | MDP §4, §19 |
| D-005 | Commission changes never retroactive to confirmed bookings | MDP §4.12 |
| D-006 | Free registration at launch | MDP §4.1 |
| D-007 | Market Iraq, Baghdad first, IQD, Asia/Baghdad | MDP §2 |
| D-008 | Default geofence 20 m, auto-approval 24 h, min age 18 (adjustable) | MDP §14, §16, §44 |
| D-009 | Stack: Laravel/PHP, MySQL, Redis, Flutter, Vue+TS, FCM, S3-compatible, OpenAPI, Pest, Playwright | MDP §5 |
| D-010 | Logo per Brand Identity v1.0 is authoritative; no redesign without owner approval | MDP §2, Brand PDF |

## Technical decisions (ADRs) — Proposed in Phase 0, approved when Phase 0 is approved

| ID | Status | Decision | Rationale | Consequences |
|---|---|---|---|---|
| ADR-001 | Proposed | Modular monolith with domain modules under `backend/app/Modules` | MDP §5; simplest scalable option | Module boundary arch tests |
| ADR-002 | Proposed | Monorepo (backend, 2 web apps, mobile, tokens, API contract) | Shared contract/tokens, atomic changes | CI path filters per package |
| ADR-003 | Proposed | Public ULIDs; internal BIGINT PKs | Non-enumerable, sortable | ULID column on exposed tables |
| ADR-004 | Proposed | Money as BIGINT whole IQD + currency code; rates DECIMAL(9,4); brick/math | No float; IQD has no practical subunit | Multi-currency later needs minor-unit scale per currency |
| ADR-005 | Proposed | Booking via pessimistic row lock + unique generated-column constraints; Redis lock not authoritative | Correctness under concurrency on MySQL | Tested with real MySQL |
| ADR-006 | Proposed | Separate state machines for posting, execution, review, finance, dispute | MDP §13 separation requirement | Derived display status |
| ADR-007 | Proposed | Laravel Reverb for WebSockets | First-party, Pusher protocol, self-hosted | Separate process type |
| ADR-008 | Proposed | Sanctum tokens (mobile) + SPA cookies (web); TOTP MFA | First-party, simple | |
| ADR-009 | Proposed | Flutter offline store: Drift + SQLCipher, outbox pattern | Encrypted local store with typed queries | |
| ADR-010 | Proposed | Settings engine: business policies have no code defaults; values seeded & tagged approved/proposed | MDP §44 | Missing setting fails fast in prod |
| ADR-011 | Proposed | Design tokens JSON → generated CSS & Dart with automated WCAG contrast gate | Brand PDF p.5 "shared token specification" | Token changes go through build |
| ADR-012 | Proposed | Contract-first OpenAPI 3.1 with generated TS/Dart clients | MDP §5 API-first | Spec PR before implementation |
| ADR-013 | Proposed | Append-only financial/audit/evidence tables; corrections as new rows; audit hash chain | MDP §30, §39, §45 | Separate DB grants |
| ADR-014 | Proposed | Real MySQL (not SQLite) for all feature/integration tests | MDP §11 | Slower CI, mitigated with parallel tests |

## Interpretations of the MDP made in Phase 0 (Proposed — please confirm)

| ID | Interpretation | Why |
|---|---|---|
| I-001 | MDP §13's single state list is implemented as 5 linked state machines; UI shows a derived status | MDP itself requires separating execution/approval/finance/dispute |
| I-002 | "Payment Recorded/Receipt Confirmation Pending/Partially Paid/Paid" live on the receivable, not the task | Multiple workers per task have independent payment states |
| I-003 | Worker sees distance band, requester never sees worker's home location | MDP §8 privacy + matching needs |
| I-004 | Correction requests are bounded (rounds + windows); worker silence on a correction does not auto-approve | MDP §16 "not used to hold earnings indefinitely" balanced against requester fairness |
| I-005 | Mobile bottom navigation uses 5 tabs + More instead of 10/11 tabs | Usability; all MDP destinations still present (OD-22) |
| I-006 | Turquoise used as primary action colour with navy labels; teal-700 `#00796B` derived for accessible accent text on white | Brand PDF accessibility rule; turquoise on white fails contrast |
