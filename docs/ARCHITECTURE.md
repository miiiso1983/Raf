# RafGo — Architecture

Version 0.1 · Phase 0 · Status: proposed, pending owner approval.

## 1. Style

**Modular monolith, API-first** (MDP §5). One Laravel application deployed as several process types (HTTP, queue workers, scheduler, WebSocket server). Modules are domain-oriented, communicate through explicit service interfaces and internal domain events, and own their tables. No microservices in release 1 (any split needs owner approval and an ADR).

```
                  ┌──────────────────────────────────────────────────────┐
 Flutter Mobile ─►│  Edge: CDN/WAF → Load balancer (TLS)                 │
 Vue Business  ─►│                                                       │
 Vue Admin     ─►└───────────────┬──────────────────────┬────────────────┘
                                 │ HTTPS /api/v1         │ WSS (Reverb)
                 ┌───────────────▼──────────────────────▼────────────────┐
                 │ Laravel app (stateless, N replicas)                    │
                 │  Http (controllers, requests, resources, policies)     │
                 │  Modules/* (services, actions, models, events)         │
                 │  Shared kernel (Money, Geo, Tenancy, Audit, Settings)  │
                 └──┬──────────────┬──────────────┬─────────────┬─────────┘
                    │              │              │             │
              MySQL 8.4 LTS    Redis 7       S3-compatible   Queue workers (Horizon)
              primary +        cache, locks,  object store    + Scheduler
              read replica     queues, rate   (private/public  (waves, auto-approve,
              (spatial)        limits         buckets)          billing, sync jobs)
                    │
             External: FCM · SMS OTP gateway · Email · Maps · (opt) WhatsApp BSP · Error tracking · Metrics
```

## 2. Technology stack (versions to pin at Phase 1 setup)

| Layer | Choice | Notes |
|---|---|---|
| Backend | **Laravel 13.x** on **PHP 8.4** | Laravel 13 released Mar 2026 (requires PHP ≥ 8.3). Pin exact minor at setup; track security support window. |
| DB | **MySQL 8.4 LTS** (InnoDB, utf8mb4_0900_ai_ci, spatial `POINT SRID 4326`) | Real MySQL in CI for concurrency tests (MDP §11). |
| Cache/queues/locks | **Redis 7.x** + Laravel Horizon | |
| WebSockets | **Laravel Reverb** (Pusher protocol) | Private/presence channels authorized server-side. |
| Auth | Laravel Sanctum (mobile tokens + SPA cookies), Fortify-style TOTP MFA | |
| API docs | OpenAPI 3.1, contract in `packages/api-contract/openapi.yaml`; generated TS + Dart clients | |
| Mobile | **Flutter stable (3.4x)**, Dart 3; Riverpod; go_router; Dio; Drift + SQLCipher; flutter_secure_storage; firebase_messaging; camera; geolocator; mobile_scanner | Exact versions pinned at Phase 1. |
| Web | **Vue 3 + TypeScript + Vite**, Pinia, Vue Router, vue-i18n, TanStack Query (vue), headless UI components built on tokens | Two apps share `packages/ui-web` (Phase 1). |
| Tests | Pest (backend), Vitest (web unit), Playwright (web E2E), Flutter integration_test | |
| PDF/Excel | Browsershot or mPDF (Arabic shaping verified) / Laravel-Excel (PhpSpreadsheet) | OD-12: PDF engine choice after Arabic rendering spike. |
| Image hashing | SHA-256 + pHash (PHP extension or worker using `imagehash` via queue) | |
| Maps | Google Maps Platform **or** Mapbox | OD-04 cost/coverage evaluation. |
| Infra | Docker images, IaC (Terraform), managed MySQL/Redis where available | Hosting region: OD-06 (data residency). |
| CI/CD | GitHub Actions | lint, static analysis (Larastan level 8), tests, SCA (composer audit, npm audit, osv-scanner), build, deploy to staging; prod manual approval. |

## 3. Repository layout (monorepo)

```
RafGo/
├── backend/                  Laravel app (Phase 1 scaffold)
│   └── app/Modules/<Module>/{Domain,Application,Infrastructure,Http,Database,Tests}
├── apps/business-web/        Vue 3 + TS (RafGo Business)
├── apps/admin-web/           Vue 3 + TS (RafGo Admin)
├── mobile/                   Flutter app (RafGo Mobile)
├── packages/design-tokens/   Single source of design tokens → CSS vars + Dart ThemeData
├── packages/api-contract/    OpenAPI spec + generated clients
├── infra/                    Docker, compose for local dev, Terraform (later)
├── docs/                     All Phase 0 documents
├── assets/brand/             Brand references (raster only; masters pending)
└── .github/                  CI workflows, templates
```

## 4. Backend modules

