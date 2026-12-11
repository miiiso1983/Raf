#!/usr/bin/env bash
# RafGo encrypted backup (SECURITY_POLICY §11, REQ-NFR-005, AT-51).
# Dumps the database in one consistent snapshot, archives private files, and encrypts both with AES-256 (PBKDF2).
# The key never lives next to the backup: pass it through RAFGO_BACKUP_KEY_FILE from the secret manager.
#
# Env: DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD RAFGO_BACKUP_KEY_FILE
#      STORAGE_DIR (private files, default backend/storage/app) OUT_DIR (default ./backups)
#      MYSQLDUMP (default "mysqldump"; e.g. "docker exec -i rafgo-mysql mysqldump" for local Docker)
set -euo pipefail
: "${DB_DATABASE:?}" "${DB_USERNAME:?}" "${DB_PASSWORD:?}" "${RAFGO_BACKUP_KEY_FILE:?}"
MYSQLDUMP=${MYSQLDUMP:-mysqldump}
STORAGE_DIR=${STORAGE_DIR:-backend/storage/app}
OUT_DIR=${OUT_DIR:-backups}
STAMP=$(date -u +%Y%m%dT%H%M%SZ)
mkdir -p "$OUT_DIR"
umask 077

db="$OUT_DIR/rafgo-db-$STAMP.sql.gz.enc"
files="$OUT_DIR/rafgo-files-$STAMP.tar.gz.enc"

# --single-transaction: consistent InnoDB snapshot without locking writers. Routines/triggers/events included.
$MYSQLDUMP --host="${DB_HOST:-127.0.0.1}" --port="${DB_PORT:-3306}" --user="$DB_USERNAME" --password="$DB_PASSWORD" \
  --single-transaction --quick --routines --triggers --events --set-gtid-purged=OFF --no-tablespaces "$DB_DATABASE" 2>/dev/null \
  | gzip -9 | openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt -pass file:"$RAFGO_BACKUP_KEY_FILE" -out "$db"

tar -C "$STORAGE_DIR" -czf - . | openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt -pass file:"$RAFGO_BACKUP_KEY_FILE" -out "$files"

( cd "$OUT_DIR" && sha256sum "$(basename "$db")" "$(basename "$files")" > "rafgo-$STAMP.sha256" )
echo "$db"
echo "$files"
