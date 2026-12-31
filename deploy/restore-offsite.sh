#!/usr/bin/env bash
set -euo pipefail
umask 077

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
: "${AGE_IDENTITY:?Set AGE_IDENTITY to the protected age private identity file}"
: "${RCLONE_REMOTE_ARCHIVE:?Set RCLONE_REMOTE_ARCHIVE to the encrypted remote archive path}"
[[ -f "$AGE_IDENTITY" && -r "$AGE_IDENTITY" ]] || { echo "Age identity file is missing or unreadable." >&2; exit 2; }
[[ "${RESTORE_CONFIRM:-}" == "YES" && "${RESTORE_WRITES_QUIESCED:-}" == "YES" ]] || {
  echo "Refusing destructive restore. Set RESTORE_CONFIRM=YES and RESTORE_WRITES_QUIESCED=YES only after stopping every application writer." >&2
  exit 2
}
command -v age >/dev/null 2>&1 || { echo "age is required for off-site restore decryption." >&2; exit 1; }
command -v rclone >/dev/null 2>&1 || { echo "rclone is required for off-site archive download." >&2; exit 1; }

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/airphone-restore-offsite.XXXXXX")"
chmod 700 "$TMP_DIR"
trap 'rm -rf "$TMP_DIR"' EXIT

REMOTE_NAME="${RCLONE_REMOTE_ARCHIVE##*/}"
[[ "$REMOTE_NAME" == *.sql.gz.age ]] || { echo "Remote archive must end with .sql.gz.age." >&2; exit 2; }
LOCAL_ENCRYPTED="$TMP_DIR/$REMOTE_NAME"
LOCAL_CHECKSUM="$LOCAL_ENCRYPTED.sha256"
rclone copyto "$RCLONE_REMOTE_ARCHIVE" "$LOCAL_ENCRYPTED"
rclone copyto "$RCLONE_REMOTE_ARCHIVE.sha256" "$LOCAL_CHECKSUM"
(
  cd "$TMP_DIR"
  sha256sum -c "$REMOTE_NAME.sha256"
)

PLAINTEXT_BACKUP="$TMP_DIR/${REMOTE_NAME%.age}"
age -d -i "$AGE_IDENTITY" -o "$PLAINTEXT_BACKUP" "$LOCAL_ENCRYPTED"
[[ -s "$PLAINTEXT_BACKUP" ]] || { echo "Decrypted backup is empty." >&2; exit 1; }
gzip -t "$PLAINTEXT_BACKUP"

RESTORE_CONFIRM=YES RESTORE_WRITES_QUIESCED=YES bash "$ROOT_DIR/deploy/restore-mysql.sh" "$PLAINTEXT_BACKUP"
echo "Off-site restore stream completed. Keep writers stopped until schema/version checks and read-only ledger reconciliation pass."
