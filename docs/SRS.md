# RafGo — Software Requirements Specification (SRS)

Version 0.1 · Phase 0 draft · Conforms loosely to ISO/IEC/IEEE 29148 structure.

**Conventions**
- Each requirement has a stable ID `REQ-<AREA>-<NNN>`. IDs are referenced by `REQUIREMENTS_TRACEABILITY_MATRIX.md`, tests (`@covers REQ-…` annotations) and PR descriptions. IDs are never reused.
- Priority: **M** = must for release 1, **P** = must for pilot cut (subset of M), **S** = should, **F** = future (design for, do not build).
- "Policy" means a value read from the Settings Engine (`REQ-SET-*`), never hard-coded (MDP §44).
- MDP = Master Development Prompt v1.0.

---

## 1. Scope and definitions

| Term | Definition |
|---|---|
| Requester | Organization (FMCG company or retailer) that posts a task and pays the worker directly |
| Worker / Merchandiser | Independent individual who performs task slots |
| Task | A unit of requested work at one location and time window, with N **slots** |
| Slot | One worker position on a task. Assignment = worker bound to slot |
| Booking | Confirmed assignment of a worker to a slot; freezes pay, terms, SOP version, commission rule |
| Site approver | Person authorized to confirm arrival/start at the location |
| Receivable | Amount the requester owes the worker for an approved slot (tracked, not processed) |
| Commission record | Amount the requester (by default) owes RafGo for an approved slot |
| Tenant | An organization. Data private to it is tenant-scoped |

## 2. System context

```
[Worker (Mobile)]   [Business user (Mobile/Web)]   [Platform staff (Admin Web)]
        \                    |                              /
         \------------- HTTPS /api/v1 + WSS ---------------/
                             |
                 [RafGo Laravel modular monolith]
     MySQL 8 (spatial) · Redis (cache/queues/locks) · S3-compatible storage
     FCM · Email (SMTP/API) · SMS OTP provider · Maps provider · (opt) WhatsApp BSP
```

---

## 3. Identity, accounts and sessions (Phase 1)

| ID | Requirement | Pri |
|---|---|---|
| REQ-ACC-001 | Users register and log in with an Iraqi mobile number verified by OTP. OTP: 6 digits, TTL policy (default 5 min), max attempts policy (default 5), resend cooldown (default 60 s), rate limited per number, device and IP. | P |
| REQ-ACC-002 | Optional email, verifiable by link. Optional password for web login; MFA (TOTP) mandatory for platform staff and optional for business users. | P |
| REQ-ACC-003 | One personal account per person (unique verified phone). Duplicate account signals feed the Risk Center (REQ-RSK-004). | P |
| REQ-ACC-004 | A person may hold: zero or one worker profile, and memberships in many organizations, each with its own roles. | P |
| REQ-ACC-005 | Account switching: the client selects an *active context* (worker or organization X). The server validates membership on **every** request; the context header is a hint, never trusted alone (MDP §7). | P |
| REQ-ACC-006 | Token auth via Laravel Sanctum personal access tokens for mobile; SPA cookie auth for web. Tokens are per device, revocable, listed in "My devices". | P |
| REQ-ACC-007 | Device registration: device id, platform, app version, push token, integrity signals (REQ-ATT-009). | P |
| REQ-ACC-008 | Account deletion workflow: user request → grace period (policy, default 30 days) → anonymize PII; retain financial/audit records per retention policy (SECURITY_POLICY §8). | M |
| REQ-ACC-009 | Session security: refresh/rotate tokens, revoke all on phone change, lock after repeated failures, notify on new device login. | P |

## 4. Organizations, tenancy and RBAC (Phase 1)

