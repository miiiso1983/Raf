# RafGo — Roles & Permissions Matrix

Version 0.1 · Phase 0 · MDP §7, §9, §31.

## 1. Model

- **Permission** = `module.action` key (catalog below). Sensitive ones (🔴) require automated allow **and** deny tests (REQ-RBAC-004).
- **Role** = named set of permissions. System roles are seeded templates; organizations clone/customize (REQ-RBAC-001).
- **Grant** = membership × role × scope (`organization`, `branch:<id>`, `region:<id>`, `campaign:<id>`).
- **Platform roles** are granted to platform staff only and never through organization membership.
- **Personal rights** (worker acting on own data) are not RBAC: they are ownership checks (`subject.user_id == auth.id`).
- **Hard rules (cannot be granted away)**: no self-approval of own work/request (REQ-TEN-006, REQ-APR-004); ID documents and home locations never visible to organization roles; cross-tenant access impossible regardless of role.

Legend: ✅ allowed · 🔸 allowed within assigned scope (branch/region/campaign) · 👁 read-only · — denied.

## 2. Organization roles × permissions

| Permission | Owner | Admin | Ops Mgr | Regional Mgr | Supervisor | Marketing Mgr | Quality Ctrl | Accountant | Store Mgr | Viewer |
|---|---|---|---|---|---|---|---|---|---|---|
| org.profile.update 🔴 | ✅ | ✅ | — | — | — | — | — | — | — | — |
| org.delete / transfer ownership 🔴 | ✅ | — | — | — | — | — | — | — | — | — |
| org.billing_info.update 🔴 | ✅ | ✅ | — | — | — | — | — | ✅ | — | — |
| branches.manage | ✅ | ✅ | ✅ | 🔸 | — | — | — | — | — | — |
| members.invite / roles.assign 🔴 | ✅ | ✅ | — | — | — | — | — | — | — | — |
| roles.customize 🔴 | ✅ | ✅ | — | — | — | — | — | — | — | — |
| tasks.view | ✅ | ✅ | ✅ | 🔸 | 🔸 | ✅ | ✅ | 👁 | 🔸 | 👁 |
| tasks.create_draft | ✅ | ✅ | ✅ | 🔸 | 🔸 | ✅ | — | — | 🔸 | — |
| tasks.publish 🔴 | ✅ | ✅ | ✅ | 🔸 | — | — | — | — | 🔸 | — |
| tasks.cancel 🔴 | ✅ | ✅ | ✅ | 🔸 | — | — | — | — | 🔸 | — |
| tasks.import_excel | ✅ | ✅ | ✅ | 🔸 | — | ✅ | — | — | — | — |
| applications.select / offers.direct | ✅ | ✅ | ✅ | 🔸 | 🔸 | — | — | — | 🔸 | — |
| favorites.manage | ✅ | ✅ | ✅ | 🔸 | 🔸 | — | — | — | 🔸 | — |
| attendance.site_approve 🔴 | ✅ | ✅ | ✅ | 🔸 | 🔸 | — | — | — | 🔸 | — |
| attendance.exception_approve (QR/OTP/manual) 🔴 | ✅ | ✅ | ✅ | 🔸 | 🔸 | — | — | — | 🔸 | — |
| work.review (approve/correct/reject) 🔴 | ✅ | ✅ | ✅ | 🔸 | 🔸 | — | ✅ | — | 🔸 | — |
| extensions.approve 🔴 | ✅ | ✅ | ✅ | 🔸 | 🔸 | — | — | — | 🔸 | — |
| receivables.view | ✅ | ✅ | ✅ | 🔸 | — | — | — | ✅ | 🔸 | 👁 |
| payments.record 🔴 | ✅ | ✅ | — | — | — | — | — | ✅ | — | — |
| invoices.view (platform invoices) | ✅ | ✅ | — | — | — | — | — | ✅ | — | — |
| campaigns.manage | ✅ | ✅ | ✅ | 🔸 | — | ✅ | — | — | — | — |
| budgets.manage 🔴 | ✅ | ✅ | — | — | — | — | — | ✅ | — | — |
| budgets.view | ✅ | ✅ | ✅ | 🔸 | — | ✅ | — | ✅ | — | 👁 |
| approvals.configure 🔴 | ✅ | ✅ | — | — | — | — | — | — | — | — |
| approvals.decide 🔴 | per workflow rule (role + scope + amount) |
| catalog.manage (brands/products) | ✅ | ✅ | ✅ | — | — | ✅ | — | — | — | — |
| forms.sop.manage | ✅ | ✅ | ✅ | — | — | ✅ | ✅ | — | — | — |
| reports.view | ✅ | ✅ | ✅ | 🔸 | 🔸 | ✅ | ✅ | ✅ | 🔸 | 👁 |
| reports.export 🔴 | ✅ | ✅ | ✅ | 🔸 | — | ✅ | ✅ | ✅ | — | — |
| ratings.submit (rate worker) | ✅ | ✅ | ✅ | 🔸 | 🔸 | — | ✅ | — | 🔸 | — |
| disputes.open/respond | ✅ | ✅ | ✅ | 🔸 | 🔸 | — | ✅ | ✅ | 🔸 | — |
| messages.task | ✅ | ✅ | ✅ | 🔸 | 🔸 | ✅ | ✅ | — | 🔸 | — |
| training.company_courses.manage | ✅ | ✅ | ✅ | — | — | ✅ | ✅ | — | — | — |
| worker.contact.view (after booking) 🔴 | ✅ | ✅ | ✅ | 🔸 | 🔸 | — | — | — | 🔸 | — |
| audit.org.view | ✅ | ✅ | — | — | — | — | — | — | — | — |

