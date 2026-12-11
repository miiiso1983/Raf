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

## Owner decisions

| ID | Date | Decision |
|---|---|---|
| OD-03 | 2026-12-10 | Do not create the GitHub repository yet; Phase 0 stays in the project folder and zip only |
| — | 2026-12-10 | Owner asked to continue through the phases without waiting for "continue" between steps. Open decisions use the recommended answers below until the owner says otherwise |

## Recommended answers adopted for development (owner may override at any time)

These are working assumptions so development does not stop. None of them is a production commitment; each is re-confirmed before launch.

| OD | Adopted for development | Where it shows up |
|---|---|---|
| OD-25 | All PROPOSED values in BUSINESS_RULES seeded as `proposed` settings, editable in Admin | `SettingsSeeder`, Admin → Settings |
| OD-24 | Commission 15% as a `proposed` staging value | `commission.default_rate_pct` |
| OD-05 | SMS provider behind an adapter; development uses a log-only sender that refuses to run in production | `SmsSender`, `LogSmsSender` |
| OD-06, OD-14 | No staging or domain yet; local Docker only | `infra/docker/compose.yml` |
| OD-17 | Western digits by default, Arabic-Indic formatter available | web-core `format.ts` |
| OD-20 | MFA mandatory for platform staff only; optional for organizations | Admin login |
| OD-21 | Kurdish keys fall back to Arabic until translations land | `lang/ku`, web/mobile string catalogs |
| OD-22 | Mobile: 5 tabs + More (applies from Phase 2 when task screens land) | Phase 2 worker app uses 4 tabs (tasks, my work, notifications, account); more tabs join in later phases |
| P2-01 | Booking closes 30 minutes before start (`booking.cutoff_before_start_min`, proposed) | Booking service |
| P2-02 | Cancellation policy values are a proposed setting; compensation is informational, RafGo moves no money | `cancellation.policy` |
| P2-03 | Favorite workers require a past or active booking with the organization | Favorites API |
| P2-04 | Task times entered and displayed in Baghdad time (UTC+3) | Web and mobile |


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
| ADR-015 | Accepted (Phase 1) | Web apps use Sanctum bearer tokens kept in `sessionStorage` for now | Same auth path as mobile, simple CORS-free dev proxy | Move to Sanctum SPA cookies (ADR-008) before the pilot; tracked in PHASE_1_REPORT |
| ADR-016 | Accepted (Phase 1) | PHPUnit instead of Pest; Larastan deferred | Pest/Larastan could not be installed in the build environment (GitHub downloads refused); PHPUnit ships with Laravel | Same test style; revisit when the repo has normal network access |
| ADR-017 | Accepted (Phase 1) | Flutter UI imports `package:material_ui` | Material was split out of the Flutter SDK in 3.47 and `package:flutter/material.dart` is deprecated | Token generator emits the new import |
| ADR-018 | Accepted (Phase 1) | Platform staff are granted only from the server console (`php artisan rafgo:staff:grant`), never through the API | Removes an escalation path; every grant is audited | Ops runbook step for the first super admin |
| ADR-020 | Accepted (Phase 2) | Booking conflict and duplicate checks use locking reads after the worker row lock | Under REPEATABLE READ a plain read uses a snapshot taken before the lock wait and misses a concurrent booking (reproduced by ConcurrencyTest) | Small extra locking on the worker's assignments |
| ADR-021 | Accepted (Phase 2) | Terms are hashed (SHA-256 of canonical JSON) and the client must send back the hash it displayed | The worker accepts exactly what was shown; edits in between are rejected | Mobile refetches terms on `booking.terms_changed` |
| ADR-022 | Accepted (Phase 2) | Worker-side "withdraw application" is named `retractApplication` / `DELETE …/applications/mine` | Keeps the no-wallet guard (no withdraw/wallet vocabulary in code) strict | — |
| ADR-019 | Accepted (Phase 1) | Every API route must appear in `openapi.yaml`; a test fails otherwise | Keeps the contract honest for the mobile and web clients | Contract changes ship with the code |
| ADR-030 | Accepted (Phase 4), deviates from ERD | `worker_receivables` is unique per assignment, not per slot | A cancelled booking's compensation and a later approved booking can share one slot | Slot is still stored and indexed |
| ADR-031 | Accepted (Phase 4) | Credit check-and-reserve uses locking reads, and bookings take the organization credit lock before the worker lock (task → slot → credit → worker) | Snapshot reads let parallel bookings exceed the limit (reproduced by ConcurrencyTest) | Bookings of one organization are serialized |
| ADR-032 | Accepted (Phase 4) | Publishing checks credit for required workers × estimated commission without reserving; each booking reserves its real commission | Avoids double counting and releases nothing on unfilled places | A published task can still be blocked at booking |
| ADR-033 | Accepted (Phase 4) | Invoices are printable HTML (browser → PDF) and statements are CSV with BOM, behind signed links | Correct Arabic shaping and right-to-left layout without new server libraries | Server-side PDF files can be added later |
| ADR-034 | Accepted (Phase 4) | Gap-free numbers from `document_sequences`, row locked per period and created outside the transaction | One invoice per organization per month even with parallel runs (deadlock found by test) | — |
| ADR-035 | Accepted (Phase 4) | Overtime commission uses the booking's percentage; fixed-fee and exempt bookings add nothing | Follows the frozen snapshot; no new rule lookup after booking | — |
| ADR-036 | Accepted (Phase 4) | A generic `disputes` table is started now with type `payment` | Phase 6 Dispute Center extends it instead of migrating | — |
| ADR-037 | Accepted (Phase 4) | Only the daily job raises the overdue flag; recomputation can only clear it | Each overdue notice is sent exactly once | Up to one day of delay |
| ADR-038 | Accepted (Phase 5) | Budgets count the worker's labour cost only (agreed pay, overtime, compensation); commission stays on the credit limit | Keeps the two controls separate and matches what the company actually spends on field work | Commission is not visible in budget figures |
| ADR-039 | Accepted (Phase 5) | Lock order for booking: task → slot → credit row → budget rows (by id) → worker; budget sums are locking reads | Same snapshot problem as ADR-031; a fixed order avoids deadlocks (proven by ConcurrencyTest) | Bookings under one budget are serialized |
| ADR-040 | Accepted (Phase 5) | Budget ledger rows are unique per budget + source + target bucket and written with insert-or-ignore | Each transition moves money exactly once, even when retried | — |
| ADR-041 | Accepted (Phase 5) | Approval engine: first matching enabled workflow by priority; steps any/all; requester never approves own request; if no approver exists, fall back to escalation rule, then owner/admin, else refuse | A request can never get stuck with nobody able to act | Small organizations may see owners as fallback approvers |
| ADR-042 | Accepted (Phase 5) | An overdue step escalates once, then expires; reject is final; return and expiry send the task back to draft | Matches TASK_LIFECYCLE (`internal_approval_pending`, `rejected`) | Expired tasks must be resubmitted |
| ADR-043 | Accepted (Phase 5) | Excel import uses a small built-in xlsx/csv reader (ZipArchive + SimpleXML, no network entities), 1,000 rows, all-or-nothing | No new dependency; avoids XXE; a failed import changes nothing | Formulas are read as cached values only |
| ADR-044 | Accepted (Phase 5) | KPIs come from a daily summary table refreshed hourly, plus live distinct counts; KPIs without source data are returned as unavailable with a reason | REQ-RPT-002; never show invented numbers | Shelf-audit KPIs wait for field data |
| ADR-045 | Accepted (Phase 5) | Public catalog API uses per-organization keys `prefix.secret`, secret stored as SHA-256, scoped, revocable, rate limited | Secret is shown once and cannot leak from the database | — |
| ADR-046 | Accepted (Phase 6) | Reliability score v1 from facts only: each booked slot scores on time 1.0, late 0.6 (−0.2 per correction), late cancel 0.5, very late cancel or confirmed no-show 0; `score = 100 × (prior_n × prior + Σv) / (prior_n + n)` over a rolling 90-day window; null with no events | Declined offers, inactivity, early cancellations and events under an open or upheld dispute never count, so a worker is never punished for saying no (BR-REL-01/02) | `Trust/Services/Reliability.php` |
| ADR-047 | Accepted (Phase 6) | Levels (trainee → bronze → silver → gold → platinum) only go up automatically; criteria live in the `academy.levels` setting; a downgrade needs a staff action | A bad week should not erase earned standing; criteria can change without code | `Trust/Services/Levels.php` |
| ADR-048 | Accepted (Phase 6) | Dispute lifecycle open → awaiting parties → under review → resolved → closed; every step is an append-only event; a decision is enforced once; one appeal within `disputes.appeal_days` to a different officer | Full history for both sides and for audit; no silent edits | `Trust/Services/DisputeCenter.php` |
| ADR-049 | Accepted (Phase 6) | Risk Center signals never act on their own: a restriction happens only after a staff member confirms a case, is time-boxed (≤ `risk.max_restriction_days`), and duplicate or similar photos go to human review | False positives (shared family phones, reused shelf photos) must not block honest workers | `Trust/Services/RiskCenter.php` |
| ADR-050 | Accepted (Phase 6) | Phone numbers in messages are masked until the two sides have a confirmed booking together, and always in campaign groups; bodies are encrypted at rest | Keeps work and payment inside agreed terms and protects workers' privacy (REQ-MSG-002) | `Messaging/Services/Messaging.php` |
| ADR-051 | Accepted (Phase 6) | Live messages use Pusher-protocol private channels (Laravel Reverb compatible) carrying ids only; clients fetch content over the API and fall back to polling when realtime is not configured | No message content on the socket; works before a realtime server is deployed | `Messaging/Services/Realtime.php` |
| ADR-052 | Accepted (Phase 6) | Referral rewards are non-cash only (commission discount for companies, priority or badges for workers), granted after the referee qualifies; shared devices send a referral to review | RafGo does not hold or move money (MDP no-wallet rule) and referral fraud is common | `Growth/Services/Referrals.php` |
| ADR-053 | Accepted (Phase 6) | Device integrity (rooted, emulator) reported by the app is a low Risk Center signal only, never a sign-in block; the app sends nothing until a platform attestation is chosen | Many legitimate low-cost phones fail strict checks; attestation choice (Play Integrity / App Attest) belongs to Phase 7 | `Identity/Http/Controllers/AuthController.php` |
| ADR-054 | Accepted (owner request, 2026-12-11), replaces Cairo/Inter | One typeface, **Almarai** (SIL OFL 1.1), for ar/en/ku on web and mobile, bundled locally (web: woff2 in `packages/web-core/src/fonts`, mobile: TTF in `mobile/assets/fonts`), weights 300/400/700/800; web redesign after the owner's SaaS reference: warm paper background `#FAFAF7` (proposed), fixed grouped sidebar with icons, header with page quick-search, softer cards/tables/chips, split-screen sign-in with a navy→teal brand panel. Brand colours unchanged; contrast check still passes | Owner asked for Almarai across the project and for that design approach; no font CDN, so no third-party request on page load | Almarai has no glyphs for the Sorani letters ڕ ڵ ێ ۆ: before Kurdish ships (OD-21) add a fallback face that covers them |
| ADR-055 | Accepted (owner request, 2026-12-11) | Mobile redesign after the owner's learning-app reference (minimal, modern, playful), with RafGo colours instead of the reference's: navy→teal hero cards, tinted icon tiles, 20 px cards, pill bottom navigation with filled selected icons, filled 16 px inputs, bold Almarai headings, verification shown as a 3-step progress card. Theme generated from tokens (`build.mjs`) | Reference used for visual style only; no branding or content copied. The reference preview images could not be opened from the build environment, so the style keywords on its page were followed | Academy/quiz screens (Phase 6) will reuse these components |
| ADR-056 | Accepted (Phase 7) | Web keeps Sanctum bearer tokens (ADR-015) until the production domains exist, with: web tokens expiring after 12 h and 8 h idle, admin sessions after 15 min idle, app tokens after 90 days (rotated on every sign-in), strict CSP and security headers, CORS limited to the web origins | SPA cookies need the final shared parent domain (OD-14); these limits close most of the token-theft window now. Switch to cookies when OD-14 is answered | `AppServiceProvider`, `SecurityHeaders`, `config/rafgo.php` |
| ADR-057 | Accepted (Cloudways) | Staging runs on Cloudways (OD-06 answered by the owner): one server created with MySQL 8.4, one application serving the API (/api), business app (/app/) and admin app (/admin/) on one origin, deployed by GitHub Actions over SSH, Redis cache via predis, trusted proxy from `RAFGO_TRUSTED_PROXIES`, sync queue, realtime by polling | Owner's hosting choice; MySQL 8.4 cannot be changed after the server is created | Revisit queue workers (Supervisord), Reverb and a separate admin subdomain before production |
| ADR-058 | Accepted (Cloudways) | Support MariaDB 10.11 next to MySQL 8.4. All spatial SQL goes through `Shared\Support\Geo`, which picks ST_Y/ST_X and drops the axis-order argument on MariaDB. CI runs the backend suite on both | The staging server was created with MariaDB 10.11, which Cloudways cannot switch to MySQL 8.4 without a new server | MySQL 8.4 stays the production target |
| ADR-059 | Accepted (OD-05) | Sign-in codes go through Infobip (`RAFGO_SMS_DRIVER=infobip`): WhatsApp authentication template first when configured, SMS otherwise or when WhatsApp is refused. A provider failure answers `auth.sms_unavailable` (503) and drops the challenge so the person can retry. Codes are never logged | Owner chose Infobip; WhatsApp is cheaper and reaches more phones in Iraq | Measure delivery on Zain, Asiacell and Korek before the pilot; a WhatsApp message accepted but never delivered does not fall back to SMS yet |
| ADR-061 | Accepted (owner request, 2026-12-11) | Admin "Registered" section: companies list (`admin.organizations.view`) and promoters list (`admin.users.view`, every account that is neither a company member nor platform staff, with or without a work profile), with search, filters, paging and detail pages. Lists mask phones; details show the full number, as verification does | Owner wants to see who signed up | Promoter = MDP worker; no new permissions added |
| ADR-062 | Accepted (owner request, 2026-12-11) | Sign-up asks "company or promoter" (`users.signup_type`, shown as `account_type` in /me). The mobile app gains a company view: last-30-day numbers, tasks with status filter, task detail with booked promoters, a review queue (`GET /organizations/{org}/work/review-queue`) and a work screen with arrival, proof photos, answers and alerts, plus approve / correction / reject. Company sign-ups land on "create company"; promoters on the work profile. Creating tasks stays on the web for now | Owner wants the key company features on the phone | Task creation, campaigns and budgets on mobile are follow-ups |
| ADR-063 | Accepted (owner bug report, 2026-12-11) | Creating an organization requires a verified phone **or** a confirmed e-mail (REQ-TEN-002 asked for phone only). E-mail sign-up (ADR-060) never verifies the phone, so company owners who signed up by e-mail were blocked with no way forward | Unblocks e-mail sign-ups without a second SMS step | An optional in-app phone verification step can come later |
| ADR-064 | Accepted (owner request, 2026-12-11) | On mobile "new task", a place without a branch is a typed place name (sent as `address`) plus a pin dropped on an OpenStreetMap map; the "use my current location" button is removed. When a task point has no `governorate_code`, the server takes the governorate whose capital is nearest | Owner wants the place named and picked on a map, not the phone's own position | OSM public tiles suit staging; production volume needs a tile provider with an agreement |
| ADR-065 | Accepted (owner request, 2026-12-11) | One sign-in page for both web portals: `/app/login`. After sign-in, platform staff go on to `/admin/login`, which only asks the two-step code (staff MFA is unchanged); everyone else goes to the business portal. Opening `/admin/login` without a session sends you to `/app/login`. Applies when both apps share one origin (Cloudways build); local dev keeps the separate admin form. New operator command `rafgo:user:set-email` (staging tools action `set-email`) sets a confirmed sign-in e-mail for an existing account, audited | Owner wants one login page and to sign in by e-mail | A staff member who also runs a company reaches the business portal by opening /app directly |
| ADR-066 | Accepted (owner request, 2026-12-11) | (1) Each company verification request is e-mailed to `RAFGO_VERIFICATION_INBOX` (default rafgoapp@gmail.com) with all its details and a signed link valid 72 h (`RAFGO_VERIFICATION_LINK_HOURS`). Opening the link only shows the request; a button on that page (POST, same signature) approves it once. The decision is recorded under the inbox owner's staff account if it is staff, else the first staff member allowed to decide (never the submitter), and audited as `verification.approved_by_email`. Reject / request info stay in the admin panel. (2) Verification decisions now notify the company's active members (or the worker) in the app. (3) The mobile company view reads the status from the server on open, pull and resume, and shows a notifications bell with an unread badge (checked every minute while open) | Owner asked for e-mail approval and saw a stale status | Anyone holding the e-mail link can approve during its lifetime; phone push when the app is closed needs a push provider (FCM/APNs), not configured yet |
| ADR-060 | Accepted (owner request, 2026-12-11) | One sign-in panel on web for every role: username or e-mail + password. First-time sign-up (business app) asks for name, username, e-mail, phone and password and confirms the e-mail with a 6-digit code before the first session; forgot-password uses the same codes and signs out every device. Phone-only accounts set a username, e-mail and password from the contexts page (`/me/credentials`). Phone codes stay available behind a link and on mobile; platform staff still pass TOTP 2FA after the password. Password routes use their own limiter (30/min per address) plus 5 wrong tries per account and address per minute | The owner's Infobip account is not open yet, so SMS codes cannot reach people; e-mail works with any SMTP account | Phone is not verified for password sign-ups (MDP §7 assumed phone OTP): verify it once SMS is live, before payouts. Mobile app sign-in is unchanged for now. E-mail goes through SMTP from GitHub settings; until set, or when sending fails on staging, codes are written to the staging log (production answers `auth.email_unavailable`) |
| ADR-023 | Accepted (Phase 3) | Execution and review status live on `task_slots` / `assignments`, with every change in `task_state_transitions` | Follows the ERD and keeps per-worker state separate in group tasks | Display status is derived |
| ADR-024 | Accepted (Phase 3) | Risk signals from a refused check-in are written after the rollback | Refusals are themselves evidence of possible fraud | Signals may exist without an attendance event |
| ADR-025 | Accepted (Phase 3) | Check-in QR = HMAC(task, 30-second window), one window of grace | Cannot be photographed and reused later; no server state | Requester must show the live code |
| ADR-026 | Accepted (Phase 3) | Near-duplicate photo = dHash Hamming distance ≤ 6 | Catches resized / recompressed copies with few false positives | Signal only, never an automatic rejection |
| ADR-027 | Accepted (Phase 3) | Tasks without a template use a hidden notes-only version | Every booking freezes a version, so review logic has one path | — |
| ADR-028 | Accepted (Phase 3), deviates from ADR-009 | Offline outbox stored as a JSON file in the app's documents folder, not Drift + SQLCipher | Drift codegen could not run in the build environment; the outbox interface is storage-agnostic | Move to an encrypted store before the pilot |
| ADR-029 | Accepted (Phase 3) | Template field types supported now: text, number, currency, yes/no, single and multiple choice, date, time, photo, rating, checklist, barcode | Covers the 12 platform templates | Video, signature, location and repeat groups deferred |

## Interpretations of the MDP made in Phase 0 (Proposed — please confirm)

| ID | Interpretation | Why |
|---|---|---|
| I-001 | MDP §13's single state list is implemented as 5 linked state machines; UI shows a derived status | MDP itself requires separating execution/approval/finance/dispute |
| I-002 | "Payment Recorded/Receipt Confirmation Pending/Partially Paid/Paid" live on the receivable, not the task | Multiple workers per task have independent payment states |
| I-003 | Worker sees distance band, requester never sees worker's home location | MDP §8 privacy + matching needs |
| I-004 | Correction requests are bounded (rounds + windows); worker silence on a correction does not auto-approve | MDP §16 "not used to hold earnings indefinitely" balanced against requester fairness |
| I-005 | Mobile bottom navigation uses 5 tabs + More instead of 10/11 tabs | Usability; all MDP destinations still present (OD-22) |
| I-006 | Turquoise used as primary action colour with navy labels; teal-700 `#00796B` derived for accessible accent text on white | Brand PDF accessibility rule; turquoise on white fails contrast |