| ID | Requirement | Pri |
|---|---|---|
| REQ-TEN-001 | Organization types: `fmcg_company`, `retailer`, `retail_chain` (retailer with branches). An organization has branches, each with geo point, address, manager, working hours. | P |
| REQ-TEN-002 | Any verified user may create a new organization and becomes its Company Owner. | P |
| REQ-TEN-003 | Invitations by phone with role(s) and scope (whole org, branch list, region list, campaign list). | P |
| REQ-TEN-004 | Every tenant-scoped table carries `organization_id`; all queries go through a tenant scope that derives the org from the authenticated membership. Cross-tenant reads return 404, not 403, to avoid enumeration. | P |
| REQ-TEN-005 | Marketplace-public data (published task cards, public worker passport, verified retail directory entries) is separated from tenant-private data (internal notes, budgets, reports, customer lists, prices). | P |
| REQ-TEN-006 | Conflict of interest: a user may not approve, review, rate or record payment for a slot they performed themselves, or that was performed by an account they share a device/identity signal with (flag to Risk). | P |
| REQ-RBAC-001 | Flexible RBAC: system roles (MDP §9) seeded; organizations can clone and customize roles from a permission catalog. | P |
| REQ-RBAC-002 | Permission scopes: organization, branch, region, campaign, and function (permission key). Evaluated server-side by policies. | P |
| REQ-RBAC-003 | Platform roles are separate from organization roles and never granted via org membership. | P |
| REQ-RBAC-004 | Every sensitive permission has an automated allow + deny test (PERMISSIONS_MATRIX). | P |
| REQ-RBAC-005 | Role changes and grants are audit-logged with before/after. | P |

## 5. Registration and verification (Phase 1)

| ID | Requirement | Pri |
|---|---|---|
| REQ-VER-001 | Worker profile fields per MDP §8 (4-part name, photo, phone, email opt., DOB, governorate/area, private home location, preferred work areas, experience years, past experience, skills, certificates, transport mode, weekly availability, bio, portfolio photos). | P |
| REQ-VER-002 | Minimum age policy (default 18) enforced from DOB and confirmed against ID document by verification officer. | P |
| REQ-VER-003 | ID documents and exact home location are stored privately (encrypted at rest, private bucket) and are never returned by any business/worker-facing endpoint. Only Verification Officer / authorized platform roles can view, and each view is audit-logged. | P |
| REQ-VER-004 | Company registration fields per MDP §8 (legal + trade name, logo, registration docs, address, branches, brands, categories, account admin, users, billing info). | P |
| REQ-VER-005 | Retailer registration supports single stores and chains with multiple branches. | P |
| REQ-VER-006 | Verification states: Registered → Profile Incomplete → Verification Pending → Under Review → Verified / Rejected; Verified ↔ Suspended. Transitions recorded with actor and reason. | P |
| REQ-VER-007 | Unverified users may browse; unverified workers cannot book/apply; unverified orgs cannot publish. | P |
| REQ-VER-008 | Verification Center in Admin: queue, filters, document viewer with watermark, checklist, approve/reject with reason templates, request more info, SLA timers. | P |
| REQ-VER-009 | Re-verification triggers (name/DOB/ID change) move status back to Under Review without deleting history. | M |

## 6. Retail Network directory (Phase 1)

| ID | Requirement | Pri |
|---|---|---|
| REQ-RTL-001 | Each store and branch has a unique, immutable public Retail ID (format `RG-<GOV>-<base32 6>` **[PROPOSED]**). | P |
| REQ-RTL-002 | Fields per MDP §23 (name ar/en, type, governorate, district, point, address, hours, photos, categories, approximate size, branches, authorized contacts, verification status). | P |
| REQ-RTL-003 | Contributions by admin, companies, workers and owners; non-admin contributions start `unverified`. | P |
| REQ-RTL-004 | Duplicate detection on create: normalized Arabic/English name similarity + geographic proximity (default 75 m policy) → suggest existing record; hard block on exact normalized name within 25 m. | P |
| REQ-RTL-005 | Arabic name normalization (alef variants, ta marbuta/ha, ya/alef maqsura, tatweel, diacritics, common prefixes like "سوبر ماركت/هايبر"). | P |
| REQ-RTL-006 | Manual review queue and record merge preserving both IDs (old ID redirects to survivor). | M |
| REQ-RTL-007 | Claim Business: owner proves control (document + phone/visit) → becomes retailer org linked to the location. | M |
| REQ-RTL-008 | Tasks may target an unregistered location created ad hoc, requiring site approval by authorized supervisor or a secure, expiring, single-use site-approval link. | P |
| REQ-RTL-009 | A company's list of serviced stores, prices and reports are tenant-private and never exposed to competitors. | P |
| REQ-RTL-010 | Excel import of locations with dry-run validation and dedupe report. | M |
| REQ-RTL-011 | Optional contribution rewards (non-monetary or commission discount; no wallet). | S |

