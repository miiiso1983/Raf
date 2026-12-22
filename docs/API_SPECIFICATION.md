# RafGo — API Specification

Version 0.1 · Phase 0. Contract-first: the machine-readable source is `packages/api-contract/openapi.yaml` (OpenAPI 3.1). This document defines conventions and the endpoint catalog; the YAML currently covers the Phase 1 foundation and booking core and grows each phase.

## 1. Conventions

| Topic | Rule |
|---|---|
| Base URL | `https://api.<domain>/api/v1` (domain OD-14) |
| Versioning | URI major version; additive changes only within v1; deprecations announced with `Sunset` header |
| Format | JSON, `snake_case` fields, UTF-8 |
| IDs | Public ULIDs (`"id": "01J…"`); never internal integers |
| Auth | `Authorization: Bearer <token>` (mobile) or Sanctum SPA cookie + `X-XSRF-TOKEN` (web) |
| Context | `X-RafGo-Context: worker` or `org:<org_ulid>` — validated server-side every request |
| Locale | `Accept-Language: ar | en | ku` → localized `message`; machine `code` stable |
| Money | `{ "amount": 25000, "currency": "IQD" }` integers |
| Time | ISO-8601 UTC with `Z`; clients render in Asia/Baghdad |
| Geo | `{ "lat": 33.3152, "lng": 44.3661 }` |
| Pagination | cursor: `?cursor=…&limit=25` → `meta.next_cursor`; admin tables may use `page`/`per_page` |
| Filtering/sort | `filter[status]=published&sort=-starts_at` |
| Idempotency | `Idempotency-Key: <uuid>` required on POST bookings, payments, confirmations, evidence finalize, sync batches, collections, invoice runs |
| Concurrency | `If-Match: <lock_version>` on updates of mutable resources; 412 on mismatch |
| Rate limit headers | `RateLimit-Limit`, `RateLimit-Remaining`, `RateLimit-Reset` |

### Error format (RFC 9457 problem+json)
```json
{
  "type": "https://docs.rafgo/errors/booking.slot_unavailable",
  "title": "Slot unavailable",
  "status": 409,
  "code": "booking.slot_unavailable",
  "message": "تم حجز جميع الأماكن لهذه المهمة",
  "request_id": "01J…",
  "errors": { "field": ["validation.required"] }
}
```
Status usage: 400 malformed, 401 unauthenticated, 403 authenticated but not permitted (own-tenant), 404 not found **or foreign tenant**, 409 state conflict, 412 precondition, 422 validation / business rule, 423 locked (e.g. credit limit), 429 rate limited.

## 2. Endpoint catalog

### Auth & me (Phase 1)
| Method | Path | Notes |
|---|---|---|
| POST | /auth/otp/request | phone, purpose |
| POST | /auth/otp/verify | → token (mobile) or session (web) + user |
| POST | /auth/logout | revoke current token |
| GET | /me | user, memberships, worker profile summary, available contexts |
| PATCH | /me | locale, name, email |
| GET/DELETE | /me/devices, /me/devices/{id} | |
| POST | /me/mfa/totp/enable, /verify, /disable | |
| POST | /me/deletion-request | |
| GET/PUT | /me/worker-profile | private fields only to self |
| POST | /me/worker-profile/documents | presigned upload init |
| GET | /me/verification | status + required items |

### Organizations & access (Phase 1)
| Method | Path |
|---|---|
| POST | /organizations |
| GET/PATCH | /organizations/{org} |
| GET/POST | /organizations/{org}/branches · PATCH /branches/{id} |
| GET/POST | /organizations/{org}/members · PATCH/DELETE /members/{id} |
| POST | /organizations/{org}/invitations · POST /invitations/{token}/accept |
| GET/POST | /organizations/{org}/roles · PATCH /roles/{id} |
| GET | /permissions (catalog) |
| POST | /organizations/{org}/verification/submit |

### Retail network (Phase 1)
| Method | Path |
|---|---|
| GET | /retail-locations?near=lat,lng&radius=…&q=… |
| POST | /retail-locations (returns `duplicates` suggestions or 409 exact duplicate) |
| GET | /retail-locations/{id} (by ULID or Retail ID) |
| POST | /retail-locations/{id}/claims |
| POST | /retail-locations/import (dry_run=true|false) |

