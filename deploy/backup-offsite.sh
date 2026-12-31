#!/usr/bin/env bash
set -euo pipefail
umask 077

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
: "${AGE_RECIPIENT:?Set AGE_RECIPIENT to the age public recipient key}"
: "${RCLONE_REMOTE:?Set RCLONE_REMOTE to an rclone destination, e.g. s3:bucket/airphone}"
command -v age >/dev/null 2>&1 || { echo "age is required for off-site backup encryption." >&2; exit 1; }
command -v rclone >/dev/null 2>&1 || { echo "rclone is required for off-site backup upload." >&2; exit 1; }

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/airphone-offsite.XXXXXX")"
chmod 700 "$TMP_DIR"
trap 'rm -rf "$TMP_DIR"' EXIT

BACKUP_DIR="$TMP_DIR" bash "$ROOT_DIR/deploy/backup-mysql.sh"
BACKUP_FILE="$(find "$TMP_DIR" -maxdepth 1 -type f -name 'airphone-mysql-*.sql.gz' -print -quit)"
[[ -n "$BACKUP_FILE" && -s "$BACKUP_FILE" ]] || { echo "Verified local backup was not produced." >&2; exit 1; }

ENCRYPTED_FILE="$TMP_DIR/$(basename "$BACKUP_FILE").age"
age -r "$AGE_RECIPIENT" -o "$ENCRYPTED_FILE" "$BACKUP_FILE"
[[ -s "$ENCRYPTED_FILE" ]] || { echo "age produced an empty encrypted archive." >&2; exit 1; }
sha256sum "$ENCRYPTED_FILE" > "$ENCRYPTED_FILE.sha256"

REMOTE_ARCHIVE="${RCLONE_REMOTE%/}/$(basename "$ENCRYPTED_FILE")"
rclone copyto "$ENCRYPTED_FILE" "$REMOTE_ARCHIVE"
LOCAL_SHA="$(sha256sum "$ENCRYPTED_FILE" | awk '{print $1}')"
REMOTE_SHA="$(rclone cat "$REMOTE_ARCHIVE" | sha256sum | awk '{print $1}')"
[[ "$LOCAL_SHA" == "$REMOTE_SHA" ]] || { echo "Off-site archive checksum verification failed." >&2; exit 1; }
rclone copyto "$ENCRYPTED_FILE.sha256" "$REMOTE_ARCHIVE.sha256"

echo "Encrypted off-site backup uploaded and checksum-verified: $REMOTE_ARCHIVE"
echo "The remote retention policy is not changed by this script; configure lifecycle/retention at the storage provider."
