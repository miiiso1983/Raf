# RafGo — Master Product Requirements Document (PRD)

| Field | Value |
|---|---|
| Product | RafGo (رف كو) — *Connect. Work. Grow.* / *فرص أقرب، إنجاز أكبر* |
| Version | 0.1 (Phase 0 draft for owner review) |
| Source of truth | `docs/source/RafGo_Master_Development_Prompt_v1.0.md` (MDP), `docs/source/RafGo_Brand_Identity_v1.0.pdf` |
| Market | Iraq, launch city Baghdad. Currency IQD. Timezone Asia/Baghdad |
| Status | Draft, pending owner approval. Items marked **[PROPOSED]** are not decisions (see `DECISION_LOG.md`, `OPEN_DECISIONS.md`) |

Section references like **MDP §11** point to the master prompt. Every requirement ID used here (e.g. `REQ-ASG-003`) is listed in `REQUIREMENTS_TRACEABILITY_MATRIX.md`.

---

## 1. Problem

FMCG companies and retailers in Iraq need short-term field labour (merchandising, promotion, audits, price checks, launches) at specific stores, dates and hours. Today this is arranged by phone, WhatsApp groups and informal agents. The results are:

- Slow fill: a company cannot see who is available near a store right now.
- No proof of work: attendance and shelf execution are unverifiable.
- Payment friction: workers chase payments with no written record of what was agreed and when it is due.
- No reusable standard: every company re-invents its SOPs and checklists.
- No reputation: good workers and good payers cannot be distinguished.

## 2. Vision

A digital marketplace that connects FMCG companies, markets and hypermarkets with independent merchandisers to execute defined field tasks by location, time, pay and specialty, while documenting attendance, execution, approval and amounts owed (MDP §3).

## 3. Business model (summary — full detail in `BUSINESS_MODEL.md`)

- **Marketplace intermediary.** RafGo is not the employer of workers and does not pay salaries (MDP §4).
- **No money handling.** No wallets, deposits, withdrawals, transfers or escrow in release 1. The requester pays the worker directly, outside the platform. RafGo only records it.
- **Revenue = commission per task**, invoiced monthly to the requester. Launch model: *Requester Pays*, proposed rate 15% **[PROPOSED]**.
- **Free registration** for all parties at launch.
- Commission rules are snapshotted at booking and never changed retroactively.

## 4. Personas

| Persona | Arabic | Primary surface | Key jobs |
|---|---|---|---|
| Merchandiser (independent worker) | المروج | Mobile | Find nearby tasks, accept, check in, follow SOP, upload evidence, track what is owed, confirm receipt |
| FMCG company user (owner/admin/ops/supervisor/QC/accountant/marketing) | الشركة | Business web + Mobile | Post tasks/campaigns, choose workers, approve arrival & work, record payments, view reports, pay platform invoices |
| Retailer / chain user (owner/store manager) | السوق | Mobile + Business web | Same as company, plus act as **site approver** for work in their store |
| Store manager / site approver | مدير الفرع | Mobile | Approve arrival/start for work performed in their branch |
| Platform staff (super admin, ops, verification, support, disputes, finance, sales, quality, marketing, regional, auditor) | فريق المنصة | Admin web | Verify accounts, run operations, resolve disputes, invoice and collect commission, manage policies |

One person has **one personal account** and can hold several **memberships** (own worker profile + member of several organizations) and switch between them without logging out (MDP §7).

## 5. Product surfaces (MDP §6)

1. **RafGo Mobile** (Flutter, iOS + Android) — single app, UI adapts to the active account and permissions.
2. **RafGo Business** (Vue 3 + TypeScript web) — companies and retailers.
3. **RafGo Admin** (Vue 3 + TypeScript web) — platform staff.

All three use one Laravel backend, one MySQL database and one versioned REST API (`/api/v1`).

## 6. Scope of release 1 (all phases 1–7, MDP §41)

