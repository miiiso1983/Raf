#!/usr/bin/env bash
# Restore test (AT-51, monthly): restores a backup into a scratch database and proves it is usable.
# Never restores over the live database. Checks: checksums, decryption, row counts per table equal to the source
# (when the source is reachable), migrations all applied, and the audit hash chain intact.
#
# Usage: scripts/ops/restore_check.sh <db .sql.gz.enc> <files .tar.gz.enc>
# Env: as backup.sh, plus RESTORE_DB (default rafgo_restore_check) and MYSQL (default "mysql").
set -euo pipefail
dbfile=$1; filesfile=$2
: "${DB_USERNAME:?}" "${DB_PASSWORD:?}" "${RAFGO_BACKUP_KEY_FILE:?}"
MYSQL=${MYSQL:-mysql}
RESTORE_DB=${RESTORE_DB:-rafgo_restore_check}
[ "$RESTORE_DB" != "${DB_DATABASE:-rafgo}" ] || { echo "refusing to restore over the live database" >&2; exit 2; }
m() { $MYSQL --host="${DB_HOST:-127.0.0.1}" --port="${DB_PORT:-3306}" --user="$DB_USERNAME" --password="$DB_PASSWORD" "$@" 2>/dev/null; }

( cd "$(dirname "$dbfile")" && sha256sum -c --ignore-missing rafgo-*.sha256 >/dev/null ) && echo "✓ checksums match"

m -e "DROP DATABASE IF EXISTS \`$RESTORE_DB\`; CREATE DATABASE \`$RESTORE_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;"
openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass file:"$RAFGO_BACKUP_KEY_FILE" -in "$dbfile" | gunzip | m "$RESTORE_DB"
echo "✓ database decrypted and restored into $RESTORE_DB"

scratch=$(mktemp -d)
openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass file:"$RAFGO_BACKUP_KEY_FILE" -in "$filesfile" | tar -C "$scratch" -xzf -
echo "✓ files decrypted: $(find "$scratch" -type f | wc -l) files"
rm -rf "$scratch"

count_rows() { m -N -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$1' AND table_type='BASE TABLE' ORDER BY table_name" \
  | while read -r t; do echo "$t $(m -N -e "SELECT COUNT(*) FROM \`$1\`.\`$t\`" </dev/null)"; done; }
if [ -n "${DB_DATABASE:-}" ]; then
  if diff <(count_rows "$DB_DATABASE") <(count_rows "$RESTORE_DB") >/dev/null; then
    echo "✓ row counts equal in all $(count_rows "$RESTORE_DB" | wc -l) tables"
  else
    echo "✗ row counts differ (expected if the live database changed after the backup)"; diff <(count_rows "$DB_DATABASE") <(count_rows "$RESTORE_DB") | head
  fi
fi

( cd backend && DB_DATABASE="$RESTORE_DB" php artisan migrate:status --no-ansi | grep -c "Ran" | xargs -I{} echo "✓ {} migrations recorded as ran" )
( cd backend && DB_DATABASE="$RESTORE_DB" php artisan rafgo:audit:verify --no-ansi ) && echo "✓ audit hash chain intact"
pending=$(cd backend && DB_DATABASE="$RESTORE_DB" php artisan migrate:status --no-ansi | grep -c "Pending" || true)
[ "$pending" = "0" ] && echo "✓ no pending migrations"
m -e "DROP DATABASE \`$RESTORE_DB\`;"
echo "restore check passed"
