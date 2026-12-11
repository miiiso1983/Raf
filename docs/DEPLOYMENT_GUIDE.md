# RafGo — Deployment Guide

Version 1.0 · Phase 7 · **Nothing is deployed yet.** Hosting is Cloudways (OD-06, see `CLOUDWAYS_DEPLOYMENT.md`). Domains (OD-14) and the SMS provider (OD-05) are owner decisions. Every production deploy needs the owner's explicit approval (MDP §42, §45.18).

## 1. Environments
local → CI → staging → production (ARCHITECTURE §8). Staging copies production's shape at a smaller size, and uses demo seed data only (REQ-NFR-012).

## 2. Local development
```bash
docker compose -f infra/docker/compose.yml up -d          # MySQL 8.4, Redis 7, MinIO, Mailpit, Reverb
cd backend && cp .env.example .env && composer install && php artisan key:generate && php artisan migrate --seed
php artisan serve --port=8000
npm ci && npm run dev -w apps/business-web                 # :5173, proxies /api to :8000
npm run dev -w apps/admin-web                              # :5174
cd mobile && flutter pub get && flutter run --dart-define=RAFGO_API=http://10.0.2.2:8000/api/v1
```

## 3. Production building blocks (`infra/production/`)
| File | What it is |
|---|---|
| `Dockerfile.api` | One PHP 8.3 FPM image with pdo_mysql, intl, bcmath, gd, zip, opcache, redis. It has no `.env`; configuration comes from the environment |
| `nginx.api.conf` | nginx in front of php-fpm for `api.<domain>`. It serves only `public/index.php` |
| `Dockerfile.web` + `nginx.web.conf` | Static business and admin apps, built with `--build-arg APP=business-web\|admin-web` and `VITE_API_BASE`. Strict CSP and HSTS. Source maps are not served |
| `php.ini` | opcache settings, upload limits, `expose_php=Off` |
| `backend/.env.production.example` | Every production variable. The secret values come from the secret manager |

Checked in Phase 7:
- `nginx -t` passes for the web config.
- The real business build runs under that CSP with 0 violations, and Almarai loads.
- Security headers reach both HTML and assets. Source maps return 404.

Not built here: the container images. The build sandbox cannot reach the package mirrors, so the first image build happens in CI or staging.

## 4. Process types
| Process | Command (same API image) | Scale |
|---|---|---|
| web | `php-fpm` behind nginx | ≥ 2, autoscale on CPU and latency |
| queue | `php artisan queue:work redis --tries=3 --max-time=3600` | ≥ 2 |
| scheduler | `php artisan schedule:work` | **exactly 1**. Runs the marketplace tick (every minute), recurring tasks, billing, finance, audit verification, approvals, reports and trust sweeps |
| realtime | Laravel Reverb (Pusher protocol) | ≥ 1. Optional: without it the apps poll (ADR-051) |

## 5. Configuration and secrets
- Copy every key from `backend/.env.production.example` into the secret manager.
- The app refuses the log SMS driver in production.
- `APP_DEBUG=false` is required.
- Set `RAFGO_CORS_ORIGINS` to the two web origins.
- Never rotate `RAFGO_HMAC_KEY` without a re-hash plan, because it keys the ID-number hashes.
- Use a database user without DROP or GRANT for the app, and a separate user for migrations.

## 6. Release flow
1. Merge to `main` through a PR. CI must be green: Pint, PHPUnit on MySQL, composer audit, web typecheck, test and build, Flutter analyze and test, design-token contrast gate, RTM check, OpenAPI lint, secrets scan.
2. Tag `vX.Y.Z`. CI builds the images and runs the migrations against a staging snapshot.
3. Deploy to staging, then run:
   - `scripts/smoke/business.mjs` and `admin.mjs` against staging;
   - `php scripts/security/idor_probe.php` on a staging copy;
   - `scripts/perf/k6-core.js`.
4. **Owner approval.**
5. Deploy to production:
   - migrations are expand/contract only, with no destructive change in the same release;
   - rolling restart of the web processes;
   - `php artisan queue:restart`;
   - wait for health checks.
6. Post-deploy smoke. Rollback means the previous image. The schema stays backward compatible for one release.

Before the first production start, run:
`php artisan migrate --force && php artisan config:cache && php artisan route:cache && php artisan event:cache`

For the first platform admin, sign in once with OTP, then run `php artisan rafgo:staff:grant <phone> super_admin`. MFA is enforced on the first admin sign-in.

## 7. Backups and restore (REQ-NFR-005, AT-51)
- **Backup:** `scripts/ops/backup.sh`.
  - One consistent `mysqldump --single-transaction` plus the private files.
  - Both are encrypted with AES-256 (PBKDF2, 200k iterations), and a SHA-256 manifest is written.
  - The key file comes from the secret manager and never sits next to the backups.
  - Schedule it every 15 minutes for RPO (binlog or managed point-in-time recovery when the host offers it), plus a nightly full backup.
- **Restore test:** `scripts/ops/restore_check.sh <db> <files>`. It restores into a scratch database, never the live one, and checks:
  - the checksums;
  - decryption;
  - row counts in every table;
  - migrations;
  - the audit hash chain.

  Run it monthly and record the result in PROJECT_STATUS.
- **Phase 7 run:** all checks passed, including 129 tables with equal row counts and an intact audit chain.

## 8. Mobile releases
See `STORE_PREPARATION.md`.
- Android release signing reads `android/key.properties`, which is git-ignored and comes from the secret manager.
- Without that file, release builds are debug-signed and must not be uploaded.
- Release track order: internal testing, then closed testing (pilot), then production. iOS goes through TestFlight.

## 9. Monitoring
Watch:
- uptime and p95 latency per route group, and 5xx rate;
- queue depth and wait time, failed jobs, and the scheduler heartbeat;
- DB connections and slow queries, and disk;
- certificate expiry and backup success;
- the nightly `rafgo:audit:verify` result.

Logs are JSON on stderr and carry the `X-Request-Id`.
