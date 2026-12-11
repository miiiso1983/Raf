# Phase 7 Report — Production Readiness

**Date:** 2026-12-11 · **Status:** Engineering work complete. The pilot waits on owner items (PILOT_READINESS.md) · **Repository:** local only (OD-03, owner chose "not now")

## Security audit
- **Cross-tenant probe** (`scripts/security/idor_probe.php`):
  - Every API route with an id was called 212 times as an outsider, in four roles: another company's owner with the victim's ids, the victim's company in the path, a non-staff user on admin routes, and another worker.
  - Result: 0 unexpected answers. 5 reviewed public cases are listed in the script with their reasons.
- **Fixed:**
  - Security headers on every response: nosniff, frame deny, no-referrer, permissions policy, CSP (strict for JSON, limited for printable pages), and HSTS over HTTPS.
  - Token lifetimes: web 12 h, apps 90 days and rotated on sign-in.
  - Idle timeouts enforced on the server: admin 15 min, web 8 h (ADR-056).
  - CSV exports neutralize formulas (CSV injection).
  - CORS is limited to the web origins in production, with credentials never allowed.
  - Production environment template, and `.gitignore` exceptions for the templates only.
- **Checked, no change needed:**
  - raw SQL (no user input interpolated);
  - upload MIME and size rules;
  - signed file links;
  - the production refusal of the dev SMS driver;
  - composer and npm audits (0 advisories);
  - secret patterns in Git (none);
  - `v-html` (not used).
- **Accepted for now:** Finance models use `$guarded = []`. They are written only by services with explicit arrays and never from request input.

## Performance
- The nearby-tasks feed ran 13 queries per task. It now uses a per-request memo and batched lookups:
  - **91 → 19 queries** on the smoke data, and constant as rows grow;
  - the company task list went **45 → 11**.
- `QueryScalingTest` fails if either list starts running one query per row again.
- `scripts/perf/query_profile.php` gives 16 core reads a query budget; all are within budget.
- Added 7 missing lookup indexes.
- Web bundles: entry 60–68 KB gzip, every page split into its own chunk, source maps hidden.
- A k6 script for the 200 rps / p95 < 400 ms target on staging (`scripts/perf/k6-core.js`).

## Full regression (run on 2026-12-11)
| Check | Result |
|---|---|
| Backend PHPUnit on MySQL 8.4 | **138 / 138**, 3,569 assertions (5 new Phase 7 tests) |
| Pint · composer audit · npm audit | Pass · 0 · 0 |
| Web typecheck / vitest / build | 0 errors · 7 / 7 · both apps built |
| Browser smoke on fresh data | Business: all 16 steps. Admin: all 9 steps. 0 console errors |
| Flutter analyze / test | No issues · 16 / 16 |
| Worker app on the real API (web build) | Passport, academy → quiz → certificate, chat, disputes, referral |
| Production web config | `nginx -t` OK. The real build runs under the production CSP with 0 violations |
| Backup and restore test | Encrypted backup restored into a scratch DB. 129 / 129 tables with equal counts, migrations complete, audit chain intact |

## Bugs found and fixed
1. The new resource-policy header blocked evidence photos when the web app and the API run on different hosts. The browser smoke caught it. Signed files are now embeddable across sites; JSON stays same-site.
2. nginx dropped every security header on locations that set their own headers (an nginx inheritance trap). Caching now uses `expires` only.
3. The feed and task list N+1 queries (above).

## Store preparation (mobile)
- App name is "رف غو" / "RafGo".
- Location and camera permissions are declared, with Arabic and English iOS usage texts.
- Release signing reads `key.properties`.
- Listing texts, data safety answers, privacy labels, review notes and screenshot list are in `STORE_PREPARATION.md`.

## Deliverables
DEPLOYMENT_GUIDE v1.0 · `infra/production/` (API and web Dockerfiles, nginx, php.ini) · `scripts/ops/backup.sh`, `restore_check.sh` · `scripts/security/idor_probe.php` · `scripts/perf/*` · STORE_PREPARATION · PILOT_READINESS · UAT_SCENARIOS (34 scenarios, Arabic) · ADR-056.

## Not done here (needs the owner or real infrastructure)
- Container image builds: the sandbox cannot reach the package mirrors. The first build happens in CI or staging.
- The load test and the OWASP ZAP baseline need staging.
- Android and iOS release builds need the SDKs, signing keys and store accounts.
- An external manual penetration test before the pilot (SECURITY_POLICY §10).
- A fixed-code SMS driver for store review, on a review-only environment.
- Blocking owner items: OD-06 hosting, OD-14 domains, OD-05 SMS provider, RISK-01 legal pages, OD-01 icon, store accounts.
