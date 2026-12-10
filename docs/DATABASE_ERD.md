# RafGo — Database Design (ERD)

Version 0.1 · Phase 0 · MySQL 8.4 LTS, InnoDB, `utf8mb4_0900_ai_ci`.

## 0. Global conventions

| Convention | Rule |
|---|---|
| PK | `id BIGINT UNSIGNED AUTO_INCREMENT` |
| Public id | `ulid CHAR(26) UNIQUE` on every entity exposed by API |
| Tenant | `organization_id BIGINT UNSIGNED NOT NULL` + composite indexes starting with it on tenant-private tables (marked 🔒) |
| Money | `BIGINT` whole IQD (`*_iqd`) + `currency CHAR(3) DEFAULT 'IQD'` on financial rows (multi-currency ready). Never FLOAT/DOUBLE |
| Rates | `DECIMAL(9,4)` (e.g. 15.0000 = 15%) |
| Geo | `POINT NOT NULL SRID 4326` + `SPATIAL INDEX` |
| Time | `TIMESTAMP(3)` stored UTC; display in Asia/Baghdad; business dates as `DATE` with org timezone |
| Translations | `JSON` `{ "ar": "...", "en": "...", "ku": "..." }` for platform-authored bilingual content |
| Soft delete | Only on non-financial master data (`deleted_at`). Financial, audit, evidence and history tables: **no delete, no update of amounts**; corrections are new rows |
| FK on delete | Default `RESTRICT`. `CASCADE` only for pure child rows of drafts (e.g. form fields of a draft version). Never cascade from users/orgs into financial data |
| Append-only | Marked 📜 — application grants only INSERT/SELECT for app DB user on these tables (separate MySQL grants) **[PROPOSED]** |
| Status enums | `VARCHAR(40)` + CHECK constraint (easier migration than ENUM) |
| Concurrency | `lock_version INT UNSIGNED` on rows updated under optimistic locking |

## 1. Domain overview

```mermaid
erDiagram
  USERS ||--o| WORKER_PROFILES : has
  USERS ||--o{ ORGANIZATION_MEMBERSHIPS : joins
  ORGANIZATIONS ||--o{ ORGANIZATION_MEMBERSHIPS : has
  ORGANIZATIONS ||--o{ BRANCHES : has
  ORGANIZATION_MEMBERSHIPS }o--o{ ROLES : "membership_roles (scoped)"
  ROLES }o--o{ PERMISSIONS : role_permissions
  BRANCHES }o--o| RETAIL_LOCATIONS : "is located at"
  ORGANIZATIONS ||--o{ TASKS : requests
  RETAIL_LOCATIONS ||--o{ TASKS : "performed at"
  CAMPAIGNS ||--o{ TASKS : groups
  TASKS ||--|{ TASK_SLOTS : has
  TASK_SLOTS ||--o{ ASSIGNMENTS : "booked by (history)"
  WORKER_PROFILES ||--o{ ASSIGNMENTS : performs
  TASKS ||--o{ APPLICATIONS : receives
  TASK_SLOTS ||--o{ ATTENDANCE_EVENTS : logs
  TASK_SLOTS ||--o{ TASK_EVIDENCE : documents
  TASK_SLOTS ||--o{ FORM_RESPONSES : fills
  TASK_SLOTS ||--o{ TASK_STATE_TRANSITIONS : history
  TASK_SLOTS ||--o| WORKER_RECEIVABLES : creates
  WORKER_RECEIVABLES ||--o{ DIRECT_PAYMENT_RECORDS : "paid via"
  WORKER_RECEIVABLES ||--o{ PAYMENT_CONFIRMATIONS : "confirmed by"
  TASK_SLOTS ||--o| COMMISSION_RECORDS : earns
  COMMISSION_RULES ||--o{ COMMISSION_RECORDS : "snapshot of"
  INVOICES ||--|{ INVOICE_LINES : contains
  COMMISSION_RECORDS ||--o| INVOICE_LINES : "billed in"
  INVOICES ||--o{ COLLECTION_ALLOCATIONS : settled
  PLATFORM_COLLECTIONS ||--o{ COLLECTION_ALLOCATIONS : allocates
  ORGANIZATIONS ||--o| CREDIT_LIMITS : has
  TASK_SLOTS ||--o{ DISPUTES : "subject of"
  TASK_SLOTS ||--o{ RATINGS : rated
```