| Module | Owns (main tables) | Phase |
|---|---|---|
| `Identity` | users, devices, otp_challenges, personal_access_tokens, mfa | 1 |
| `Tenancy` | organizations, branches, organization_memberships, invitations | 1 |
| `Access` | roles, permissions, role_permissions, membership_roles, platform_staff_roles | 1 |
| `Verification` | verification_cases, verification_documents, verification_events | 1 |
| `Workers` | worker_profiles, worker_skills, worker_availability, worker_areas, portfolio_items | 1 |
| `RetailNetwork` | retail_locations, retail_location_aliases, retail_claims, retail_merges | 1 |
| `Settings` | settings, policy_sets, policy_values, feature_flags | 1 |
| `Audit` | audit_events | 1 |
| `Localization` | translations (DB overrides), locale config | 1 |
| `Catalog` | brands, product_categories, products | 1 (brands) / 5 |
| `Tasks` | tasks, task_slots, task_templates, recurring_schedules, routes, route_stops, task_state_transitions | 2 |
| `Booking` | applications, assignments, offers, waitlist_entries, favorite_workers | 2 |
| `Matching` | matching_runs, notification_waves, match_features | 2 |
| `Notifications` | notifications, notification_deliveries, notification_preferences | 2 |
| `FieldOps` | attendance_events, site_approvals, qr_tokens, location_samples | 3 |
| `Evidence` | task_evidence, evidence_hashes | 3 |
| `Forms` | sop_templates, sop_versions, form_templates, form_versions, form_responses | 3 |
| `Review` | review_actions, correction_requests | 3 |
| `Sync` | sync_batches, idempotency_keys | 3 |
| `Cancellation` | cancellation_policies, cancellations, no_show_records, extension_requests | 3–4 |
| `Receivables` | worker_receivables, receivable_lines, direct_payment_records, payment_confirmations | 4 |
| `Commission` | commission_rules, commission_records | 4 |
| `Billing` | invoices, invoice_lines, credit_notes, collections, collection_allocations, credit_limits, credit_reservations | 4 |
| `Campaigns` | campaigns, campaign_locations, campaign_kpis | 5 |
| `Budgets` | budgets, budget_entries | 5 |
| `Approvals` | approval_workflows, approval_steps, approval_requests, approval_decisions, delegations | 5 |
| `Reports` | report_snapshots, kpi_daily | 5 |
| `Messaging` | conversations, conversation_participants, messages, message_attachments | 6 |
| `Ratings` | ratings, rating_appeals, reliability_events, reliability_scores | 6 |
| `Academy` | courses, lessons, quizzes, quiz_questions, quiz_attempts, enrollments, certificates, worker_levels | 6 |
| `Passport` | (read model over Workers/Ratings/Academy) | 6 |
| `Disputes` | disputes, dispute_parties, dispute_evidence, dispute_decisions | 6 |
| `Risk` | risk_signals, risk_cases | 6 |
| `Growth` | referral_codes, referrals, referral_rewards, crm_leads, crm_contacts, crm_activities, crm_offers | 6 |

**Module rules**
1. A module only writes its own tables. Cross-module writes go through the owning module's Application service or by reacting to a domain event.
2. Controllers are thin: validate (FormRequest) → authorize (Policy) → call Action → return Resource.
3. All state changes that touch money, slots, approvals or budgets run inside `DB::transaction` with explicit locks, and dispatch events **after commit** (`ShouldDispatchAfterCommit`).
4. Architecture tests (Pest arch) enforce dependency direction and forbid `float` in money code and direct `DB::table` across modules.

## 5. Key cross-cutting mechanisms

### 5.1 Tenancy and authorization
- Request middleware resolves **active context** from `X-RafGo-Context: worker | org:<ulid>` and verifies an active membership for the authenticated user; otherwise 403. The resolved `TenantContext` is injected, never read from body params.
- Tenant-scoped Eloquent models use a global scope `organization_id = TenantContext::orgId()`; an architecture test fails if a tenant table's model lacks it.
- Policies check permission key + scope (branch/region/campaign) via a cached permission resolver.
- Route-model binding resolves by public ULID within scope → missing = 404.

### 5.2 Identifiers
- Internal `BIGINT UNSIGNED` PKs; public `ulid` (CHAR(26)) for every externally exposed entity. Retail IDs are human-readable codes.

### 5.3 Booking concurrency (core risk)
```
BEGIN;
  SELECT … FROM tasks WHERE id=? FOR UPDATE;              -- serialize per task
  check eligibility, conflicts (worker's assignments FOR UPDATE by worker range)
  SELECT id FROM task_slots WHERE task_id=? AND status='open' LIMIT 1 FOR UPDATE SKIP LOCKED;
  INSERT assignments (task_slot_id UNIQUE among active, task_id+worker_id UNIQUE)
  UPDATE task_slots SET status='booked'; UPDATE tasks SET booked_count=booked_count+1
  INSERT commission snapshot, budget reservation entry, credit reservation
COMMIT;  → events: SlotBooked
```
Unique constraints are the final guard; deadlocks retried up to 3 times. Generated column `active_slot_key` (NULL when assignment cancelled) carries the unique index so cancelled rows don't block re-booking.

