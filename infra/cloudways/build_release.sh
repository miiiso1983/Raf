#!/usr/bin/env bash
# Builds ONE Cloudways bundle from the current commit (run locally or in CI, from the repository root). ADR-057:
# a single Cloudways application serves everything on one origin, with webroot public_html/public:
#   /api/v1/*  Laravel API          /up  health check
#   /app/      business web app     (backend/public/app)
#   /admin/    admin web app        (backend/public/admin)
# Output: dist/cloudways/rafgo-<ver>.tar.gz and deploy_api.sh.
# Usage: infra/cloudways/build_release.sh
set -euo pipefail
ver=$(git describe --tags --always --dirty)
out=dist/cloudways
rm -rf "$out" && mkdir -p "$out"

# Tracked backend files only (no .env, no vendor, no storage contents); the server runs composer install.
git archive --format=tar HEAD backend | tar -x -C "$out"

for app in business admin; do
  base=$([ "$app" = business ] && echo /app/ || echo /admin/)
  VITE_BASE="$base" VITE_API_BASE=/api/v1 npm run build -w "apps/$app-web" >/dev/null
  stage="$out/backend/public${base%/}"
  mkdir -p "$stage"
  cp -R "apps/$app-web/dist/." "$stage/"
  find "$stage" -name '*.map' -delete
  sed "s#SPA_BASE#$base#g" infra/cloudways/spa.htaccess > "$stage/.htaccess"
done

tar -C "$out/backend" -czf "$out/rafgo-$ver.tar.gz" .
rm -rf "$out/backend"
cp infra/cloudways/deploy_api.sh "$out/"
ls -1 "$out"