| # | Capability | Phase | Spec |
|---|---|---|---|
| 1 | Accounts, OTP auth, multi-membership, account switching | 1 | SRS §3 |
| 2 | Organizations, branches, multi-tenancy, RBAC | 1 | SRS §4, `PERMISSIONS_MATRIX.md` |
| 3 | Verification Center (workers, companies, retailers) | 1 | SRS §5 |
| 4 | Localization ar/en (+ku architecture), light/dark | 1 | `UI_UX_DESIGN_SYSTEM.md` |
| 5 | Retail Network directory, Retail ID, dedupe, claim | 1 | SRS §6 |
| 6 | Task engine (6 types, urgent flag), templates, drafts, Excel import | 2 | SRS §7 |
| 7 | Assignment: instant booking, apply & approve, direct assignment; waitlists, favorites, replacements | 2 | SRS §8 |
| 8 | Rule-based matching + geographic notification waves | 2 | SRS §9 |
| 9 | Calendar, conflict + travel-time checks | 2 | SRS §8 |
| 10 | Notifications (in-app, push, email; SMS/WhatsApp optional) | 2 | SRS §17 |
| 11 | Attendance: GPS geofence 20 m, QR, OTP, supervisor approval, mock-location signals | 3 | SRS §10 |
| 12 | Before/after photo evidence, hashing, perceptual dedupe | 3 | SRS §11 |
| 13 | SOP + Dynamic Form builder, versioning, 12 starter templates | 3 | SRS §12 |
| 14 | Offline mode + sync engine | 3 | SRS §13 |
| 15 | Review: manual, correction, rejection, auto-approval 24 h | 3 | SRS §14 |
| 16 | Overtime/extension, cancellation policy engine, no-show | 3–4 | SRS §15 |
| 17 | Worker receivables, direct payment records, receipt confirmation | 4 | `FINANCIAL_RULES.md` |
| 18 | Commission engine, monthly invoices, collections, credit limits, AR aging | 4 | `FINANCIAL_RULES.md` |
| 19 | Campaigns, budgets, approval workflow engine, product catalog, advanced reports, bulk import | 5 | SRS §16 |
| 20 | Messaging, ratings, reliability, Academy, Passport, referrals, CRM, Risk Center, Dispute Center | 6 | SRS §17–22 |
| 21 | Security audit, perf, regression, store submission, pilot readiness | 7 | `TEST_PLAN.md`, `DEPLOYMENT_GUIDE.md` |

A limited **pilot** may launch before phases 5–6 complete, only with owner approval (MDP §41). See `DEVELOPMENT_ROADMAP.md` for the proposed pilot cut.

### Explicitly out of scope for release 1 (MDP §4, §38)

Wallets, money transfer, escrow, payment gateway collection of worker wages; outsourcing / managed workforce; AI pricing; AI matching; computer vision shelf analysis; white label; ERP integrations (API-ready only); multi-currency; subscription plans. The architecture must not block these.

## 7. Core user journeys

### J1 — Worker onboarding
Install → phone OTP → create personal account → choose "I'm a merchandiser" → fill profile (4-part name, photo, DOB ≥18, governorate/area, private home location, preferred areas, skills, experience, transport, weekly availability) → upload ID → status *Verification Pending* → may browse tasks but **cannot accept** until *Verified* → complete basic orientation course in Academy **[PROPOSED: required before first booking]**.

### J2 — Company onboarding
Register organization → legal + trade name, logo, registration docs, address, branches, brands, categories, billing info → invite users with roles → *Verification Pending* → may draft tasks but **cannot publish** until *Verified* → admin sets credit limit.

### J3 — Post and fill a task
Company creates task (or campaign generating many tasks) → internal approval if enabled → budget reservation + credit reservation → *Published* → matching sends notification waves (1 km → 3 → 5 → 10 → wider) → workers book (instant) / apply (approval) / receive direct offer → slots filled atomically → confirmed workers see contact details.

