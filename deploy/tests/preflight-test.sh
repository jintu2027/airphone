#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
mkdir -p "$TMP/bin"
cat > "$TMP/bin/docker" <<'MOCK'
#!/usr/bin/env bash
set -euo pipefail
if [[ "$*" == "compose version" ]]; then exit 0; fi
if [[ "$*" == *"config --quiet"* ]]; then
  printf '%s\n' "$*" >> "$DOCKER_COMPOSE_CAPTURE"
  exit 0
fi
echo "Unexpected docker call: $*" >&2
exit 90
MOCK
chmod +x "$TMP/bin/docker"
export PATH="$TMP/bin:$PATH"
export DOCKER_COMPOSE_CAPTURE="$TMP/compose.log"

write_env() {
  cat > "$TMP/.env" <<'ENV'
DOMAIN=bot.example.test
DB_PASSWORD=0123456789abcdef0123456789abcdef
DB_ROOT_PASSWORD=fedcba9876543210fedcba9876543210
APP_ENCRYPTION_KEY=00112233445566778899aabbccddeeff
LARAVEL_APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=
ADMIN_MFA_REQUIRED=true
ENV
  chmod 600 "$TMP/.env"
}

write_env
if ENV_FILE="$TMP/.env" "$ROOT_DIR/deploy/preflight.sh"; then
  echo "Expected short encryption key to be rejected." >&2
  exit 1
fi

write_env
sed -i 's/APP_ENCRYPTION_KEY=.*/APP_ENCRYPTION_KEY=00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff/' "$TMP/.env"
if ENV_FILE="$TMP/.env" "$ROOT_DIR/deploy/preflight.sh" --with-laravel; then
  echo "Expected missing Laravel APP_KEY to be rejected." >&2
  exit 1
fi

write_env
sed -i 's/APP_ENCRYPTION_KEY=.*/APP_ENCRYPTION_KEY=00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff/' "$TMP/.env"
printf '%s\\n' 'LARAVEL_APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=' >> "$TMP/.env"
ENV_FILE="$TMP/.env" "$ROOT_DIR/deploy/preflight.sh" --with-laravel
grep -q -- "--profile laravel" "$DOCKER_COMPOSE_CAPTURE"

chmod 644 "$TMP/.env"
if ENV_FILE="$TMP/.env" "$ROOT_DIR/deploy/preflight.sh"; then
  echo "Expected insecure .env permissions to be rejected." >&2
  exit 1
fi

echo "Deployment preflight validation tests passed."
