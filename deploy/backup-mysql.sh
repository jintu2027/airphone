#!/usr/bin/env bash
set -euo pipefail
umask 077

BACKUP_DIR="${BACKUP_DIR:-./backups}"
mkdir -p "$BACKUP_DIR"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
OUT="$BACKUP_DIR/airphone-mysql-$STAMP-$$.sql.gz"
TMP_OUT="$(mktemp "$BACKUP_DIR/.airphone-mysql-$STAMP.XXXXXX.tmp")"
cleanup() {
  rm -f "$TMP_OUT"
}
trap cleanup EXIT

docker compose exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysqldump -u root --single-transaction --routines --triggers --hex-blob "$MYSQL_DATABASE"' | gzip -c > "$TMP_OUT"
test -s "$TMP_OUT"
gzip -t "$TMP_OUT"
mv -- "$TMP_OUT" "$OUT"

echo "Created and verified $OUT"
echo "Encrypt and copy this backup to separate off-site storage. Test restoration regularly."