## 7. Task engine (Phase 2)

| ID | Requirement | Pri |
|---|---|---|
| REQ-TSK-001 | Single unified task engine; types: Single, Recurring, Group, Multi-Location Campaign, Route; `is_urgent` is an attribute, not a type. | P |
| REQ-TSK-002 | Task fields per MDP §10 (title, service type, description, requesting org, brand, products, location, branch, coordinates, start date/time, end time, required workers, compensation per worker, skills, experience, min rating, assignment method, SOP template, dynamic form, photo requirements, attachments, site approver, quality approver, payment terms, cancellation terms, budget, campaign, priority, internal approval requirement). | P |
| REQ-TSK-003 | Drafts, templates, duplicate task, and Excel bulk import (dry run + row errors). | M |
| REQ-TSK-004 | Recurring tasks generate concrete task occurrences from an RRULE-like schedule within a horizon (policy, default 14 days); edits apply to future unbooked occurrences only. | M |
| REQ-TSK-005 | Route tasks: ordered list of stops (locations) for one worker, each stop with its own check-in/evidence. | M |
| REQ-TSK-006 | Before booking, the worker sees all terms: pay, duration, payment term and computed due date, cancellation terms, SOP summary, required evidence, approval window (MDP §10, §16, §18). The exact terms shown are hashed and stored with the booking. | P |
| REQ-TSK-007 | Publishing requires: org verified, internal approvals complete (REQ-APR-005), budget reservation success if budgets enabled, credit reservation success (REQ-BIL-006). | P |
| REQ-TSK-008 | Pay and duration cannot be changed unilaterally after any slot is booked; changes go through the extension/amendment flow (REQ-OVT-*). | P |

## 8. Assignment, booking and calendar (Phase 2)

| ID | Requirement | Pri |
|---|---|---|
| REQ-ASG-001 | Instant booking: first eligible worker to accept gets a free slot. | P |
| REQ-ASG-002 | Application & approval: workers apply; requester selects; selection expiry (policy) returns slot to pool. | P |
| REQ-ASG-003 | Direct assignment: requester offers to a specific worker; offer expires (policy); worker accepts/declines. | P |
| REQ-ASG-004 | Atomic booking: slot allocation in a DB transaction with row lock (`SELECT … FOR UPDATE` on task row) + unique constraint `(task_slot_id)` on active assignment + unique `(task_id, worker_id)`; Redis lock as a throttle only, never the source of truth. | P |
| REQ-ASG-005 | Never exceed required workers, never double-book a worker in overlapping time windows, even under hundreds of concurrent accepts. Verified by MySQL concurrency tests (AT-15/16/17). | P |
| REQ-ASG-006 | Schedule conflict detection includes travel-time buffer between consecutive bookings (policy default: estimated drive time, min 30 min). | M |
| REQ-ASG-007 | Eligibility rules evaluated server-side: verified, age, skills, min rating (new workers without rating are eligible unless the requester explicitly opts out **[PROPOSED]**), required training, not blocked, not conflicting, within distance limit if set. | P |
| REQ-ASG-008 | Waiting list per task; when a slot frees, next eligible waitlisted worker is offered with a timed hold. | M |
| REQ-ASG-009 | Favorite workers per organization; direct offers to favorites; "favorites first" notification window. | M |
| REQ-ASG-010 | Replacement worker flow after cancellation/no-show. | M |
| REQ-ASG-011 | Booking expiration for unconfirmed holds. | P |
| REQ-ASG-012 | Worker calendar (bookings, availability) and requester calendar views; ICS export **[PROPOSED]**. | M |
| REQ-ASG-013 | All booking mutation endpoints accept an `Idempotency-Key`. | P |

