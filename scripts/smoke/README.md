# Browser smoke tests (Phases 1–2)

End-to-end checks of the two web apps against a real local API. They are not part of CI yet (Phase 2 adds a Playwright job).

Prerequisites: MySQL running, `php artisan migrate:fresh --seed`, `php artisan serve --port=8000`,
`npx vite --port 5173` in `apps/business-web`, `npx vite --port 5174` in `apps/admin-web`, and Playwright with a Chromium/Chrome.

```bash
CHROME_PATH=/usr/bin/google-chrome node scripts/smoke/business.mjs   # run first: creates the org, branch, invite, retail locations
CHROME_PATH=/usr/bin/google-chrome node scripts/smoke/admin.mjs      # then: staff bootstrap, MFA, verification, retail merge, settings, audit
```

The scripts read development OTP codes from `backend/storage/logs/laravel.log` (LogSmsSender, never used in production).
`admin.mjs` waits about 90 seconds in total for the OTP resend cooldown and the next TOTP window.