## 2. Identity & access

### users
`id, ulid, phone_e164 VARCHAR(16) UNIQUE, phone_verified_at, email NULL UNIQUE, email_verified_at, password_hash NULL, full_name_ar, full_name_en NULL, locale ('ar','en','ku'), timezone DEFAULT 'Asia/Baghdad', status (active, locked, deletion_pending, anonymized), mfa_secret_enc NULL, mfa_enabled_at, last_login_at, deletion_requested_at, created_at, updated_at`
- Indexes: `status`. Never hard-deleted; anonymized.

### devices
`id, ulid, user_id FK, device_uid_hash, platform (ios, android, web), app_version, os_version, push_token NULL, integrity_verdict JSON, is_rooted BOOL NULL, mock_location_seen BOOL, last_seen_at, revoked_at`
- Unique `(user_id, device_uid_hash)`. Index `device_uid_hash` (duplicate-account signal).

### otp_challenges
`id, phone_e164, purpose (login, phone_change, site_checkin), code_hash, attempts, expires_at, consumed_at, ip, device_uid_hash` — index `(phone_e164, created_at)`. Retention 30 days.

### organizations
`id, ulid, type (fmcg_company, retailer, retail_chain), legal_name, trade_name JSON, logo_path, registration_number, tax_id NULL, governorate_id, address, billing_email, billing_contact, verification_status, verified_at, timezone, settings_profile (simple, enterprise), created_by_user_id, created_at, updated_at, deleted_at`
- Index `(type, verification_status)`, FULLTEXT `(legal_name)`.

### branches 🔒
`id, ulid, organization_id FK, retail_location_id FK NULL, name JSON, location POINT SRID 4326, address, governorate_id, district_id, manager_membership_id NULL, working_hours JSON, region_id NULL, status`
- SPATIAL `location`. Index `(organization_id, region_id)`.

### regions 🔒 (org-defined)
`id, organization_id, name JSON, governorate_ids JSON` — unique `(organization_id, name->>'$.en')` via generated column.

### organization_memberships 🔒
`id, ulid, organization_id FK, user_id FK, status (invited, active, suspended, left), title, department_id NULL, invited_by, joined_at`
- **Unique `(organization_id, user_id)`**. Index `(user_id, status)`.

### roles
`id, ulid, organization_id NULL (NULL = system template or platform role), scope_type (platform, organization), key, name JSON, is_system BOOL, cloned_from_role_id NULL`
- Unique `(organization_id, key)` (generated col for NULL handling: `org_key = COALESCE(organization_id,0)`).

### permissions
`id, key VARCHAR(100) UNIQUE (e.g. tasks.publish), module, is_sensitive BOOL, description JSON`

### role_permissions
`role_id FK, permission_id FK` — PK `(role_id, permission_id)`.

### membership_roles 🔒
`id, membership_id FK, role_id FK, scope_type (organization, branch, region, campaign), scope_id NULL, granted_by, granted_at, revoked_at`
- Index `(membership_id, revoked_at)`; unique active grant `(membership_id, role_id, scope_type, scope_key)`.

### platform_staff_roles
`id, user_id FK, role_id FK (scope_type=platform), region_scope JSON NULL, granted_by, granted_at, revoked_at` — requires `users.mfa_enabled_at NOT NULL` (app-enforced).

### invitations 🔒
`id, ulid, organization_id, phone_e164, role_ids JSON, scopes JSON, token_hash UNIQUE, expires_at, accepted_at, invited_by`

## 3. Workers & verification