## 9. Matching and notification waves (Phase 2)

| ID | Requirement | Pri |
|---|---|---|
| REQ-MAT-001 | Rule-based score using: distance, preferred areas, skills, availability, experience, rating, reliability, existing bookings, training. Weights are policy. | P |
| REQ-MAT-002 | Feed shows nearby suitable tasks by default; worker can search other areas/governorates. | P |
| REQ-MAT-003 | Geographic notification waves: 1 km at publish, 3 km @5 min, 5 km @10 min, 10 km @20 min, wider @30 min (policy). Stops when filled. Urgent tasks may compress the schedule (policy). | P |
| REQ-MAT-004 | Worker location used for matching = home/preferred area or last location shared voluntarily for the feed; **no continuous tracking outside an active task** (MDP §12). | P |
| REQ-MAT-005 | New-worker fairness: workers with no ratings receive a neutral prior and a share of exposure (policy). | P |
| REQ-MAT-006 | Store matching features and outcomes (offered, viewed, applied, booked, completed) for future AI matching/pricing, without unnecessary PII. | M |

## 10. Attendance and geofencing (Phase 3)

| ID | Requirement | Pri |
|---|---|---|
| REQ-ATT-001 | Check-in allowed within geofence radius (policy default 20 m) of task location, accounting for reported GPS accuracy (rule: `distance - accuracy ≤ radius`, accuracy cap policy default 50 m). | P |
| REQ-ATT-002 | Early check-in window (policy default 15 min before scheduled start). | P |
| REQ-ATT-003 | Server timestamp is authoritative; device time recorded separately. | P |
| REQ-ATT-004 | Fallback when GPS weak indoors: dynamic QR (rotating, signed, 30 s TTL) shown by site approver, or 6-digit OTP sent to site approver, or supervisor manual approval with reason. Each is a documented exception. | P |
| REQ-ATT-005 | Independent timestamps: scheduled start, actual arrival, site approval, actual work start, actual work end, submission time, final approval time. | P |
| REQ-ATT-006 | Delays caused by site approver (arrival → approval gap) are attributed to the site, not the worker, in punctuality/reliability. | P |
| REQ-ATT-007 | Location sampling only while a task is active (checked-in → checked-out), configurable interval, battery aware. | M |
| REQ-ATT-008 | GPS mismatch alone is never treated as fraud; it produces a risk signal for review. | P |
| REQ-ATT-009 | Device integrity signals (Play Integrity / App Attest), mock-location detection, rooted/jailbroken flags recorded as signals. | M |

## 11. Photo evidence (Phase 3)

| ID | Requirement | Pri |
|---|---|---|
| REQ-EVD-001 | In-app camera capture only for required evidence (gallery disabled by default, policy). | P |
| REQ-EVD-002 | Each photo bound to task slot + worker + category (before/after/other) with capture time (device + server receive), location, accuracy. | P |
| REQ-EVD-003 | Original stored unmodified in private bucket; SHA-256 stored; derived compressed versions for display. | P |
| REQ-EVD-004 | Perceptual hash (pHash) to detect duplicate/similar images across tasks; matches create risk signals. | M |
| REQ-EVD-005 | Configurable requirements per task/SOP step: min count per category, reference images, instructions. | P |
| REQ-EVD-006 | Submission blocked until mandatory evidence and fields are complete (server-validated). | P |
| REQ-EVD-007 | Resumable/retry upload; idempotent by client-generated UUID + hash. | P |
| REQ-EVD-008 | Before/after comparison view for reviewers. | P |
| REQ-EVD-009 | Privacy notice on capture (avoid faces/customers); face blurring **[F]**. | S |
| REQ-EVD-010 | Access via short-lived signed URLs only, scoped to authorized viewers. | P |

