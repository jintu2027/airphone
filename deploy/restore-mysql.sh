#!/usr/bin/env bash
set -euo pipefail
umask 077

if [[ $# -ne 1 ]]; then
  echo "Usage: RESTORE_CONFIRM=YES RESTORE_WRITES_QUIESCED=YES $0 /path/to/backup.sql.gz" >&2
  exit 2
fi

if [[ "${RESTORE_CONFIRM:-}" != "YES" || "${RESTORE_WRITES_QUIESCED:-}" != "YES" ]]; then
  echo "Refusing destructive restore. Set RESTORE_CONFIRM=YES and RESTORE_WRITES_QUIESCED=YES only after stopping every application writer." >&2
  exit 2
fi

BACKUP_FILE="$1"
if [[ ! -f "$BACKUP_FILE" || ! -r "$BACKUP_FILE" ]]; then
  echo "Backup file does not exist or is not readable: $BACKUP_FILE" >&2
  exit 2
fi

if ! gzip -t "$BACKUP_FILE"; then
  echo "Backup gzip integrity check failed; database was not changed." >&2
  exit 1
fi

if ! docker compose ps --status running --services | grep -qx mysql; then
  echo "MySQL service is not running. Start the database service before restoring." >&2
  exit 1
fi

echo "Creating a pre-restore safety backup..."
bash deploy/backup-mysql.sh

echo "Restoring $BACKUP_FILE into the configured MySQL database..."
gzip -dc "$BACKUP_FILE" | docker compose exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql --binary-mode=1 -u root "$MYSQL_DATABASE"'

echo "Restore stream completed. Keep application writers stopped until schema/version checks and read-only reconciliation pass."