### worker_profiles
`id, ulid, user_id FK UNIQUE, first_name, father_name, grandfather_name, family_name (four-part name), photo_path, birth_date, gender NULL, governorate_id, district_id, home_location POINT SRID 4326 (🔐 private), home_location_enc NULL, transport_mode (none, motorbike, car, public), experience_years TINYINT, bio TEXT, verification_status, level (trainee..platinum), reliability_score DECIMAL(5,2) NULL, rating_avg DECIMAL(3,2) NULL, rating_count INT, completed_slots INT, is_accepting BOOL`
- SPATIAL `home_location`. Index `(verification_status, governorate_id)`.
- 🔐 `home_location` excluded from every non-verification API resource (enforced by Resource allow-list + test AT-48).

### worker_skills
`worker_profile_id, skill_id, level, verified_at NULL, verified_by NULL` — PK `(worker_profile_id, skill_id)`.

### skills (reference)
`id, key UNIQUE, name JSON, service_type_ids JSON`

### worker_areas
`id, worker_profile_id, governorate_id, district_id NULL, center POINT NULL, radius_km` — preferred work areas.

### worker_availability
`id, worker_profile_id, weekday TINYINT(0-6), start_time, end_time` + `worker_unavailability (date ranges)`.

### worker_experiences, worker_certificates, portfolio_items
Standard child tables; portfolio items need `approved_at` before public display.

### verification_cases
`id, ulid, subject_type (worker_profile, organization, retail_claim), subject_id, status (verification_pending, under_review, verified, rejected, info_requested, suspended), assigned_to_user_id, submitted_at, decided_at, decision_reason_code, decision_note, sla_due_at`
- Index `(status, sla_due_at)`, `(subject_type, subject_id)`.

### verification_documents 🔐
`id, ulid, case_id FK, owner_user_id, doc_type (national_id, passport, residence_card, company_registration, …), storage_path (private bucket), sha256, mime, id_number_hash NULL (HMAC, for duplicate detection), expires_on NULL, uploaded_at, purged_at`
- Index `id_number_hash`. Retention: purge file N days after account closure (policy); keep hash + metadata.

### verification_events 📜
`id, case_id, from_status, to_status, actor_user_id, reason_code, note, created_at`

### document_access_log 📜
`id, document_id, viewer_user_id, purpose, ip, created_at` (every view of an ID doc).

## 4. Retail network & catalog

### governorates, districts (reference, Iraq)
`id, code, name JSON, boundary MULTIPOLYGON NULL`

### retail_locations
`id, ulid, retail_code VARCHAR(16) UNIQUE (Retail ID), name JSON, name_normalized VARCHAR(255), store_type (hypermarket, supermarket, minimarket, pharmacy, wholesale, other), governorate_id, district_id, location POINT SRID 4326, address, opening_hours JSON, size_band, categories JSON, parent_location_id NULL (chain HQ), owner_organization_id NULL, verification_status (unverified, verified, rejected, merged), merged_into_id NULL, source (admin, company, worker, owner, import), created_by_user_id, created_by_org_id NULL`
- SPATIAL `location`; index `(name_normalized)`, `(governorate_id, district_id)`, `merged_into_id`.

### retail_location_photos, retail_contacts (authorized contacts visible per policy)

### retail_claims
`id, ulid, retail_location_id, claimant_user_id, organization_id NULL, status, evidence JSON, decided_by, decided_at` — unique active claim per location.

### retail_merges 📜
`id, survivor_id, merged_id, merged_by, reason, created_at`

### org_retail_relations 🔒 (private customer list)
`id, organization_id, retail_location_id, internal_code, notes, tags JSON` — unique `(organization_id, retail_location_id)`. Never exposed cross-tenant.

### brands 🔒, product_categories 🔒, products 🔒
`products: id, ulid, organization_id, brand_id, category_id, sku, barcode, name JSON, images JSON, packaging, uom, reference_price_iqd NULL, display_instructions JSON, storage_instructions JSON, planogram_path NULL, status`
- Unique `(organization_id, sku)`; index `(organization_id, barcode)`.

## 5. Tasks, booking, matching

### service_types (reference)
`id, key UNIQUE, name JSON, default_form_template_id NULL`

### campaigns 🔒
`id, ulid, organization_id, name, brand_ids JSON, start_date, end_date, status, kpis JSON, supervisor_membership_ids JSON, budget_id NULL`

