#!/usr/bin/env bash
# Builds the three Cloudways upload bundles from the current commit (run locally or in CI, from the repository root):
#   dist/cloudways/rafgo-api-<ver>.tar.gz       → API application (Laravel), extracted into public_html
#   dist/cloudways/rafgo-business-<ver>.tar.gz  → business web application, extracted into public_html
#   dist/cloudways/rafgo-admin-<ver>.tar.gz     → admin web application, extracted into public_html
# Usage: API_URL=https://api-xxxx.cloudwaysapps.com infra/cloudways/build_release.sh
set -euo pipefail
: "${API_URL:?set API_URL to the https URL of the API application, without a trailing slash}"
ver=$(git describe --tags --always --dirty)
out=dist/cloudways
rm -rf "$out" && mkdir -p "$out"

# API: tracked backend files only (no .env, no vendor, no storage contents); the server runs composer install.
git archive --format=tar HEAD backend | tar -x -C "$out"
tar -C "$out/backend" -czf "$out/rafgo-api-$ver.tar.gz" .
rm -rf "$out/backend"

for app in business admin; do
  VITE_API_BASE="$API_URL/api/v1" npm run build -w "apps/$app-web" >/dev/null
  stage="$out/$app"
  mkdir -p "$stage"
  cp -R "apps/$app-web/dist/." "$stage/"
  find "$stage" -name '*.map' -delete
  sed "s#API_ORIGIN#$API_URL#g" infra/cloudways/spa.htaccess > "$stage/.htaccess"
  tar -C "$stage" -czf "$out/rafgo-$app-$ver.tar.gz" .
  rm -rf "$stage"
done
cp infra/cloudways/deploy_api.sh "$out/"
ls -1 "$out"
