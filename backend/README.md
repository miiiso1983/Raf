# backend — RafGo API (Laravel 13, PHP 8.3+, MySQL 8.4)

Modular monolith: `app/Modules/<Module>` (see `docs/ARCHITECTURE.md` §4). Phase 1 modules: Shared, Settings, Audit, Identity, Tenancy, Access, Workers, Verification, RetailNetwork.

```bash
cp .env.example .env && php artisan key:generate
# MySQL 8.4 + Redis required (see infra/docker/compose.yml)
php artisan migrate --seed          # reference data only: governorates, settings, permissions, skills
php artisan test                    # runs on MySQL database `rafgo_test` (never SQLite — MDP §11)
php artisan rafgo:audit:verify      # verify audit hash chain
```

OTP in local/dev is written to the log (`LogSmsSender`); it refuses to run in production.
