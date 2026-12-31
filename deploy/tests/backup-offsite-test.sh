#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
mkdir -p "$TMP/bin" "$TMP/remote"

cat > "$TMP/bin/docker" <<'MOCK'
#!/usr/bin/env bash
set -euo pipefail
[[ "$*" == "compose exec -T mysql "* ]] || { echo "Unexpected docker call: $*" >&2; exit 90; }
printf '%s\n' 'mock mysql dump contents'
MOCK
cat > "$TMP/bin/age" <<'MOCK'
#!/usr/bin/env bash
set -euo pipefail
[[ "$1" == "-r" && -n "$2" && "$3" == "-o" ]] || exit 91
output="$4"
input="$5"
printf '%s\n' 'MOCK-AGE-ENCRYPTED' > "$output"
cat "$input" >> "$output"
MOCK
cat > "$TMP/bin/rclone" <<'MOCK'
#!/usr/bin/env bash
set -euo pipefail
case "$1" in
  copyto) cp -- "$2" "$3" ;;
  cat) cat -- "$2" ;;
  *) echo "Unexpected rclone call: $*" >&2; exit 92 ;;
esac
MOCK
chmod +x "$TMP/bin/"*
export PATH="$TMP/bin:$PATH"
export AGE_RECIPIENT="age1mockrecipient"
export RCLONE_REMOTE="$TMP/remote"

if env -u AGE_RECIPIENT RCLONE_REMOTE="$RCLONE_REMOTE" PATH="$PATH" "$ROOT_DIR/deploy/backup-offsite.sh"; then
  echo "Expected missing age recipient to be rejected." >&2
  exit 1
fi

"$ROOT_DIR/deploy/backup-offsite.sh"
archive="$(find "$TMP/remote" -maxdepth 1 -type f -name '*.sql.gz.age' -print -quit)"
test -n "$archive" && test -s "$archive"
test -s "$archive.sha256"
test "$(find "$TMP/remote" -maxdepth 1 -type f -name '*.sql.gz' | wc -l)" -eq 0
echo "Off-site backup encryption/upload tests passed."