### recurring_schedules 🔒
`id, organization_id, task_template_id, rrule VARCHAR(500), timezone, horizon_days, last_generated_until`

### routes 🔒, route_stops 🔒
`route_stops: id, route_id, sequence, retail_location_id, planned_arrival, planned_duration_min` — unique `(route_id, sequence)`.

### task_templates 🔒
Same shape as task core fields in JSON + references.

### tasks 🔒 (requester-private fields) / public projection via resources
`id, ulid, organization_id, campaign_id NULL, recurring_schedule_id NULL, route_id NULL, type (single, recurring_occurrence, group, campaign_item, route), is_urgent BOOL, priority, title, service_type_id, description, brand_id NULL, retail_location_id, branch_id NULL, location POINT SRID 4326, starts_at, ends_at, required_workers SMALLINT, booked_count SMALLINT, pay_per_worker_iqd BIGINT, required_skills JSON, min_experience_years, min_rating DECIMAL(3,2) NULL, allow_unrated BOOL DEFAULT 1, assignment_method (instant, application, direct), sop_version_id NULL, form_version_id NULL, photo_requirements JSON, site_approver_membership_id NULL, site_approval_mode (none, membership, secure_link), quality_approver_membership_id NULL, payment_term (immediate, end_of_day, weekly, biweekly, monthly, custom_days), payment_term_days NULL, cancellation_policy_id, budget_id NULL, requires_internal_approval BOOL, posting_status, published_at, lock_version, created_by_membership_id`
- SPATIAL `location`; index `(posting_status, starts_at)`, `(organization_id, posting_status, starts_at)`, `(campaign_id)`.
- CHECK `booked_count <= required_workers`.

### task_products 🔒
`task_id, product_id` PK.

### task_slots
`id, ulid, task_id FK, slot_no SMALLINT, execution_status, review_status, review_version INT, correction_rounds TINYINT, dispute_open BOOL, risk_hold BOOL, current_assignment_id NULL, submitted_at, approved_at, approved_by_type (user, system), lock_version`
- **Unique `(task_id, slot_no)`**. Index `(review_status, submitted_at)` for auto-approval sweeper; `(execution_status)`.

### task_terms_snapshots 📜
`id, task_slot_id, assignment_id, terms JSON (pay, duration, payment term, due-date rule, cancellation policy version, review window, sop/form version ids, commission rule snapshot ref), terms_hash CHAR(64), shown_at, accepted_at`
- Unique `assignment_id`.

### applications
`id, ulid, task_id, worker_profile_id, status (submitted, withdrawn, shortlisted, selected, rejected, expired), note, created_at` — **unique `(task_id, worker_profile_id)`**.

### offers
`id, ulid, task_id, task_slot_id NULL, worker_profile_id, kind (direct, application_selection, waitlist_hold, replacement), status (pending, accepted, declined, expired, revoked), expires_at` — index `(status, expires_at)`; unique pending `(task_id, worker_profile_id)` via generated key.

### assignments
`id, ulid, task_id, task_slot_id, worker_profile_id, method (instant, application, direct, replacement), status (active, cancelled_by_worker, cancelled_by_requester, cancelled_by_platform, no_show, completed), booked_at, cancelled_at, cancellation_id NULL, starts_at, ends_at (denormalized for conflict checks), active_slot_key BIGINT GENERATED (IF(status='active', task_slot_id, NULL)) STORED, active_task_worker_key VARCHAR(40) GENERATED (IF(status IN ('active','completed'), CONCAT(task_id,'-',worker_profile_id), NULL)) STORED`
- **UNIQUE `active_slot_key`** (one active worker per slot), **UNIQUE `active_task_worker_key`** (worker once per task).
- Index `(worker_profile_id, status, starts_at, ends_at)` for conflict detection.

### waitlist_entries
`id, task_id, worker_profile_id, position, status` — unique `(task_id, worker_profile_id)`.

### favorite_workers 🔒
`organization_id, worker_profile_id, added_by` — PK `(organization_id, worker_profile_id)`.

