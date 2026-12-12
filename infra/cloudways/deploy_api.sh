#!/usr/bin/env bash
# Runs on the Cloudways server over SSH after uploading rafgo-<ver>.tar.gz to the application's private_html folder.
# Layout (works on Nginx-only servers with the default webroot public_html, no settings to change):
#   private_html/rafgo   the Laravel application: code, .env, storage, vendor (never reachable from the web)
#   public_html          only the contents of public/ (index.php, /app, /admin), with index.php pointing at private_html/rafgo
# Keeps .env and storage/ across releases, then migrates and warms the caches.
# Usage: bash deploy_api.sh ~/applications/<app>/private_html/rafgo-<ver>.tar.gz [< db-password on first deploy]
# Env: APP_URL (written to .env on every deploy, so changing the GitHub variable moves the site to a new domain), CW_DB_NAME (optional).
set -euo pipefail
# Cloudways can set PHP per application while the SSH user's default `php` stays older: prefer php8.3 when present.
php=$(command -v php8.3 || command -v php)
"$php" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' || { echo "PHP 8.3 is required; found $("$php" -r 'echo PHP_VERSION;'). Set it in Application Settings → PHP Settings."; exit 3; }
bundle=$1
app_root=$(cd "$(dirname "$bundle")/.." && pwd)        # /home/master/applications/<app>
web="$app_root/public_html"
code="$app_root/private_html/rafgo"
stamp=$(date -u +%Y%m%dT%H%M%SZ)
staging="$app_root/private_html/release-$stamp"

mkdir -p "$staging"
tar -xzf "$bundle" -C "$staging"
mkdir -p "$code"
# stdin: line 1 = database password (used on the first deploy only), then optional KEY=VALUE lines for allowed settings
# (GitHub secrets such as the Infobip keys). Secrets never travel as command-line arguments.
db_pass=""; overrides=()
if [ ! -t 0 ]; then
  IFS= read -r db_pass || true
  while IFS= read -r line; do [ -n "$line" ] && overrides+=("$line"); done
fi
# One-time move from the earlier layout (whole application inside public_html).
if [ -f "$web/artisan" ]; then
  for keep in .env storage vendor; do
    if [ -e "$web/$keep" ] && [ ! -e "$code/$keep" ]; then mv "$web/$keep" "$code/$keep"; fi
  done
  echo "Moved .env, storage and vendor out of public_html"
fi
first_run=0
if [ ! -f "$code/.env" ] || ! grep -q '^RAFGO_HMAC_KEY=.' "$code/.env"; then
  # First deploy: write a staging .env. The database password arrives on stdin (GitHub secret CW_DB_PASS), never as an
  # argument. On Cloudways the database name and user equal the application folder name unless CW_DB_NAME says otherwise.
  first_run=1
  [ -n "${db_pass:-}" ] || { echo "First deploy needs the database password on stdin (secret CW_DB_PASS)"; exit 2; }
  db_name=${CW_DB_NAME:-$(basename "$app_root")}
  rnd() { head -c 48 /dev/urandom | base64 | tr -d '/+=\n' | head -c 48; }
  [ -f "$code/.env" ] && cp "$code/.env" "$app_root/private_html/env.before-rafgo.$stamp"
  umask 027
  cat > "$code/.env" <<ENV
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