### 5.4 State machines
Separate state fields per dimension (execution, review, financial, dispute) on `task_slots` (see `TASK_LIFECYCLE.md`). Transitions defined declaratively in a `StateMachine` class per dimension; every transition writes `task_state_transitions` (from, to, dimension, actor, reason, evidence refs, server time). Illegal transitions throw and are unit-tested exhaustively.

### 5.5 Idempotency
`Idempotency-Key` header required on POSTs that create bookings, payments, confirmations, evidence, sync batches and invoices. Stored in `idempotency_keys (user_id, key, request_hash, response, expires_at)`; replay returns the stored response; same key + different body = 422.

### 5.6 Settings engine
`Settings::get('attendance.geofence_radius_m', $orgContext)` resolves: org override (if key allows) → active platform policy set by effective date → code default (only for non-business technical defaults). Business policies have no code default; missing = boot failure in production.

### 5.7 Events and jobs
Domain events (e.g. `TaskPublished`, `SlotBooked`, `SlotApproved`, `PaymentRecorded`) → listeners queue jobs (notifications, matching waves, commission records, reliability events, search indexing). Scheduler: matching waves (every minute), auto-approval sweeper (every minute), booking expiry, no-show detection, recurring generation (hourly), monthly billing (1st of month 02:00 Asia/Baghdad), overdue flags (daily), KPI rollups (hourly), backups verification.

### 5.8 Files
Private bucket for IDs, evidence originals, payment proofs; public bucket (via CDN) only for logos and approved retail photos. Downloads via signed URLs (TTL 5 min). Uploads via pre-signed PUT with server-side hash verification on finalize. Antivirus scan for documents (ClamAV job) **[PROPOSED]**.

### 5.9 Real-time
Reverb channels: `private-user.{ulid}`, `private-org.{ulid}.ops`, `private-conversation.{ulid}`, `private-task.{ulid}`. Channel auth checks membership + permission each subscription.

### 5.10 Geo
`POINT SRID 4326` with spatial index; candidate filter by bounding box (MBRContains) then `ST_Distance_Sphere`. Governorate/district reference tables for Iraq (18 governorates incl. KRI).

### 5.11 Localization
Backend returns translation keys + params for errors; localized messages via `Accept-Language` (`ar`, `en`, `ku`). Content fields that users author are stored as JSON `{ar, en}` where bilingual makes sense (retail names, service types, templates).

### 5.12 Observability
JSON logs (Monolog) with `request_id`, `user_ulid`, `org_ulid`; OpenTelemetry traces; Sentry (or self-hosted GlitchTip, OD-13) for errors; Prometheus-compatible metrics; Horizon dashboard; health endpoints `/up`, `/health/deep` (admin).

## 6. Mobile architecture (Flutter)

- Feature-first folders: `lib/features/<feature>/{data,domain,presentation}`, `lib/core/{api,auth,context,offline,theme,l10n,routing}`.
- One app; the **active context** switches navigation shells (Worker shell: Home, Explore, Map, My Tasks, Calendar, Earnings, Messages, Academy, Passport, Profile; Business shell: Dashboard, Create Task, Tasks, Applications, Workers, Campaigns, Approvals, Payments, Messages, Reports, Profile). Bottom bar shows 5 primary destinations; the rest live under "More" (proposed, see design system).
- Offline: Drift (SQLite) encrypted with SQLCipher; key in Keystore/Keychain; outbox table; background sync via WorkManager/BGTaskScheduler; evidence files encrypted at rest in app sandbox until uploaded.
- Theme generated from `packages/design-tokens` (Dart file), Material 3 with custom color scheme; RTL via `Directionality` from locale.

## 7. Web architecture (Vue)

- Two Vite apps sharing `packages/ui-web` (components + tokens CSS) and `packages/api-client-ts` (generated).
- SPA cookie auth (Sanctum) on `business.rafgo.iq` / `admin.rafgo.iq` **[PROPOSED domains, OD-14]**; admin additionally IP allow-list optional + MFA mandatory.
- `dir` attribute switched by locale; CSS logical properties only (`margin-inline-start`, etc.).

## 8. Environments

| Env | Purpose | Data |
|---|---|---|
| local | Docker compose (php-fpm/nginx or Octane, mysql 8.4, redis, minio, mailpit, reverb) | seeders (fake) |
| ci | GitHub Actions services: mysql 8.4, redis | factories |
| staging | Mirrors prod topology, smaller | anonymized or synthetic |
| production | HA app nodes, managed MySQL with replica, Redis, object storage | real; deploy requires explicit owner approval (MDP §42) |

## 9. Architecture decisions (ADRs)

Recorded in `DECISION_LOG.md`. Initial proposed ADRs: ADR-001 modular monolith; ADR-002 monorepo; ADR-003 ULIDs public ids; ADR-004 integer IQD money; ADR-005 pessimistic locking for booking; ADR-006 multi-dimensional slot state; ADR-007 Reverb for WebSockets; ADR-008 Sanctum auth; ADR-009 Drift+SQLCipher offline store; ADR-010 settings engine without business code defaults.