Store Manager scope = their branch(es). Regional Manager = their region(s). Supervisor = assigned branches/campaigns.

**Small retailer default**: a single-person retailer org gets `Owner` only, with the UI in "simple mode" (REQ-ADM-002).

## 3. Platform roles × permissions

| Permission | Super Admin | Ops Mgr | Verification Officer | Support | Dispute Officer | Finance Mgr | Sales Mgr | Quality Mgr | Marketing Mgr | Regional Mgr | Auditor |
|---|---|---|---|---|---|---|---|---|---|---|---|
| admin.dashboard.view | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | 🔸 | 👁 |
| users.view_basic | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | 👁 | ✅ | — | 🔸 | 👁 |
| users.suspend 🔴 | ✅ | ✅ | ✅ | — | — | — | — | — | — | 🔸 | — |
| verification.documents.view 🔴 (logged) | ✅ | — | ✅ | — | — | — | — | — | — | — | 👁 (access log only) |
| verification.decide 🔴 | ✅ | — | ✅ | — | — | — | — | — | — | — | — |
| retail.review/merge 🔴 | ✅ | ✅ | ✅ | — | — | — | — | ✅ | — | 🔸 | — |
| tasks.view_all | ✅ | ✅ | — | ✅ | ✅ | ✅ | — | ✅ | — | 🔸 | 👁 |
| tasks.intervene (cancel/reassign) 🔴 | ✅ | ✅ | — | — | — | — | — | — | — | 🔸 | — |
| live_ops.view | ✅ | ✅ | — | ✅ | — | — | — | ✅ | — | 🔸 | 👁 |
| disputes.manage/decide 🔴 | ✅ | — | — | — | ✅ | — | — | — | — | — | 👁 |
| finance.invoices.issue/void 🔴 | ✅ | — | — | — | — | ✅ | — | — | — | — | 👁 |
| finance.collections.record 🔴 | ✅ | — | — | — | — | ✅ | — | — | — | — | 👁 |
| finance.credit_limits.set 🔴 | ✅ | — | — | — | — | ✅ | — | — | — | — | 👁 |
| commission.rules.manage 🔴 (2-person) | ✅ | — | — | — | — | ✅ | — | — | — | — | 👁 |
| receivables.write_off 🔴 (2-person) | ✅ | — | — | — | — | ✅ | — | — | — | — | 👁 |
| risk.cases.manage 🔴 | ✅ | ✅ | — | — | ✅ | — | — | ✅ | — | — | 👁 |
| quality.review | ✅ | ✅ | — | — | — | — | — | ✅ | — | 🔸 | 👁 |
| academy.manage | ✅ | — | — | — | — | — | — | ✅ | ✅ | — | — |
| sop_templates.platform.manage | ✅ | ✅ | — | — | — | — | — | ✅ | — | — | — |
| notifications.broadcast 🔴 | ✅ | ✅ | — | — | — | — | — | — | ✅ | — | — |
| referrals.manage | ✅ | — | — | — | — | — | ✅ | — | ✅ | — | 👁 |
| crm.manage | ✅ | — | — | — | — | — | ✅ | — | ✅ | 🔸 | 👁 |
| reports.platform.view/export | ✅ | ✅ | — | — | — | ✅ | ✅ | ✅ | ✅ | 🔸 | ✅ |
| settings.manage 🔴 (financial keys 2-person) | ✅ | — | — | — | — | 🔸 finance keys | — | — | — | — | 👁 |
| roles.platform.manage 🔴 | ✅ | — | — | — | — | — | — | — | — | — | 👁 |
| audit.view | ✅ | — | — | — | — | — | — | — | — | — | ✅ |
| system.health/backups 🔴 | ✅ | — | — | — | — | — | — | — | — | — | 👁 |
| impersonate (read-only support view) 🔴 | ✅ | — | — | ✅ (with user consent, logged) | — | — | — | — | — | — | — |

## 4. Worker (personal) rights

| Action | Rule |
|---|---|
| Edit own profile, upload own docs | owner only |
| View own ID docs | owner only (masked preview) |
| Book / apply / accept offers | owner, `verified`, eligibility rules |
| Check-in, evidence, submit | assigned worker of the active assignment only |
| Confirm receipt / dispute payment | the worker of that receivable only |
| Rate requester | worker of that slot, once |
| See requester contact | after booking confirmed, until slot closed + N days |

## 5. Data visibility rules (privacy)

| Data | Worker self | Requester org (after booking) | Requester org (before) | Other orgs | Platform |
|---|---|---|---|---|---|
| Worker full name, photo | ✅ | ✅ | first name + initial, photo | Passport public fields only | ✅ |
| Worker phone | ✅ | ✅ (booking parties) | — | — | Support+ |
| Worker home location | ✅ | — (distance band only) | — | — | Verification only |
| Worker ID documents | ✅ | — | — | — | Verification Officer (logged) |
| Task evidence | ✅ (own) | ✅ | — | — | Ops/QC/Dispute |
| Org customer store list, reports, budgets | — | own org | own org | — | Ops (logged) |

## 6. Test strategy for permissions

1. Matrix as code: `backend/tests/Permissions/matrix.php` generated from this document's tables (single source).
2. For each 🔴 permission × each role: one allow or deny test hitting the real endpoint.
3. For each tenant-scoped endpoint: cross-tenant test (user of Org A requests resource of Org B → 404) and scope test (Store Manager of branch X → branch Y resource → 404/403).
4. Self-approval tests for review, approvals, payments, ratings.
5. CI fails if a route lacks an `authorize` call or policy (route-policy coverage test).