## 12. SOP and dynamic forms (Phase 3)

| ID | Requirement | Pri |
|---|---|---|
| REQ-SOP-001 | Field types: text, number, currency, yes/no, single choice, multiple choice, date, time, photo, video, barcode, rating, signature, geolocation, checklist, repeating product group. | P |
| REQ-SOP-002 | Conditional logic (show/require/skip), required fields, validation rules (min/max/regex/count), drag-and-drop ordering, instructions, reference images. | P |
| REQ-SOP-003 | Versioning: drafts, publish, immutable published versions; template library (platform + org). | P |
| REQ-SOP-004 | A booked task freezes the exact SOP and form version; later edits never alter it. | P |
| REQ-SOP-005 | Same JSON schema evaluated by Flutter, Vue and Laravel (server is final validator). | P |
| REQ-SOP-006 | Rule-based alerts (e.g., price below X, stock-out reported) → notify configured roles. | M |
| REQ-SOP-007 | 12 starter templates: Merchandising, Inventory Audit, Price Monitoring, Expiry Audit, Competitor Analysis, Planogram Audit, Product Availability, Promotion Campaign, Mystery Shopper, Market Survey, POSM Audit, New Product Launch. | M |

## 13. Offline mode (Phase 3)

| ID | Requirement | Pri |
|---|---|---|
| REQ-OFF-001 | Offline allowed: view booked tasks, view SOP, fill forms, capture photos, store location/time provisionally, encrypted local storage (SQLCipher/Drift + secure keystore). | P |
| REQ-OFF-002 | Offline forbidden: accept new tasks, final approval, final financial confirmation. | P |
| REQ-OFF-003 | Sync engine: outbox queue, retries with backoff, idempotency keys, conflict resolution (server wins for state; client data merged per field with audit), upload queue, sync status UI, duplicate prevention. | P |
| REQ-OFF-004 | UI clearly distinguishes provisional (device) vs server-confirmed records. | P |
| REQ-OFF-005 | Offline check-in records are provisional and must be validated server-side on sync (time skew bounds, location, signed QR). | P |

## 14. Review and approval of work (Phase 3)

| ID | Requirement | Pri |
|---|---|---|
| REQ-REV-001 | Actions: approve, request correction (must cite specific items + reason), reject with reason, open dispute. | P |
| REQ-REV-002 | Auto-approval after review window (policy default 24 h, disclosed before booking) if: evidence complete, mandatory fields complete, no open dispute, no blocking risk hold. | P |
| REQ-REV-003 | Correction requests are limited (policy: max 2 rounds; each round restarts a shorter window, default 12 h) so they cannot hold earnings indefinitely. | P |
| REQ-REV-004 | Manual vs auto approval race resolved by optimistic locking on the slot's approval state; exactly one wins; tested (AT-27/28). | P |
| REQ-REV-005 | A reviewer cannot approve work they performed (REQ-TEN-006). | P |

## 15. Overtime, amendments and cancellation (Phase 3–4)

| ID | Requirement | Pri |
|---|---|---|
| REQ-OVT-001 | Extension request with original duration, additional duration, additional pay, updated total; requires worker consent AND authorized requester approval; validates schedule conflicts and budget. | M |
| REQ-OVT-002 | No unilateral change to pay/duration after booking. | P |
| REQ-CAN-001 | Cancellation policy engine: versioned rule sets keyed by who cancels (worker/requester/platform), timing bucket (early/late/after arrival), reason (incl. emergency), producing compensation and reliability effects. Values are policy, not code. | P |
| REQ-CAN-002 | No-show detection: no check-in by start + grace (policy) → `no_show` pending confirmation by site/requester; worker can contest. | P |
| REQ-CAN-003 | Exceptions and appeals route into Dispute Center. | M |
| REQ-CAN-004 | Cancellation releases budget and credit reservations according to rules (REQ-BIL-007). | P |

## 16. Financial tracking, commission, billing (Phase 4) — see `FINANCIAL_RULES.md`