# Apply allowed settings from GitHub secrets on every deploy (empty values are skipped, so removing a secret keeps the server value).
for kv in "${overrides[@]+"${overrides[@]}"}"; do
  key=${kv%%=*}; val=${kv#*=}
  case "$key" in
    RAFGO_SMS_DRIVER|RAFGO_INFOBIP_BASE_URL|RAFGO_INFOBIP_API_KEY|RAFGO_INFOBIP_SMS_SENDER|RAFGO_INFOBIP_WA_SENDER|RAFGO_INFOBIP_WA_TEMPLATE|RAFGO_INFOBIP_WA_LANGUAGE) ;;
    RAFGO_FCM_CREDENTIALS_B64) ;;
    MAIL_MAILER|MAIL_HOST|MAIL_PORT|MAIL_USERNAME|MAIL_PASSWORD|MAIL_ENCRYPTION|MAIL_SCHEME|MAIL_FROM_ADDRESS|MAIL_FROM_NAME) ;;
    *) continue ;;
  esac
  [ -n "$val" ] || continue
  # Passwords and names may hold spaces, # or $: single quotes keep them literal in .env (a ' inside falls back to "…").
  case "$key" in MAIL_PASSWORD|MAIL_USERNAME|MAIL_FROM_NAME)
    if [[ "$val" != *"'"* ]]; then val="'$val'"; else val="\"$(printf '%s' "$val" | sed 's/[\\"$]/\\&/g')\""; fi ;;
  esac
  grep -v "^$key=" "$code/.env" > "$code/.env.tmp" || true
  printf '%s=%s\n' "$key" "$val" >> "$code/.env.tmp"
  cat "$code/.env.tmp" > "$code/.env" && rm -f "$code/.env.tmp"
  echo "setting updated: $key"
done

# The public address follows the GitHub variable APP_URL (e.g. after connecting a domain). File links and mail use it.
if [ -n "${APP_URL:-}" ] && [ "$APP_URL" != "http://localhost" ] && ! grep -qx "APP_URL=$APP_URL" "$code/.env"; then
  grep -v '^APP_URL=' "$code/.env" > "$code/.env.tmp" || true
  printf 'APP_URL=%s\n' "$APP_URL" >> "$code/.env.tmp"
  cat "$code/.env.tmp" > "$code/.env" && rm -f "$code/.env.tmp"
  echo "setting updated: APP_URL=$APP_URL"
fi

# Cloudways Redis has ACL on; without its password the cache lives in the database (enough for staging).
if grep -q '^CACHE_STORE=redis' "$code/.env" && ! grep -q '^REDIS_PASSWORD=..*' "$code/.env"; then
  sed -i 's/^CACHE_STORE=redis/CACHE_STORE=database/' "$code/.env" && echo "CACHE_STORE switched to database (no Redis password set)"
fi

cd "$code"
[ -f artisan ] && "$php" artisan down --retry=30 || true
# Whatever happens next, never leave the site in maintenance mode.
trap '"$php" artisan up >/dev/null 2>&1 || true' EXIT
# Replace code, keep .env and storage (uploads, logs). --delete removes files that left the codebase.
# -O: folders that belong to Cloudways cannot have their time stamps set by the deploy user.
rsync -rlt -O --delete --exclude='.env' --exclude='storage/' --exclude='vendor/' "$staging/" "$code/"
# The web root holds only public files; its index.php boots the application from private_html/rafgo.
rsync -rlt -O --delete --exclude='/index.php' "$staging/public/" "$web/"
cat > "$web/index.php" <<'PHP'
<?php

use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));
$base = dirname(__DIR__).'/private_html/rafgo';
if (file_exists($maintenance = $base.'/storage/framework/maintenance.php')) {
    require $maintenance;
}
require $base.'/vendor/autoload.php';
$app = require_once $base.'/bootstrap/app.php';
$app->usePublicPath(__DIR__);
$app->handleRequest(Request::capture());
PHP
mkdir -p storage/app/private storage/framework/{cache,sessions,views} storage/logs bootstrap/cache
"$php" "$(command -v composer)" install --no-dev --no-interaction --prefer-dist --optimize-autoloader
"$php" artisan config:clear >/dev/null
"$php" artisan migrate --force
# Seed once (reference data, settings and staging demo data); a marker in storage/ survives later deploys.
if [ ! -f storage/app/.rafgo-seeded ]; then "$php" artisan db:seed --force && date -u > storage/app/.rafgo-seeded; fi
# Files PHP-FPM created belong to the application user; only fix what the deploy user owns.
find storage bootstrap/cache -user "$(id -u)" -exec chmod ug+rwX {} + 2>/dev/null || true
"$php" artisan config:cache && "$php" artisan route:cache && "$php" artisan event:cache && "$php" artisan view:cache || true
"$php" artisan queue:restart || true
"$php" artisan up
rm -rf "$staging"
"$php" artisan about --only=environment
echo "Deployed $(basename "$bundle")"