### J4 — Execute
Day-of reminders → worker checks in within geofence (or QR/OTP exception) → site approver confirms arrival / start → worker follows frozen SOP version, fills dynamic form, captures before/after photos (works offline) → submits.

### J5 — Review and owe
Company reviews: approve / request correction (specific, bounded) / reject with reason / dispute. No action within 24 h and all conditions met → auto-approve. Approval creates **worker receivable** and **commission record** (each exactly once).

### J6 — Pay and confirm
Company pays the worker outside RafGo → records payment (full/partial, method, reference, proof) → worker confirms or disputes → receivable closes when fully confirmed.

### J7 — Platform billing
Month end → one invoice per requester organization per period listing commission lines → sent (PDF) → collection receipts recorded by finance → AR aging; credit limit blocks new publishing when exceeded.

### J8 — Trust loop
Mutual blind ratings → reliability score from factual events → Passport → disputes and appeals through the Dispute Center → risk signals flagged for human review.

## 8. Non-functional requirements (summary — detail in SRS §23)

- **Security:** OWASP ASVS L2 target, server-side authorization on every request, tenant isolation, MFA for platform staff, signed URLs for private files, immutable audit log.
- **Correctness under concurrency:** no double booking, no overfilling slots under hundreds of concurrent accepts; tested on real MySQL.
- **Money:** integer minor units (IQD has no subunit in practice, stored as `BIGINT` IQD; rates as `DECIMAL(9,4)`), never floats; every financial write idempotent.
- **Availability target [PROPOSED]:** 99.5% monthly for pilot, 99.9% after GA.
- **Performance target [PROPOSED]:** p95 API < 400 ms at 200 rps; task feed < 600 ms within 10 km.
- **Localization:** Arabic RTL and English LTR complete at launch; Kurdish (Sorani) architecture ready.
- **Accessibility:** WCAG 2.2 AA for web; equivalent for mobile (44 pt targets, text scaling).
- **Offline:** field execution steps work without connectivity.
- **Privacy:** ID documents and exact home address never exposed to companies; phone numbers hidden until booking confirmed.

## 9. Success metrics (MDP §37)

North star: **completed & approved task-slots per week**. Supporting: fill rate, time-to-fill, completion rate, no-show rate, repeat booking rate, collection rate, dispute rate, worker earnings recorded, payment confirmation lag.

Pilot targets **[PROPOSED, owner to set]**: fill rate ≥ 80% within 24 h for Baghdad tasks; no-show ≤ 5%; median receivable confirmation ≤ 7 days after due date.

## 10. Constraints and assumptions

- Legal review of Terms of Use, contractual relationship, privacy, occupational safety and tax obligations is **required before commercial launch** (MDP §4). Engineering cannot close this item.
- Brand assets provided are raster references only; vector/transparent masters, app-store exports, trademark and font licensing are not complete (Brand PDF p.5).
- Maps provider (Google Maps vs Mapbox) needs a cost/coverage evaluation (MDP §5) — open decision OD-04.
- SMS OTP provider for Iraq must be selected — open decision OD-05.

## 11. Related documents

`SRS.md`, `ARCHITECTURE.md`, `BUSINESS_MODEL.md`, `BUSINESS_RULES.md`, `DATABASE_ERD.md`, `API_SPECIFICATION.md`, `PERMISSIONS_MATRIX.md`, `TASK_LIFECYCLE.md`, `WORKFLOWS.md`, `FINANCIAL_RULES.md`, `SECURITY_POLICY.md`, `BRAND_GUIDELINES.md`, `UI_UX_DESIGN_SYSTEM.md`, `TEST_PLAN.md`, `DEVELOPMENT_ROADMAP.md`, `DEPLOYMENT_GUIDE.md`, `RISK_REGISTER.md`, `DECISION_LOG.md`, `OPEN_DECISIONS.md`, `PROJECT_STATUS.md`, `REQUIREMENTS_TRACEABILITY_MATRIX.md`.