### task_state_transitions 📜
`id, task_id, task_slot_id NULL, dimension (posting, execution, review, finance, dispute), from_state, to_state, actor_user_id NULL, actor_type, reason_code, note, evidence_ids JSON, request_id, created_at`
- Index `(task_slot_id, created_at)`, `(task_id, created_at)`.

### notification_waves
`id, task_id, wave_no, radius_m, started_at, notified_count` — unique `(task_id, wave_no)`.

### match_features (analytics, no PII)
`id, task_id, worker_profile_id, distance_m, score, features JSON, offered_at, viewed_at, applied_at, booked_at, outcome` — partitioned by month **[PROPOSED]**.

## 6. Field operations & evidence

### attendance_events 📜
`id, ulid, task_slot_id, assignment_id, kind (check_in, site_approval, work_start, work_end, check_out, location_sample), method (gps, qr, otp, supervisor, secure_link), location POINT NULL, accuracy_m, distance_m, device_time, server_time, device_id, mock_location BOOL, integrity JSON, approved_by_user_id NULL, exception_reason NULL, client_uuid CHAR(36), provisional BOOL`
- Unique `(assignment_id, client_uuid)` (offline idempotency). Index `(task_slot_id, kind)`.

### site_approval_links
`id, task_id, token_hash UNIQUE, expires_at, max_uses, used_count, created_by`

### qr_tokens (ephemeral, may live in Redis only) — `task_id, nonce, expires_at, signature`

### task_evidence 📜
`id, ulid, task_slot_id, assignment_id, form_field_key NULL, category (before, after, other, form), storage_path_original, storage_path_display, mime, bytes, sha256 CHAR(64), phash BIGINT UNSIGNED NULL, captured_at_device, received_at, location POINT NULL, accuracy_m, client_uuid, superseded_by_id NULL`
- Unique `(assignment_id, client_uuid)`; index `sha256`; index `phash` (+ BK-tree/LSH job for similarity).

## 7. SOP & forms

### sop_templates / form_templates
`id, ulid, organization_id NULL (NULL=platform library), key, name JSON, service_type_id NULL, status, latest_version_id`

### sop_versions / form_versions 📜 (immutable once published)
`id, template_id, version INT, schema JSON, status (draft, published, retired), published_at, published_by, schema_hash CHAR(64)` — unique `(template_id, version)`. Drafts editable; published rows locked.

### form_responses
`id, ulid, task_slot_id, form_version_id, answers JSON, status (draft, submitted, superseded), submitted_at, client_uuid, supersedes_id NULL` — unique `(task_slot_id, client_uuid)`.

### form_alerts — rule outcomes `(form_response_id, rule_key, severity, notified_at)`.

## 8. Review, cancellation, extensions

### review_actions 📜
`id, task_slot_id, action (approve, request_correction, reject, auto_approve), actor_user_id NULL, reason_code, note, items JSON, created_at`

### cancellation_policies / cancellation_policy_versions
`versions: id, policy_id, version, rules JSON, effective_from, approved_by` — referenced by snapshot.

### cancellations 📜
`id, ulid, assignment_id, cancelled_by_type (worker, requester, platform), actor_user_id, timing_bucket (early, late, after_arrival), reason_code, is_emergency BOOL, policy_version_id, compensation_iqd BIGINT, reliability_effect, created_at` — unique `assignment_id`.

### extension_requests
`id, ulid, assignment_id, original_minutes, additional_minutes, additional_pay_iqd, new_total_iqd, requested_by_type, worker_decision, worker_decided_at, requester_decision, requester_decided_by, status, budget_check JSON`

## 9. Finance (worker side) — see FINANCIAL_RULES.md

### worker_receivables
`id, ulid, task_slot_id UNIQUE, assignment_id, organization_id (payer), worker_profile_id, currency, total_iqd BIGINT, recorded_paid_iqd BIGINT, confirmed_paid_iqd BIGINT, status, due_at, overdue_flag BOOL, dispute_open BOOL, created_at, closed_at, lock_version`
- Index `(organization_id, status, due_at)`, `(worker_profile_id, status)`.

