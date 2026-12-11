#!/usr/bin/env bash
# Runs on the Cloudways server over SSH (as the application user) after uploading rafgo-api-<ver>.tar.gz to the
# application's private_html folder. Keeps .env and storage/ across releases, then migrates and warms the caches.
# Usage: bash deploy_api.sh ~/applications/<app>/private_html/rafgo-<ver>.tar.gz [< db-password on first deploy]
# Env: APP_URL (first deploy), CW_DB_NAME (optional).
set -euo pipefail
# Cloudways can set PHP per application while the SSH user's default `php` stays older: prefer php8.3 when present.
php=$(command -v php8.3 || command -v php)
"$php" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' || { echo "PHP 8.3 is required; found $("$php" -r 'echo PHP_VERSION;'). Set it in Application Settings → PHP Settings."; exit 3; }
bundle=$1
app_root=$(cd "$(dirname "$bundle")/.." && pwd)        # /home/master/applications/<app>
web="$app_root/public_html"
stamp=$(date -u +%Y%m%dT%H%M%SZ)
staging="$app_root/private_html/release-$stamp"

mkdir -p "$staging"
tar -xzf "$bundle" -C "$staging"
first_run=0
if [ ! -f "$web/.env" ] || ! grep -q '^RAFGO_HMAC_KEY=.' "$web/.env"; then
  # First deploy: write a staging .env. The database password arrives on stdin (GitHub secret CW_DB_PASS), never as an
  # argument. On Cloudways the database name and user equal the application folder name unless CW_DB_NAME says otherwise.
  first_run=1
  read -r db_pass || true
  [ -n "${db_pass:-}" ] || { echo "First deploy needs the database password on stdin (secret CW_DB_PASS)"; exit 2; }
  db_name=${CW_DB_NAME:-$(basename "$app_root")}
  rnd() { head -c 48 /dev/urandom | base64 | tr -d '/+=\n' | head -c 48; }
  [ -f "$web/.env" ] && cp "$web/.env" "$app_root/private_html/env.before-rafgo.$stamp"
  umask 027
  cat > "$web/.env" <<ENV
APP_NAME=RafGo
APP_ENV=staging
APP_KEY=base64:$(head -c 32 /dev/urandom | base64)
APP_DEBUG=false
APP_URL=${APP_URL:-http://localhost}
APP_LOCALE=ar
APP_FALLBACK_LOCALE=ar
LOG_CHANNEL=daily
LOG_LEVEL=info
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=$db_name
DB_USERNAME=$db_name
DB_PASSWORD=$db_pass
CACHE_STORE=database
QUEUE_CONNECTION=sync
SESSION_DRIVER=database
BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local
RAFGO_TRUSTED_PROXIES=127.0.0.1
RAFGO_SMS_DRIVER=log
RAFGO_OTP_PEPPER=$(rnd)
RAFGO_HMAC_KEY=$(rnd)
REVERB_APP_KEY=$(rnd)
REVERB_APP_SECRET=$(rnd)
ENV
  umask 022
  echo "Wrote a new staging .env (first deploy)"
fi

# Cloudways Redis has ACL on; without its password the cache lives in the database (enough for staging).
if grep -q '^CACHE_STORE=redis' "$web/.env" && ! grep -q '^REDIS_PASSWORD=..*' "$web/.env"; then
  sed -i 's/^CACHE_STORE=redis/CACHE_STORE=database/' "$web/.env" && echo "CACHE_STORE switched to database (no Redis password set)"
fi

cd "$web"
"$php" artisan down --retry=30 || true
# Replace code, keep .env and storage (uploads, logs). --delete removes files that left the codebase.
# -O: the application folder itself belongs to Cloudways, so its own time stamp cannot be set by the deploy user.
rsync -rlt -O --delete --exclude='.env' --exclude='storage/' --exclude='vendor/' "$staging/" "$web/"
mkdir -p storage/app/private storage/framework/{cache,sessions,views} storage/logs bootstrap/cache
"$php" "$(command -v composer)" install --no-dev --no-interaction --prefer-dist --optimize-autoloader
"$php" artisan config:clear >/dev/null
"$php" artisan migrate --force
# Seed once (reference data, settings and staging demo data); a marker in storage/ survives later deploys.
if [ ! -f storage/app/.rafgo-seeded ]; then "$php" artisan db:seed --force && date -u > storage/app/.rafgo-seeded; fi
chmod -R ug+rwX storage bootstrap/cache
"$php" artisan config:cache && "$php" artisan route:cache && "$php" artisan event:cache && "$php" artisan view:cache || true
"$php" artisan queue:restart || true
"$php" artisan up
rm -rf "$staging"
"$php" artisan about --only=environment
echo "Deployed $(basename "$bundle")"