| ID | Requirement | Pri |
|---|---|---|
| REQ-FIN-001 | On approval, create exactly one worker receivable per slot (agreed + approved overtime + cancellation compensation as separate lines). | P |
| REQ-FIN-002 | Due date computed from payment term snapshot (Immediate, End of Day, Weekly, Biweekly, Monthly, Custom N days). | P |
| REQ-FIN-003 | Requester records off-platform payments (amount, method, date, reference, optional proof); partial payments supported. | P |
| REQ-FIN-004 | Worker confirms full/partial receipt or disputes. Requester record alone is not proof (MDP §18). | P |
| REQ-FIN-005 | Receivable statuses: due, overdue, partially_paid_recorded, partially_confirmed, paid_confirmed, disputed, written_off(admin, audited). | P |
| REQ-FIN-006 | No wallet, no balance held, no transfer, no escrow; feature flags `wallet=false`, `money_transfer=false` enforced in code paths. | P |
| REQ-COM-001 | Commission rule types: percentage, fixed, company-specific, retailer-specific, service-based, promotional (date-bounded), volume-based (tiered), exemptions. Resolution precedence documented. | P |
| REQ-COM-002 | Payer models: requester_pays (active), worker_pays, shared (inactive until enabled by admin with owner approval). | P |
| REQ-COM-003 | Rule + computed values snapshotted at booking; recomputed only on approved amendments, never retroactively from rule changes. | P |
| REQ-COM-004 | Commission becomes earned at task approval, independent of worker receipt confirmation. | P |
| REQ-COM-005 | Money as integer IQD (`BIGINT`), rates `DECIMAL(9,4)`, documented rounding (half-up to 1 IQD **[PROPOSED]**, or to 250 IQD — OD-08). | P |
| REQ-BIL-001 | Monthly invoice per payer org per period with per-task lines; unique `(organization_id, period)` for regular invoices. | P |
| REQ-BIL-002 | Credit notes, discounts, adjustments as separate documents; issued invoices immutable. | P |
| REQ-BIL-003 | Collection receipts (full/partial), allocation to invoices, accounts receivable, aging (0–30/31–60/61–90/90+), customer statements. | P |
| REQ-BIL-004 | PDF and Excel export of invoices/statements, Arabic and English. | P |
| REQ-BIL-005 | Credit limit per org; exposure = outstanding invoices + uninvoiced earned commission + reserved commission on open bookings. | P |
| REQ-BIL-006 | Over-limit: block new publish/confirm per policy; existing tasks can still be managed and settled. | P |
| REQ-BIL-007 | Reservations released on cancellation/expiry per rules. | P |
| REQ-BIL-008 | Idempotent generation: rerunning billing for a period never duplicates invoices, lines, commissions or receivables. | P |
| REQ-BIL-009 | Reports separate worker wages (off-platform GMV) from platform revenue. | P |
| REQ-BIL-010 | Tax fields on invoices ready (rate, tax id) but disabled until legal advice (OD-09). | M |

## 17. Campaigns, budgets, approvals, products, reports (Phase 5)

| ID | Requirement | Pri |
|---|---|---|
| REQ-CMP-001 | Campaigns: multiple locations, workers, dates, recurring visits, brands, products, supervisors, SOP templates, KPIs, bulk task generation, Excel import. | M |
| REQ-CMP-002 | Optional budgets by org, branch, region, department, brand, campaign, financial period. | M |
| REQ-CMP-003 | Budget figures: allocated, reserved, approved cost, paid cost, available = allocated − reserved − approved(unpaid) − paid; transitions move amounts between buckets exactly once (ledger-style budget entries). | M |
| REQ-APR-001 | Approval workflow engine: sequential, parallel, amount-based, role-based, branch-based, campaign-based rules; delegation; expiry; escalation; bulk approve; rejection reasons; return for correction. | M |
| REQ-APR-002 | Unified Approval Center on mobile and web. | M |
| REQ-APR-003 | Organizations can enable/disable workflows. | M |
| REQ-APR-004 | Approver cannot approve own request. | M |
| REQ-APR-005 | A task needing approval cannot publish until all required approvals complete. | P |
| REQ-PRD-001 | Optional product catalog per org: brands, categories, products, SKU, barcode, images, packaging, UoM, reference price, display and storage instructions, planogram, Excel import, barcode scanning. Not an inventory/ERP. | M |
| REQ-PRD-002 | Public read API for future external integration (API keys per org, scoped). | S |
| REQ-RPT-001 | KPIs per MDP §37 computed from actual data only, filterable by date, governorate, area, company, branch, brand, campaign, service type; PDF/Excel export. | M |
| REQ-RPT-002 | Reporting reads from read replica / summary tables refreshed by jobs. | M |

