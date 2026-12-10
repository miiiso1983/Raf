# RafGo — Deployment Guide

Version 0.1 · Phase 0 skeleton. **Nothing is deployed yet.** This guide defines the target process; concrete commands are added in Phase 1 (local/staging) and Phase 7 (production). Production deploys require explicit owner approval every time (MDP §42, §45.18).

## 1. Environments
local → ci → staging → production (see ARCHITECTURE §8). Hosting provider pending OD-06.

## 2. Local development (Phase 1 target)
```bash
cp infra/docker/.env.example .env   # no real secrets
docker compose -f infra/docker/compose.yml up -d   # mysql 8.4, redis 7, minio, mailpit, reverb
cd backend && composer install && php artisan migrate --seed   # dev seeders only
cd apps/business-web && npm ci && npm run dev
cd mobile && flutter pub get && flutter run --flavor dev
```

## 3. Process types (production)
| Process | Command | Scale |
|---|---|---|
| web | php-fpm + nginx or Octane (FrankenPHP) | ≥2, autoscale on CPU/latency |
| queue | `php artisan horizon` | ≥2, queues: critical (booking, approvals), default, notifications, media, reports |
| scheduler | `php artisan schedule:work` | exactly 1 (leader lock) |
| websockets | `php artisan reverb:start` | ≥2 behind sticky LB / Redis scaling |

## 4. Release flow
1. Merge to `main` via PR (CI green, review).
2. Tag `vX.Y.Z` → CI builds immutable images, runs migrations dry-run against staging snapshot.
3. Auto-deploy to staging; smoke + E2E.
4. **Owner approval** in GitHub Environment `production`.
5. Deploy: maintenance-free migrations (expand/contract), rolling restart, Horizon terminate, health checks.
6. Post-deploy smoke; rollback = previous image + backward-compatible schema.

## 5. Secrets
Cloud secret manager; injected at runtime; never in repo, images or CI logs. Rotation runbook per secret (APP_KEY, DB, Redis, S3, FCM, SMS, Maps, Sentry).

## 6. Backups & restore
See SECURITY_POLICY §11. Restore drill script `scripts/restore-drill.sh` (Phase 1) runs monthly in CI against an isolated environment and records results in PROJECT_STATUS.

## 7. Mobile releases
Flavors: dev, staging, prod. Fastlane for iOS/Android; signing keys in secret manager; Play internal testing → closed testing (pilot) → production; TestFlight for iOS. Requires Apple Developer & Google Play Console accounts (owner).

## 8. Monitoring
Uptime checks, p95 latency, error rate, queue depth/wait, failed jobs, scheduler heartbeat, DB replication lag, disk, certificate expiry, backup success, audit chain verification.
