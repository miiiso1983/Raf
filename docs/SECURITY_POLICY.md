# RafGo — Security Policy

Version 0.1 · Phase 0 · MDP §7, §31, §45. Target: OWASP ASVS 4.0 Level 2, OWASP MASVS L1 + R (resilience) for mobile.

## 1. Reporting vulnerabilities

Until a public channel exists: report privately to the project owner. Do not open public issues for vulnerabilities. (A `security@` mailbox and `SECURITY.md` contact will be added once the domain is set — OD-14.)

## 2. Authentication

| Area | Control |
|---|---|
| Primary login | Phone + OTP (6 digits, hashed, 5 min TTL, 5 attempts, 60 s resend, per-phone/IP/device rate limits, SMS pumping protection: country allow-list Iraq + velocity caps) |
| Web | Optional password (Argon2id, breached-password check via k-anonymity **[PROPOSED]**). Now: bearer token in `sessionStorage`, 12 h lifetime, 8 h idle, strict CSP (ADR-056). Target once the domains exist (OD-14): SPA cookies `Secure; HttpOnly; SameSite=Lax`, CSRF tokens |
| Mobile | Sanctum tokens stored in Keychain/Keystore; per-device; rotate on refresh; revoke on logout/phone change |
| MFA | TOTP mandatory for all platform staff; optional for org owners/admins/accountants (recommended mandatory for those roles — OD-20) |
| Session | Idle timeout admin 15 min, business web 8 h (enforced server-side, ADR-056); app tokens 90 days, rotated on sign-in; new-device login notification |
| Step-up | Re-auth (OTP/TOTP) for: changing phone, payout-like sensitive actions (recording payments > threshold), role grants, commission rule changes |

## 3. Authorization and tenant isolation

1. Every route requires a Policy or Gate; CI test fails on uncovered routes.
2. Active context is validated server-side against active membership each request; client-supplied `organization_id` in bodies is ignored.
3. Tenant global scopes + resource lookup by `(ulid, organization_id)`; not-found for foreign resources (404).
4. Field-level allow-lists in API Resources for privacy-sensitive models (worker profile, verification docs).
5. Self-approval prohibitions (review, approvals, payments, ratings).
6. WebSocket channel authorization per subscription.
7. Admin web on separate origin; admin API routes under `/api/v1/admin/*` require platform role + MFA-verified session.

## 4. Data protection

| Data | At rest | In transit | Access |
|---|---|---|---|
| ID documents | Private bucket, SSE (KMS), additionally app-level envelope encryption **[PROPOSED]** | TLS 1.2+ | Verification roles; every view logged; watermark on viewer |
| Home location | Column encryption (Laravel encrypted cast) for exact point; coarse geohash for matching | TLS | Verification only |
| Evidence photos | Private bucket, SSE | TLS | Signed URL TTL 5 min, authorized parties |
| Messages | Encrypted column (app key) | TLS/WSS | Participants, dispute officers with case |
| Backups | Encrypted (separate key), off-site copy | — | DevOps break-glass |
| Mobile local store | SQLCipher + Keystore key; evidence files encrypted | — | App only |

Key management: cloud KMS or Vault; `APP_KEY` rotation procedure documented; no secrets in Git (gitleaks in CI, pre-commit hook).

## 5. Application security controls

- Input validation server-side (FormRequests) — frontend validation is UX only (MDP §45.4).
- Output encoding; Vue escapes by default; `v-html` banned by lint.
- CSP strict, HSTS, X-Content-Type-Options, Referrer-Policy, Permissions-Policy.
- File upload: MIME sniffing, size limits, image re-encoding for display copies, document AV scan, no execution, randomized keys.
- Rate limiting: per route group (auth, booking, uploads, messaging) per user + IP.
- Mass-assignment protection (`$fillable` only), no `$guarded = []`.
- SQL via query builder/Eloquent; raw SQL reviewed.
- SSRF: no user-provided URLs fetched server-side except allow-listed (maps).
- Excel import: formulas neutralized on export (CSV injection), import parses values only.
- Idempotency keys on financial/booking mutations.
- Logging: no OTPs, tokens, ID numbers, or full phone numbers in logs (masking processor).

## 6. Mobile security

Certificate pinning **[PROPOSED, with rotation plan]**; Play Integrity / App Attest signals; root/jailbreak and mock-location detection recorded as risk signals (not hard blocks except mock location during check-in); screenshots allowed except on ID document screens (FLAG_SECURE); obfuscation for release builds.

## 7. Audit

Immutable `audit_events` with hash chain; covers: auth events, role/permission changes, settings changes, verification decisions, document views, financial records, dispute decisions, admin interventions, exports. Nightly chain verification job alerts on break.

## 8. Data retention & privacy [PROPOSED — legal review]

| Data class | Retention | Action at end |
|---|---|---|
| OTP challenges | 30 d | delete |
| Location samples (during tasks) | 90 d | aggregate then delete |
| Evidence originals | 24 mo after slot close (extended while dispute open +12 mo) | delete originals, keep hashes |
| ID document images | until 90 d after account closure | delete file, keep HMAC + metadata |
| Messages | 24 mo | delete |
| Financial & invoices | 7 y | archive |
| Audit events | 7 y | archive |
| Match features (analytics) | 36 mo, pseudonymized | delete |

Account deletion: request → 30-day grace → anonymize personal fields, revoke tokens, delete optional data; keep financial/audit linked to pseudonymous id.

## 9. Infrastructure

Private subnets for DB/Redis; WAF + DDoS at edge; least-privilege IAM; separate DB users (app, migrations, reporting read-only, append-only grants); CI secrets via GitHub OIDC to cloud; production deploy requires manual approval in GitHub Environments.

## 10. Vulnerability management

- CI: `composer audit`, `npm audit --omit=dev`, `osv-scanner`, Dependabot, gitleaks, Larastan, ESLint security rules, `dart analyze`.
- Pre-release: OWASP ZAP baseline on staging; manual pen test before pilot (Phase 7).
- SLA: critical 48 h, high 7 d, medium 30 d.

## 11. Backup & disaster recovery

- MySQL: PITR (binlog) + daily full snapshot; RPO ≤ 15 min, RTO ≤ 4 h **[PROPOSED]**.
- Object storage: versioning + cross-region replication for private buckets.
- Monthly automated restore test into an isolated env with integrity checks (row counts, hash chain, sample file hashes) → AT-51.

## 12. Mandatory security test areas (TEST_PLAN §5)

IDOR on every ULID route; broken access control matrix; cross-tenant leakage (list endpoints, search, exports, reports, websockets, signed URLs); ID document and home location exposure; phone exposure before booking; OTP brute force; rate limits; mass assignment; file upload abuse; replay of idempotent requests; JWT/token reuse after revoke.
