#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
mkdir -p "$TMP/bin" "$TMP/remote" "$TMP/secure"
printf '%s\n' 'mock age private identity' > "$TMP/secure/identity"
printf '%s\n' 'mock SQL dump' > "$TMP/source.sql"
gzip -c "$TMP/source.sql" > "$TMP/remote/airphone-mysql-fixture.sql.gz.age"
(cd "$TMP/remote" && sha256sum airphone-mysql-fixture.sql.gz.age > airphone-mysql-fixture.sql.gz.age.sha256)

cat > "$TMP/bin/docker" <<'MOCK'
#!/usr/bin/env bash
set -euo pipefail
case "$*" in
  "compose ps --status running --services") printf '%s\n' mysql ;;
  *mysqldump*) printf '%s\n' 'pre-restore SQL backup' ;;
  *"mysql --binary-mode=1"*) cat >/dev/null ;;
  *) echo "Unexpected docker call: $*" >&2; exit 90 ;;
esac
MOCK
cat > "$TMP/bin/age" <<'MOCK'
#!/usr/bin/env bash
set -euo pipefail
[[ "$1" == "-d" && "$2" == "-i" && "$4" == "-o" ]] || exit 91
cp -- "$AGE_TEST_PLAINTEXT" "$5"
MOCK
cat > "$TMP/bin/rclone" <<'MOCK'
#!/usr/bin/env bash
set -euo pipefail
[[ "$1" == "copyto" ]] || { echo "Unexpected rclone call: $*" >&2; exit 92; }
cp -- "$2" "$3"
MOCK
chmod +x "$TMP/bin/"*
export PATH="$TMP/bin:$PATH"
export AGE_IDENTITY="$TMP/secure/identity"
export AGE_TEST_PLAINTEXT="$TMP/remote/airphone-mysql-fixture.sql.gz.age"
export RCLONE_REMOTE_ARCHIVE="$TMP/remote/airphone-mysql-fixture.sql.gz.age"

if RESTORE_CONFIRM=NO RESTORE_WRITES_QUIESCED=YES "$ROOT_DIR/deploy/restore-offsite.sh"; then
  echo "Expected restore confirmation guard to refuse." >&2
  exit 1
fi

RESTORE_CONFIRM=YES RESTORE_WRITES_QUIESCED=YES "$ROOT_DIR/deploy/restore-offsite.sh"
echo "Off-site restore decryption and guarded-import tests passed."
