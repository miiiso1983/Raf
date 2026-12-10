# RafGo · رف غو

**Connect. Work. Grow. — فرص أقرب، إنجاز أكبر.**

On-demand retail workforce marketplace connecting FMCG companies and retailers in Iraq with independent merchandisers. Launch market: Baghdad · Currency IQD · Timezone Asia/Baghdad.

> **Status: Phase 0 (Planning & Documentation) — awaiting owner review.** No application code exists yet. See [`docs/PHASE_0_REPORT.md`](docs/PHASE_0_REPORT.md) and [`docs/PROJECT_STATUS.md`](docs/PROJECT_STATUS.md).

## Components (planned)

| Path | Component | Stack |
|---|---|---|
| `backend/` | RafGo API (modular monolith) | Laravel 13 · PHP 8.4 · MySQL 8.4 · Redis · Reverb |
| `apps/business-web/` | RafGo Business dashboard | Vue 3 · TypeScript · Vite |
| `apps/admin-web/` | RafGo Admin dashboard | Vue 3 · TypeScript · Vite |
| `mobile/` | RafGo Mobile (workers + business) | Flutter |
| `packages/design-tokens/` | Shared design tokens → CSS + Dart, with WCAG contrast gate | Node script |
| `packages/api-contract/` | OpenAPI 3.1 contract | YAML |
| `infra/` | Local Docker, later IaC | Docker Compose |
| `docs/` | All specifications | Markdown + Mermaid |

## Working scripts (Phase 0)

```bash
node packages/design-tokens/build.mjs     # generate tokens.css / rafgo_tokens.dart, check contrast
python3 scripts/build_rtm.py              # regenerate traceability matrix from SRS + test plan
npx @redocly/cli lint packages/api-contract/openapi.yaml
```

## Key documents

PRD · SRS · Architecture · ERD · API · Permissions · Task lifecycle · Workflows · Business model & rules · Financial rules · Security · Brand · Design system · Test plan · Roadmap · Risks · Decisions · Open decisions · RTM — all in [`docs/`](docs/).

## Ground rules

RafGo never holds, transfers or escrows user money (release 1). Business policies are settings, not code. No fake data or dead buttons in production. Read [`AGENTS.md`](AGENTS.md) before contributing.

Proprietary — all rights reserved.