## 18. Messaging and notifications (Phases 2 & 6)

| ID | Requirement | Pri |
|---|---|---|
| REQ-NTF-001 | Notification Center: in-app, push (FCM), email; SMS and WhatsApp Business optional adapters. | P |
| REQ-NTF-002 | Preferences per category and channel (mandatory transactional ones cannot be fully disabled). | P |
| REQ-NTF-003 | Delivery tracking and dedup key per (user, event, entity). | P |
| REQ-MSG-001 | Direct, task, campaign group and support conversations; images, documents, voice; read receipts; WebSocket delivery with push fallback. | M |
| REQ-MSG-002 | Phone numbers hidden until booking confirmed; then visible only to authorized parties of that booking. Home address and ID never exposed. Message content scanned for phone numbers pre-booking (mask + warn) **[PROPOSED]**. | P |
| REQ-MSG-003 | WebSocket channels authorized server-side per conversation membership. | P |

## 19. Ratings and reliability (Phase 6)

| ID | Requirement | Pri |
|---|---|---|
| REQ-RAT-001 | Mutual double-blind ratings: worker criteria (quality, punctuality, SOP compliance, conduct, completion) and requester criteria (payment reliability, instruction clarity, conduct, working conditions, approval speed). Revealed when both submitted or window (policy 7 days) expires. | M |
| REQ-RAT-002 | Rating appeals via Dispute Center. | M |
| REQ-RAT-003 | Reliability score from factual events (completed, late, no-show, cancellations by bucket, receivable confirmations) with documented formula; declining offers or inactivity never penalized. | M |
| REQ-RAT-004 | Before booking, workers see the company's revealed rating and its payment record (share paid on time, usual days from approval to payment) from ledger facts only; below a minimum sample only "not enough payments" is shown. | M |

## 20. Academy and Passport (Phase 6)

| ID | Requirement | Pri |
|---|---|---|
| REQ-ACD-001 | Courses, lessons (video, document), quizzes with passing scores, progress, completion certificates (verifiable code; not represented as externally accredited). | M |
| REQ-ACD-002 | Company-specific courses and training eligibility rules on tasks. | M |
| REQ-ACD-003 | Mandatory basic orientation (app + safety). | P |
| REQ-ACD-004 | Levels Trainee/Bronze/Silver/Gold/Platinum with configurable criteria. | M |
| REQ-PSP-001 | Passport: verified skills, level, completed tasks, hours, experience, ratings, certificates, reliability, achievements, approved portfolio; company names hidden unless company consents. | M |
| REQ-PSP-002 | Optional gamification; never creates work obligations. | S |

## 21. Disputes, risk, referrals, CRM (Phase 6)

