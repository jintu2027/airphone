#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP_ROOT="$(mktemp -d)"
trap 'rm -rf "$TMP_ROOT"' EXIT
mkdir -p "$TMP_ROOT/bin" "$TMP_ROOT/backups"

cat > "$TMP_ROOT/bin/docker" <<'MOCK'
#!/usr/bin/env bash
set -euo pipefail
if [[ "${DOCKER_MOCK_FAIL:-0}" == "1" ]]; then
  printf 'partial dump that must not be published\n'
  exit 42
fi
printf 'mock-mysql-dump\n'
MOCK
chmod +x "$TMP_ROOT/bin/docker"

PATH="$TMP_ROOT/bin:$PATH" BACKUP_DIR="$TMP_ROOT/backups" bash "$ROOT_DIR/deploy/backup-mysql.sh"
mapfile -t published < <(find "$TMP_ROOT/backups" -maxdepth 1 -type f -name 'airphone-mysql-*.sql.gz' -print)
[[ "${#published[@]}" -eq 1 ]]
gzip -t "${published[0]}"
[[ "$(gzip -dc "${published[0]}")" == "mock-mysql-dump" ]]

if PATH="$TMP_ROOT/bin:$PATH" BACKUP_DIR="$TMP_ROOT/backups" DOCKER_MOCK_FAIL=1 bash "$ROOT_DIR/deploy/backup-mysql.sh"; then
  echo "Expected backup command failure was not propagated." >&2
  exit 1
fi

mapfile -t after_failure < <(find "$TMP_ROOT/backups" -maxdepth 1 -type f -name 'airphone-mysql-*.sql.gz' -print)
[[ "${#after_failure[@]}" -eq 1 ]]
if find "$TMP_ROOT/backups" -maxdepth 1 -type f -name '*.tmp' -print -quit | grep -q .; then
  echo "Temporary backup artifact was not cleaned up." >&2
  exit 1
fi

echo "Backup atomicity and failure-cleanup tests passed."
