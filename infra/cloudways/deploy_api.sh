#!/usr/bin/env bash
# Runs on the Cloudways server over SSH (as the application user) after uploading rafgo-api-<ver>.tar.gz to the
# application's private_html folder. Keeps .env and storage/ across releases, then migrates and warms the caches.
# Usage: bash deploy_api.sh ~/applications/<app>/private_html/rafgo-api-<ver>.tar.gz
set -euo pipefail
bundle=$1
app_root=$(cd "$(dirname "$bundle")/.." && pwd)        # /home/master/applications/<app>
web="$app_root/public_html"
stamp=$(date -u +%Y%m%dT%H%M%SZ)
staging="$app_root/private_html/release-$stamp"

mkdir -p "$staging"
tar -xzf "$bundle" -C "$staging"
[ -f "$web/.env" ] || { echo "Create $web/.env first (see CLOUDWAYS_DEPLOYMENT.md)"; exit 2; }

cd "$web"
php artisan down --retry=30 || true
# Replace code, keep .env and storage (uploads, logs). --delete removes files that left the codebase.
rsync -a --delete --exclude='.env' --exclude='storage/' --exclude='vendor/' "$staging/" "$web/"
mkdir -p storage/app/private storage/framework/{cache,sessions,views} storage/logs bootstrap/cache
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan event:cache && php artisan view:cache || true
php artisan queue:restart || true
php artisan up
rm -rf "$staging"
php artisan about --only=environment
echo "Deployed $(basename "$bundle")"