| ID | Requirement | Pri |
|---|---|---|
| REQ-DSP-001 | Dispute types: attendance, quality, payment, cancellation, overtime, rating appeal, safety. | M |
| REQ-DSP-002 | Lifecycle: open → typed → evidence → clarifications → assigned → review → decision → enforcement → closed → appeal (if allowed). | M |
| REQ-DSP-003 | Evidence and financial/history records immutable; corrections are new records referencing originals. | P |
| REQ-DSP-004 | Open dispute blocks auto-approval and pauses due-date overdue flags for disputed amount. | P |
| REQ-RSK-001 | Risk Center signals: suspicious location, duplicate/similar photos, duplicate accounts, device integrity, repeated no-shows, repeated late payments, suspicious payment confirmations, account abuse, repeated cancellations. | M |
| REQ-RSK-002 | Hard rule violations auto-blocked; suspicious cases go to human review; no financial penalty or permanent ban from an unconfirmed automated signal. | P |
| REQ-RSK-003 | Risk case management with assignment, notes, outcome, audit. | M |
| REQ-RSK-004 | Duplicate account detection (device, ID number hash, face photo similarity **[F]**). | M |
| REQ-REF-001 | Referral codes, worker/company invitations, configurable rewards (commission discounts, non-cash), qualification rules (e.g., first N approved tasks), fraud prevention; no wallet. | M |
| REQ-CRM-001 | Simple CRM: leads, contacts, pipeline stages, follow-ups, notes, commercial offers, conversion tracking. | M |

## 22. Admin, settings and audit (Phase 1 onwards)

| ID | Requirement | Pri |
|---|---|---|
| REQ-ADM-001 | Admin modules per MDP §33 (overview, companies, retailers, merchandisers, verification, retail network, tasks, campaigns, live ops, finance, invoices, collections, credit limits, disputes, risk, QC, academy, SOP templates, notifications, marketing, referrals, CRM, reports, settings, roles, audit log, system health, backups). | M |
| REQ-ADM-002 | Business dashboard modules per MDP §34, progressive disclosure: small markets see a simple UI; enterprise modules appear when enabled. | M |
| REQ-SET-001 | Settings engine: platform defaults → organization overrides (where allowed) → versioned policy sets with effective dates. Each change audit-logged; sensitive financial changes require two-person approval **[PROPOSED]**. | P |
| REQ-SET-002 | Initial settings per MDP §44, each tagged `approved` or `proposed` in seed data. | P |
| REQ-SET-003 | Feature flags for disabled capabilities (wallet, transfers, AI pricing, outsourcing). | P |
| REQ-AUD-001 | Immutable append-only audit events (actor, context org, action, entity, before/after, IP, device, request id, hash chain). | P |

## 23. Non-functional requirements

| ID | Requirement | Pri |
|---|---|---|
| REQ-NFR-001 | Security: OWASP ASVS L2, TLS 1.2+, Argon2id passwords, rate limiting, CSP, secure headers, secret manager, dependency scanning in CI. | P |
| REQ-NFR-002 | Tenant isolation tests for every tenant-scoped endpoint (IDOR, BAC, cross-tenant). | P |
| REQ-NFR-003 | Performance: p95 < 400 ms for core reads at 200 rps; booking endpoint correct at 500 concurrent requests. **[PROPOSED]** | M |
| REQ-NFR-004 | Availability 99.5% pilot / 99.9% GA; RPO ≤ 15 min, RTO ≤ 4 h **[PROPOSED]**. | M |
| REQ-NFR-005 | Encrypted backups, restore tested monthly (AT-51). | P |
| REQ-NFR-006 | Observability: structured JSON logs with request id, metrics, traces, error tracking, alerting. | P |
| REQ-NFR-007 | Localization: ar (RTL) + en (LTR) complete; ku (Sorani, RTL) keys and plural rules ready; numbers/dates localized; IQD formatting with tabular numerals. | P |
| REQ-NFR-008 | Accessibility WCAG 2.2 AA (web), 44 pt touch targets, dynamic text (mobile). | P |
| REQ-NFR-009 | API versioning `/api/v1`, OpenAPI 3.1 contract-first, breaking changes only in new major. | P |
| REQ-NFR-010 | Data retention policies per data class (SECURITY_POLICY §8). | M |
| REQ-NFR-011 | Horizontal scalability: stateless app nodes, Redis sessions/queues, object storage. | M |
| REQ-NFR-012 | No fake data or non-functional UI in production builds; seeders for demo are dev/staging only. | P |