### receivable_lines 📜
`id, receivable_id, kind (agreed, overtime, cancellation_compensation, adjustment), amount_iqd BIGINT (signed for adjustments), source_type, source_id, created_at` — unique `(receivable_id, kind, source_type, source_id)`.

### direct_payment_records 📜
`id, ulid, receivable_id, recorded_by_user_id, amount_iqd, method (cash, bank_transfer, zaincash, qi_card, other), paid_on DATE, reference, proof_path NULL, idempotency_key, voided_by_record_id NULL, created_at` — unique `(receivable_id, idempotency_key)`.

### payment_confirmations 📜
`id, ulid, receivable_id, direct_payment_record_id NULL, worker_user_id, confirmed_amount_iqd, outcome (confirmed_full, confirmed_partial, not_received), note, idempotency_key, created_at`

## 10. Platform revenue

### commission_rules
`id, ulid, rule_type (percentage, fixed, organization, retailer, service, promotional, volume_tier, exemption), payer_model (requester, worker, shared), worker_share_pct DECIMAL(9,4) NULL, rate_pct DECIMAL(9,4) NULL, fixed_iqd BIGINT NULL, organization_id NULL, retail_location_id NULL, service_type_id NULL, tiers JSON NULL, priority INT, valid_from, valid_to NULL, status (draft, active, retired), approved_by, version`
- Index `(status, rule_type, valid_from)`.

### commission_snapshots 📜 (at booking)
`id, assignment_id UNIQUE, rule_ids JSON, payer_model, base_iqd, rate_pct, fixed_iqd, computed_iqd, requester_share_iqd, worker_share_iqd, computed_at`

### commission_records 📜
`id, ulid, task_slot_id, assignment_id, organization_id (payer), kind (task, overtime, adjustment), base_iqd, amount_iqd, payer_model, earned_at, period CHAR(7) 'YYYY-MM', invoice_line_id NULL, reverses_id NULL`
- **Unique `(task_slot_id, kind, source_key)`**. Index `(organization_id, period, invoice_line_id)`.

### invoices
`id, ulid, number VARCHAR(30) UNIQUE (RG-INV-YYYYMM-000123), organization_id, kind (regular, supplementary), period CHAR(7), issue_date, due_date, subtotal_iqd, discount_iqd, tax_iqd, total_iqd, paid_iqd, status (draft, issued, partially_paid, paid, void), pdf_path, issued_at, voided_by_credit_note_id NULL`
- **Unique `(organization_id, period, kind, sequence_in_period)`** where regular invoices have sequence 1 — guarantees one regular invoice per org per month.

### invoice_lines 📜
`id, invoice_id, commission_record_id UNIQUE NULL, description JSON, quantity, unit_iqd, amount_iqd, task_ulid, slot_ulid`

### credit_notes, invoice_adjustments 📜 — reference invoice; never modify issued invoice rows.

### platform_collections 📜
`id, ulid, organization_id, amount_iqd, method, received_on, reference, recorded_by, idempotency_key UNIQUE`

### collection_allocations 📜
`id, collection_id, invoice_id, amount_iqd` — unique `(collection_id, invoice_id)`.

### credit_limits
`id, organization_id UNIQUE, limit_iqd BIGINT, policy (block_publish, block_confirm, warn_only), set_by, set_at, notes` (+ `credit_limit_history` 📜).

### credit_reservations
`id, organization_id, assignment_id UNIQUE, amount_iqd, status (reserved, converted, released), released_reason, created_at, updated_at` — index `(organization_id, status)`.

## 11. Budgets & approvals (Phase 5)

### budgets 🔒
`id, ulid, organization_id, scope_type (organization, branch, region, department, brand, campaign), scope_id, period_start, period_end, allocated_iqd, status`

### budget_entries 📜 (ledger)
`id, budget_id, bucket_from (NULL, reserved, approved, paid), bucket_to (reserved, approved, paid, released), amount_iqd, source_type, source_id, created_at` — **unique `(budget_id, source_type, source_id, bucket_to)`** prevents double counting. Balances are sums.

