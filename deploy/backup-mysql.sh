#!/usr/bin/env bash
set -euo pipefail
umask 077
BACKUP_DIR="${BACKUP_DIR:-./backups}"
mkdir -p "$BACKUP_DIR"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
OUT="$BACKUP_DIR/airphone-mysql-$STAMP.sql.gz"
docker compose exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysqldump -u root --single-transaction --routines --triggers --hex-blob "$MYSQL_DATABASE"' | gzip -c > "$OUT"
test -s "$OUT"
echo "Created $OUT"
echo "Encrypt and copy this backup to separate off-site storage. Test restoration regularly."
