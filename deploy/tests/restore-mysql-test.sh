#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP_ROOT="$(mktemp -d)"
trap 'rm -rf "$TMP_ROOT"' EXIT
mkdir -p "$TMP_ROOT/bin" "$TMP_ROOT/backups"
cd "$ROOT_DIR"

cat > "$TMP_ROOT/bin/docker" <<'MOCK'
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "$*" >> "$DOCKER_MOCK_LOG"
command="$*"
if [[ "$command" == *"ps --status running --services"* ]]; then
  printf 'mysql\n'
elif [[ "$command" == *"mysqldump"* ]]; then
  printf 'mock-pre-restore-backup\n'
elif [[ "$command" == *"mysql --binary-mode=1"* ]]; then
  cat > "$DOCKER_RESTORE_CAPTURE"
else
  echo "Unexpected docker invocation: $command" >&2
  exit 90
fi
MOCK
chmod +x "$TMP_ROOT/bin/docker"
export PATH="$TMP_ROOT/bin:$PATH"
export DOCKER_MOCK_LOG="$TMP_ROOT/docker.log"
export DOCKER_RESTORE_CAPTURE="$TMP_ROOT/restored.sql"
export BACKUP_DIR="$TMP_ROOT/backups"

printf 'valid restore payload\n' | gzip -c > "$TMP_ROOT/valid.sql.gz"
if bash deploy/restore-mysql.sh "$TMP_ROOT/valid.sql.gz"; then
  echo "Restore unexpectedly proceeded without explicit confirmation." >&2
  exit 1
fi
[[ ! -s "$DOCKER_MOCK_LOG" ]]

printf 'not a gzip archive\n' > "$TMP_ROOT/invalid.sql.gz"
if RESTORE_CONFIRM=YES RESTORE_WRITES_QUIESCED=YES bash deploy/restore-mysql.sh "$TMP_ROOT/invalid.sql.gz"; then
  echo "Restore unexpectedly accepted an invalid gzip archive." >&2
  exit 1
fi
[[ ! -s "$DOCKER_MOCK_LOG" ]]

RESTORE_CONFIRM=YES RESTORE_WRITES_QUIESCED=YES bash deploy/restore-mysql.sh "$TMP_ROOT/valid.sql.gz"
[[ "$(cat "$DOCKER_RESTORE_CAPTURE")" == "valid restore payload" ]]
grep -q "mysqldump" "$DOCKER_MOCK_LOG"
grep -q "mysql --binary-mode=1" "$DOCKER_MOCK_LOG"

mapfile -t safety_backups < <(find "$BACKUP_DIR" -maxdepth 1 -type f -name 'airphone-mysql-*.sql.gz' -print)
[[ "${#safety_backups[@]}" -eq 1 ]]
gzip -t "${safety_backups[0]}"
[[ "$(gzip -dc "${safety_backups[0]}")" == "mock-pre-restore-backup" ]]

echo "Restore guard, gzip validation and pre-restore backup tests passed."
