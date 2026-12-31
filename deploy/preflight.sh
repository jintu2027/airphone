#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ENV_FILE="${ENV_FILE:-$ROOT_DIR/.env}"
WITH_LARAVEL=0
for arg in "$@"; do
  case "$arg" in
    --with-laravel) WITH_LARAVEL=1 ;;
    -h|--help)
      echo "Usage: ENV_FILE=/path/to/.env $0 [--with-laravel]"
      exit 0
      ;;
    *) echo "Unknown argument: $arg" >&2; exit 2 ;;
  esac
done

fail() { echo "Preflight failed: $*" >&2; exit 1; }
[[ -f "$ENV_FILE" && -r "$ENV_FILE" ]] || fail "environment file is missing or unreadable: $ENV_FILE"

mode="$(stat -c '%a' "$ENV_FILE" 2>/dev/null || true)"
[[ -n "$mode" ]] || fail "cannot inspect environment file permissions"
perm=$((8#$mode))
(( (perm & 077) == 0 )) || fail ".env permissions must not grant group/other access (recommended: chmod 600)"

read_env() {
  local key="$1"
  awk -v key="$key" '
    /^[[:space:]]*#/ || /^[[:space:]]*$/ { next }
    {
      line=$0
      sub(/^[[:space:]]*export[[:space:]]+/, "", line)
      split(line, pair, "=")
      if (pair[1] == key) {
        sub(/^[^=]*=/, "", line)
        gsub(/^["'\'' ]+|["'\'' ]+$/, "", line)
        value=line
      }
    }
    END { print value }
  ' "$ENV_FILE"
}

required=(DOMAIN DB_PASSWORD DB_ROOT_PASSWORD APP_ENCRYPTION_KEY)
if (( WITH_LARAVEL )); then required+=(LARAVEL_APP_KEY); fi
for key in "${required[@]}"; do
  value="$(read_env "$key")"
  [[ -n "$value" ]] || fail "$key is missing"
  [[ "$value" != *replace_* && "$value" != *YOUR_* && "$value" != *example.com* ]] || fail "$key still contains a placeholder"
done

domain="$(read_env DOMAIN)"
[[ "$domain" =~ ^[A-Za-z0-9.-]+$ && "$domain" == *.* && "$domain" != .* && "$domain" != *. ]] || fail "DOMAIN must be a valid DNS hostname (without scheme or path)"

for key in DB_PASSWORD DB_ROOT_PASSWORD APP_ENCRYPTION_KEY; do
  value="$(read_env "$key")"
  (( ${#value} >= 32 )) || fail "$key must contain at least 32 characters"
done
[[ "$(read_env DB_PASSWORD)" != "$(read_env DB_ROOT_PASSWORD)" ]] || fail "DB_PASSWORD and DB_ROOT_PASSWORD must be different"

stripe_secret="$(read_env STRIPE_SECRET_KEY)"
stripe_webhook="$(read_env STRIPE_WEBHOOK_SECRET)"
if [[ -n "$stripe_secret" || -n "$stripe_webhook" ]]; then
  [[ -n "$stripe_secret" && -n "$stripe_webhook" ]] || fail "STRIPE_SECRET_KEY and STRIPE_WEBHOOK_SECRET must be configured together"
fi

command -v docker >/dev/null 2>&1 || fail "Docker CLI is not installed"
docker compose version >/dev/null 2>&1 || fail "Docker Compose plugin is not available"

profile_args=()
if (( WITH_LARAVEL )); then profile_args+=(--profile laravel); fi
docker compose --env-file "$ENV_FILE" -f "$ROOT_DIR/docker-compose.yml" "${profile_args[@]}" config --quiet

echo "Preflight passed. Compose configuration is valid; no services were started or modified."