### approval_workflows 🔒, approval_steps 🔒
`approval_steps: id, workflow_id, sequence, mode (any, all), approver_rule JSON (role/scope/amount), expiry_hours, escalate_to_rule JSON`

### approval_requests 🔒 / approval_decisions 📜 / delegations 🔒
`approval_requests: id, ulid, organization_id, subject_type, subject_id, workflow_id, status, requested_by_membership_id, current_step` — unique open request per subject.

## 12. Trust, engagement & growth

- **disputes**: `id, ulid, type, task_slot_id NULL, receivable_id NULL, rating_id NULL, opened_by_user_id, against_party_type, claim_amount_iqd NULL, status, assigned_to_user_id, decision JSON, decided_at, appeal_of_id NULL` + `dispute_parties`, `dispute_evidence 📜`, `dispute_messages 📜`, `dispute_decisions 📜`.
- **ratings**: `id, task_slot_id, rater_type (requester, worker), rater_user_id, ratee_type, ratee_id, scores JSON, comment, submitted_at, revealed_at` — unique `(task_slot_id, rater_type)`.
- **rating_appeals** → dispute.
- **reliability_events 📜**: `id, worker_profile_id NULL, organization_id NULL, kind, weight, source_type, source_id, occurred_at` — unique `(kind, source_type, source_id)`.
- **conversations**, **conversation_participants**, **messages** (`id, conversation_id, sender_user_id, body_enc, kind, attachment_id, created_at`), **message_reads**.
- **notifications**, **notification_deliveries** (`channel, status, provider_id, attempts`), **notification_preferences** — unique dedupe `(user_id, dedupe_key)`.
- **courses, lessons, quizzes, quiz_questions, quiz_attempts, enrollments, certificates (`code UNIQUE`), worker_levels_history**.
- **referral_codes (`code UNIQUE`), referrals (unique referee), referral_rewards** (non-cash: commission discount records).
- **crm_leads, crm_contacts, crm_activities, crm_offers** (platform-internal).
- **risk_signals** (`id, subject_type, subject_id, kind, severity, data JSON, status`), **risk_cases**.

## 13. Platform

- **settings**: `id, key UNIQUE, value JSON, value_type, status (approved, proposed), allows_org_override BOOL, updated_by, updated_at` + **settings_history 📜**.
- **policy_sets / policy_set_versions** (cancellation, matching weights, reliability formula) with `effective_from`.
- **feature_flags**: `key UNIQUE, enabled BOOL, scope JSON`.
- **audit_events 📜**: `id, ulid, occurred_at, actor_user_id, actor_type, context_org_id, action, entity_type, entity_id, before JSON, after JSON, ip VARBINARY(16), user_agent, device_id, request_id, prev_hash CHAR(64), hash CHAR(64)` — index `(entity_type, entity_id)`, `(context_org_id, occurred_at)`, `(actor_user_id, occurred_at)`. Partition by month. Hash chain verified nightly.
- **idempotency_keys**: `user_id, key, request_hash, response_code, response_body, expires_at` — PK `(user_id, key)`.
- **sync_batches**: `id, device_id, idempotency_key, ops_count, applied, conflicts, received_at`.

## 14. Retention (summary — authoritative in SECURITY_POLICY §8)

| Data | Retention [PROPOSED, legal to confirm] |
|---|---|
| OTP challenges | 30 days |
| Location samples during tasks | 90 days, then aggregate |
| Evidence originals | 24 months after task close, or dispute close + 12 months |
| ID document files | Until 90 days after account closure; hash kept |
| Financial records, invoices | 7 years minimum (legal to confirm Iraqi requirement) |
| Audit events | 7 years |
| Messages | 24 months |

## 15. Migration plan

Migrations created per module in Phase order; every migration reversible in dev; production migrations reviewed for lock impact (use `ALGORITHM=INSTANT/INPLACE` where possible). A schema lint in CI checks: money columns are BIGINT, no FLOAT/DOUBLE, tenant tables have `organization_id` index, append-only tables have no `updated_at`.