### Tasks & booking (Phase 2)
| Method | Path | Notes |
|---|---|---|
| GET | /tasks/feed | worker context; matched, near; `lat,lng` optional (one-off, not stored as tracking) |
| GET | /tasks/search | other areas/governorates |
| GET | /tasks/{id} | public projection for workers; full for requester org |
| POST | /organizations/{org}/tasks | draft |
| PATCH | /tasks/{id} | draft only, `If-Match` |
| POST | /tasks/{id}/submit-approval · /publish · /cancel | |
| POST | /organizations/{org}/tasks/import | Excel |
| GET/POST | /organizations/{org}/task-templates | |
| GET | /tasks/{id}/terms | terms + `terms_hash` to show before accept |
| POST | /tasks/{id}/bookings | instant; body `terms_hash`; Idempotency-Key |
| POST | /tasks/{id}/applications · DELETE /applications/{id} | |
| GET | /tasks/{id}/applications | requester |
| POST | /applications/{id}/select | creates hold offer |
| POST | /tasks/{id}/offers | direct assignment |
| POST | /offers/{id}/accept · /decline | accept requires `terms_hash` |
| POST | /tasks/{id}/waitlist | |
| POST | /assignments/{id}/cancel | reason, emergency flag |
| GET | /me/calendar · /organizations/{org}/calendar | |
| GET | /organizations/{org}/today | company home page: attendance, review queue, overdue pay (ADR-070) |
| GET/POST/DELETE | /organizations/{org}/favorites | |

### Field operations (Phase 3)
| Method | Path |
|---|---|
| POST | /slots/{id}/check-in (method gps|qr|otp|supervisor) |
| POST | /slots/{id}/site-approval · POST /site-approval-links/{token} (public, single-use) |
| GET | /tasks/{id}/checkin-qr (site approver; rotating) |
| POST | /slots/{id}/start · /end · /submit · /interrupt |
| POST | /slots/{id}/evidence/uploads (presign) · POST /evidence/{id}/finalize |
| GET/PUT | /slots/{id}/form-response |
| POST | /sync/batches |
| POST | /slots/{id}/review (approve | request_correction | reject) |
| POST | /assignments/{id}/extensions · /extensions/{id}/decide |
| GET/POST | /organizations/{org}/sop-templates, /form-templates, /versions, /publish |

### Finance (Phase 4)
| Method | Path |
|---|---|
| GET | /me/receivables · /organizations/{org}/receivables |
| POST | /receivables/{id}/payments |
| POST | /payments/{id}/void |
| POST | /receivables/{id}/confirmations |
| GET | /organizations/{org}/invoices · /invoices/{id} · /invoices/{id}/pdf |
| GET | /organizations/{org}/statement?from&to |
| GET | /organizations/{org}/credit |

### Enterprise (Phase 5)
campaigns, budgets, approval workflows/requests/decisions, delegations, products/brands/categories, reports (`/reports/{kpi}?filters`, `/reports/exports`).

### Trust & engagement (Phase 6)
conversations/messages, notifications & preferences, ratings, disputes (+evidence, messages, decisions, appeals), academy (courses, enrollments, quiz attempts, certificates `/certificates/{code}/verify` public), passport (`/workers/{id}/passport`), referrals, (admin) CRM, risk.

### Admin (`/admin/*`, platform roles + MFA)
verification cases, users/orgs/workers, retail review & merge, live ops, tasks intervene, finance (invoice runs, collections, credit limits, commission rules), disputes, risk cases, academy/templates, notifications broadcast, referrals, CRM, reports, settings & policy sets, roles, audit log, system health, backups.

## 3. WebSocket events (Reverb)
`private-user.{id}`: `notification.created`, `offer.received`, `booking.confirmed`, `receivable.payment_recorded` · `private-org.{id}.ops`: `slot.checked_in`, `slot.submitted`, `application.received` · `private-conversation.{id}`: `message.sent`, `message.read` · `private-task.{id}`: `task.slots_changed`.

## 4. Contract workflow
1. Change `openapi.yaml` in the PR first.
2. CI lints (Redocly) and checks breaking changes vs `main` (oasdiff).
3. Generate TS client (openapi-typescript) and Dart client (openapi-generator dart-dio).
4. Backend feature tests validate responses against the schema (spectator / league/openapi-psr7-validator).
