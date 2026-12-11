# RafGo — Pilot Launch Readiness

Version 1.0 · Phase 7 · Status on 2026-12-11. The pilot is a limited launch (one governorate, a few companies, invited workers) and needs the owner's approval to start (MDP §41).

Legend: ✅ done and verified · 🟡 ready, waiting on an owner item · ⛔ blocks the pilot

## 1. Product and engineering
| Item | Status | Evidence |
|---|---|---|
| Phases 0–6 features complete | ✅ | PHASE_0…6 reports, RTM: 126 requirements implemented and tested |
| Backend tests on MySQL 8.4 | ✅ | 138 / 138, 3,569 assertions |
| Web and mobile tests | ✅ | vitest 7 / 7, typecheck, build. Flutter analyze clean, 16 / 16 |
| Browser end-to-end (business + admin, real API) | ✅ | All steps, 0 console errors (Phase 7 run) |
| Cross-tenant access probe | ✅ | 212 calls as outsiders, 0 leaks (`scripts/security/idor_probe.php`) |
| Security headers, CORS, token lifetimes, idle timeouts, CSV injection guard | ✅ | `SecurityHardeningTest`, ADR-056 |
| No N+1 on feed and task list | ✅ | `QueryScalingTest`, `scripts/perf/query_profile.php` |
| Encrypted backup and restore test | ✅ | `scripts/ops/backup.sh`, `restore_check.sh`: 129 tables equal, audit chain OK |
| Dependency audit | ✅ | composer audit and npm audit: 0 advisories |
| Load test at 200 rps (p95 < 400 ms) | 🟡 | `scripts/perf/k6-core.js`. Runs on staging hardware only |
| Container images build | 🟡 | Dockerfiles ready. First build in CI or staging |

## 2. Owner decisions and items
| Item | Status | Why it matters |
|---|---|---|
| OD-06 Hosting provider | ✅ Cloudways | See CLOUDWAYS_DEPLOYMENT.md; server must be created with MySQL 8.4 |
| OD-14 Domains (api / business / admin) | ⛔ | TLS, CORS, store listing, SPA cookies (ADR-056) |
| OD-05 SMS provider for OTP | ⛔ | Nobody can sign in without it. The dev driver refuses production |
| RISK-01 Legal review: terms, privacy policy, worker classification | ⛔ | Required by both stores and by law |
| OD-01 Final brand assets (app icon, store graphics) | ⛔ | The launcher icon is still the default |
| Google Play and Apple Developer accounts | ⛔ | Store distribution |
| OD-19 Legal entity details for invoices | 🟡 | Invoices show a placeholder issuer until set |
| OD-24 Commission rate (15% proposed) | 🟡 | Setting value, no code change |
| Academy content: orientation course and first professional courses | 🟡 | Structure ready. Bronze needs orientation once it is published |
| GitHub repository (OD-03, "not now") | 🟡 | CI runs once the repository exists |

## 3. Operations before day one
- [ ] Staging deployed from tags, with demo data only.
- [ ] Smoke tests, idor probe and k6 run against staging.
- [ ] Production secrets in the secret manager. `APP_DEBUG=false`. CORS origins set.
- [ ] First platform admin granted (`rafgo:staff:grant`), with MFA enrolled.
- [ ] Backups scheduled (15-minute point-in-time plus nightly), and the first restore test recorded.
- [ ] Monitoring and alerts:
  - 5xx rate and p95 latency;
  - queue and scheduler heartbeat;
  - backup failure;
  - audit verify failure;
  - certificate expiry.
- [ ] Support channel staffed in Arabic, using the support desk in admin.
- [ ] Review demo accounts and a review-only environment for Apple and Google. This needs a fixed-code SMS driver on that environment only, which is not built yet.
- [ ] Pilot companies verified and workers invited (referral codes). Settings reviewed in admin, for example:
  - geofence radius;
  - review windows;
  - commission.

## 4. Pilot success measures (from MDP §37 KPIs, shown in Reports)
Track these weekly:
- fill rate;
- time to fill;
- completion rate;
- no-show rate;
- dispute rate;
- repeat booking;
- collection rate.

Unavailable KPIs (CAC, shelf compliance) are shown as unavailable, never estimated.

## 5. Go / no-go
Go when every ⛔ row is cleared, section 3 is ticked, and the owner approves in writing. Production deploys always need the owner's explicit approval.
