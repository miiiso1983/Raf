# RafGo · رف كو

**Connect. Work. Grow. — فرص أقرب، إنجاز أكبر.**

On-demand retail workforce marketplace connecting FMCG companies and retailers in Iraq with independent merchandisers. Launch market: Baghdad · Currency IQD · Timezone Asia/Baghdad.

> **Status: Phase 1 (Core Foundation) complete for local development; Phase 2 (Marketplace) starting.** See [`docs/PHASE_1_REPORT.md`](docs/PHASE_1_REPORT.md) and [`docs/PROJECT_STATUS.md`](docs/PROJECT_STATUS.md).

## Components

| Path | Component | Stack |
|---|---|---|
| `backend/` | RafGo API (modular monolith) | Laravel 13 · PHP 8.3+ · MySQL 8.4 · Redis |
| `apps/business-web/` | RafGo Business dashboard | Vue 3.5 · TypeScript · Vite 7 |
| `apps/admin-web/` | RafGo Admin dashboard | Vue 3.5 · TypeScript · Vite 7 |
| `packages/web-core/` | Shared web client, session, i18n, styles, components | TypeScript · Vue |
| `mobile/` | RafGo Mobile (workers + business) | Flutter 3.50 |
| `packages/design-tokens/` | Shared design tokens → CSS + Dart, with WCAG contrast gate | Node script |
| `packages/api-contract/` | OpenAPI 3.1 contract | YAML |
| `infra/` | Local Docker, later IaC | Docker Compose |
| `docs/` | All specifications | Markdown + Mermaid |

## Run locally

```bash
docker compose -f infra/docker/compose.yml up -d            # MySQL 8.4 + Redis
cd backend && composer install && cp .env.example .env && php artisan key:generate
php artisan migrate --seed && php artisan serve              # API on :8000
php artisan rafgo:staff:grant 07XXXXXXXXX super_admin        # after that phone signs in once
cd .. && npm install
npm run dev -w apps/business-web                              # :5173
npm run dev -w apps/admin-web                                 # :5174
cd mobile && flutter run --dart-define=RAFGO_API=http://10.0.2.2:8000/api/v1
```

Development OTP codes are written to `backend/storage/logs/laravel.log`.

## Checks

```bash
cd backend && php artisan test && ./vendor/bin/pint --test
npm run web:test && npm run web:typecheck && npm run web:build
cd mobile && flutter analyze && flutter test
node packages/design-tokens/build.mjs     # tokens + WCAG contrast gate
python3 scripts/build_rtm.py              # traceability matrix (status from REQ tags in code/tests)
npx @redocly/cli lint packages/api-contract/openapi.yaml
```

## Key documents

PRD · SRS · Architecture · ERD · API · Permissions · Task lifecycle · Workflows · Business model & rules · Financial rules · Security · Brand · Design system · Test plan · Roadmap · Risks · Decisions · Open decisions · RTM — all in [`docs/`](docs/).

## Ground rules

RafGo never holds, transfers or escrows user money (release 1). Business policies are settings, not code. No fake data or dead buttons in production. Read [`AGENTS.md`](AGENTS.md) before contributing.

Proprietary — all rights reserved.
